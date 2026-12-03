<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\Cache\MemoryCacheItemPool;
use Google\Auth\ProjectIdProviderInterface;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\LinkInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SemConv\TraceAttributes;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Normalizes spans prior to OTLP serialization:
 *  1. Converts legacy serialized PHP `stackTrace` attributes into standard OTel `code.*` attributes.
 *  2. Enforces UTF-8-safe byte ceilings (`65,532`B values / `512`B keys) across span, event, and link
 *     attributes so oversized SQL statements or multi-byte characters never break Protobuf / OTLP ingestion.
 *  3. Ensures `gcp.project_id` (required by `telemetry.googleapis.com`) and serverless `service.name`
 *     fallbacks are present on the span's `ResourceInfo`.
 */
class SpanNormalizer
{
    private const MAX_ATTRIBUTE_BYTES = 65532;
    private const MAX_KEY_BYTES       = 512;

    private bool $projectIdResolved = false;
    private ?string $projectId      = null;

    public function __construct(?string $fallbackProjectId = null)
    {
        if (null !== $fallbackProjectId && '' !== $fallbackProjectId) {
            $this->projectId         = $fallbackProjectId;
            $this->projectIdResolved = true;
        }
    }

    /**
     * @param list<SpanDataInterface> $spans
     *
     * @return list<SpanDataInterface>
     */
    public function normalizeBatch(array $spans): array
    {
        return array_map(
            fn (SpanDataInterface $span): SpanDataInterface => $this->normalize($span),
            $spans,
        );
    }

    public function normalize(SpanDataInterface $span): SpanDataInterface
    {
        $originalAttributes = $span->getAttributes();
        $attributesChanged  = false;
        $attrMap            = null;

        if ($originalAttributes->has('stackTrace')) {
            $rawStackTrace = $originalAttributes->get('stackTrace');
            $attrMap       = $originalAttributes->toArray();
            unset($attrMap['stackTrace']);
            $attributesChanged = true;

            if (\is_string($rawStackTrace) && '' !== $rawStackTrace) {
                try {
                    $frames = unserialize($rawStackTrace, ['allowed_classes' => false]);
                    if (\is_array($frames) && [] !== $frames) {
                        foreach (self::extractCodeAttributesFromStackTrace($frames) as $codeKey => $codeValue) {
                            $attrMap[$codeKey] ??= $codeValue;
                        }
                    }
                } catch (\Throwable) {
                }
            }
        }

        if (null !== $attrMap) {
            $sanitizedMap    = self::sanitizeAttributeMap($attrMap, $boundsModified);
            $normalizedAttrs = Attributes::create($sanitizedMap);
        } elseif (self::attributesExceedBounds($originalAttributes)) {
            $sanitizedMap      = self::sanitizeAttributeMap($originalAttributes->toArray(), $boundsModified);
            $normalizedAttrs   = Attributes::create($sanitizedMap);
            $attributesChanged = true;
        } else {
            $normalizedAttrs = $originalAttributes;
        }

        $normalizedEvents = $this->normalizeEvents($span->getEvents());
        $normalizedLinks  = $this->normalizeLinks($span->getLinks());

        $originalResource  = $span->getResource();
        $resourceAttrs     = $originalResource->getAttributes();
        $resourceAdditions = [];

        if (!$resourceAttrs->has('gcp.project_id')) {
            $resolvedProject = $this->resolveProjectId();
            if (null !== $resolvedProject && '' !== $resolvedProject) {
                $resourceAdditions['gcp.project_id'] = $resolvedProject;
            }
        }

        if ('unknown_service:php' === $resourceAttrs->get('service.name')) {
            $serverlessService = $this->resolveServerlessServiceName();
            if (null !== $serverlessService && '' !== $serverlessService) {
                $resourceAdditions['service.name'] = $serverlessService;
            }
        }

        $normalizedResource = [] !== $resourceAdditions
            ? $originalResource->merge(ResourceInfo::create(Attributes::create($resourceAdditions)))
            : $originalResource;

        if (!$attributesChanged && null === $normalizedEvents && null === $normalizedLinks && [] === $resourceAdditions) {
            return $span;
        }

        return new NormalizedSpanData(
            $span,
            $normalizedAttrs,
            $normalizedResource,
            $normalizedEvents,
            $normalizedLinks,
        );
    }

    public static function truncateUtf8Bytes(string $value, int $maxBytes = self::MAX_ATTRIBUTE_BYTES): string
    {
        if (\strlen($value) <= $maxBytes) {
            return $value;
        }

        if (\function_exists('mb_strcut')) {
            return mb_strcut($value, 0, $maxBytes, 'UTF-8');
        }

        $cut = substr($value, 0, $maxBytes);
        while ('' !== $cut && 1 !== preg_match('//u', $cut)) {
            $cut = substr($cut, 0, -1);
        }

        return $cut;
    }

    private static function attributesExceedBounds(AttributesInterface $attributes): bool
    {
        foreach ($attributes as $key => $value) {
            if (\strlen((string) $key) > self::MAX_KEY_BYTES) {
                return true;
            }

            if (\is_string($value) && \strlen($value) > self::MAX_ATTRIBUTE_BYTES) {
                return true;
            }

            if (\is_array($value)) {
                foreach ($value as $item) {
                    if (\is_string($item) && \strlen($item) > self::MAX_ATTRIBUTE_BYTES) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private static function sanitizeAttributeMap(array $attributes, ?bool &$modified = false): array
    {
        $modified  = false;
        $sanitized = [];

        foreach ($attributes as $key => $value) {
            $strKey = (string) $key;
            if (\strlen($strKey) > self::MAX_KEY_BYTES) {
                $strKey   = self::truncateUtf8Bytes($strKey, self::MAX_KEY_BYTES);
                $modified = true;
            }

            if (\is_string($value) && \strlen($value) > self::MAX_ATTRIBUTE_BYTES) {
                $value    = self::truncateUtf8Bytes($value, self::MAX_ATTRIBUTE_BYTES);
                $modified = true;
            } elseif (\is_array($value)) {
                foreach ($value as $idx => $item) {
                    if (\is_string($item) && \strlen($item) > self::MAX_ATTRIBUTE_BYTES) {
                        $value[$idx] = self::truncateUtf8Bytes($item, self::MAX_ATTRIBUTE_BYTES);
                        $modified    = true;
                    }
                }
            }

            $sanitized[$strKey] = $value;
        }

        return $sanitized;
    }

    /**
     * @param list<EventInterface> $events
     *
     * @return null|list<EventInterface>
     */
    private function normalizeEvents(array $events): ?array
    {
        $changed = false;
        $result  = [];

        foreach ($events as $event) {
            $attrs = $event->getAttributes();
            if (!self::attributesExceedBounds($attrs)) {
                $result[] = $event;

                continue;
            }

            $changed      = true;
            $sanitizedMap = self::sanitizeAttributeMap($attrs->toArray());
            $newAttrs     = Attributes::create($sanitizedMap);

            $result[] = new class($event, $newAttrs) implements EventInterface {
                public function __construct(
                    private readonly EventInterface $delegate,
                    private readonly AttributesInterface $attributes,
                ) {}

                public function getName(): string
                {
                    return $this->delegate->getName();
                }

                public function getAttributes(): AttributesInterface
                {
                    return $this->attributes;
                }

                public function getEpochNanos(): int
                {
                    return $this->delegate->getEpochNanos();
                }

                public function getTotalDroppedAttributes(): int
                {
                    return $this->delegate->getTotalDroppedAttributes();
                }
            };
        }

        return $changed ? $result : null;
    }

    /**
     * @param list<LinkInterface> $links
     *
     * @return null|list<LinkInterface>
     */
    private function normalizeLinks(array $links): ?array
    {
        $changed = false;
        $result  = [];

        foreach ($links as $link) {
            $attrs = $link->getAttributes();
            if (!self::attributesExceedBounds($attrs)) {
                $result[] = $link;

                continue;
            }

            $changed      = true;
            $sanitizedMap = self::sanitizeAttributeMap($attrs->toArray());
            $newAttrs     = Attributes::create($sanitizedMap);

            $result[] = new class($link, $newAttrs) implements LinkInterface {
                public function __construct(
                    private readonly LinkInterface $delegate,
                    private readonly AttributesInterface $attributes,
                ) {}

                public function getSpanContext(): SpanContextInterface
                {
                    return $this->delegate->getSpanContext();
                }

                public function getAttributes(): AttributesInterface
                {
                    return $this->attributes;
                }

                public function getTotalDroppedAttributes(): int
                {
                    return $this->delegate->getTotalDroppedAttributes();
                }
            };
        }

        return $changed ? $result : null;
    }

    /**
     * @param array<int|string, mixed> $frames
     *
     * @return array<string, int|string>
     */
    private static function extractCodeAttributesFromStackTrace(array $frames): array
    {
        $nonInstrumentationFrames = [];
        $allValidFrames           = [];

        foreach ($frames as $frame) {
            if (!\is_array($frame)) {
                continue;
            }

            $allValidFrames[] = $frame;

            $class = (string) ($frame['class'] ?? '');
            $file  = (string) ($frame['file']  ?? '');

            if (!str_contains($class, '\Trace\Instrumentation\\') && !str_contains($file, '/Trace/Instrumentation/')) {
                $nonInstrumentationFrames[] = $frame;
            }
        }

        $filteredFrames      = [] !== $nonInstrumentationFrames ? $nonInstrumentationFrames : $allValidFrames;
        $callerIndex         = null;
        $fallbackCallerIndex = null;
        $lines               = [];

        foreach ($filteredFrames as $i => $frame) {
            if (!empty($frame['file'])) {
                $fallbackCallerIndex ??= $i;

                if (null === $callerIndex && !str_contains((string) $frame['file'], '/vendor/')) {
                    $callerIndex = $i;
                }
            }

            $file = (string) ($frame['file'] ?? '[internal function]');
            $call = ($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '');
            $line = isset($frame['line']) ? \sprintf('(%d)', (int) $frame['line']) : '';

            $lines[] = '' !== $call
                ? \sprintf('#%d %s%s: %s()', $i, $file, $line, $call)
                : \sprintf('#%d %s%s', $i, $file, $line);
        }

        $resolvedCallerIndex = $callerIndex ?? $fallbackCallerIndex;
        $attributes          = [];

        if (null !== $resolvedCallerIndex) {
            $callerFrame    = $filteredFrames[$resolvedCallerIndex];
            $enclosingFrame = $filteredFrames[$resolvedCallerIndex + 1] ?? $callerFrame;

            $attributes[TraceAttributes::CODE_FILEPATH] = self::truncateUtf8Bytes((string) $callerFrame['file']);

            if (isset($callerFrame['line'])) {
                $attributes[TraceAttributes::CODE_LINENO] = (int) $callerFrame['line'];
            }

            if (!empty($enclosingFrame['function'])) {
                $attributes[TraceAttributes::CODE_FUNCTION] = self::truncateUtf8Bytes((string) $enclosingFrame['function']);
            }

            if (!empty($enclosingFrame['class'])) {
                $attributes[TraceAttributes::CODE_NAMESPACE] = self::truncateUtf8Bytes((string) $enclosingFrame['class']);
            }
        }

        if ([] !== $lines) {
            $stacktrace                                   = implode("\n", $lines);
            $attributes[TraceAttributes::CODE_STACKTRACE] = self::truncateUtf8Bytes($stacktrace, self::MAX_ATTRIBUTE_BYTES);
        }

        return $attributes;
    }

    private function resolveProjectId(): ?string
    {
        if ($this->projectIdResolved) {
            return $this->projectId;
        }

        $this->projectIdResolved = true;

        $candidates = [
            $_SERVER['GOOGLE_CLOUD_PROJECT'] ?? null,
            getenv('GOOGLE_CLOUD_PROJECT') ?: null,
            $_SERVER['GCLOUD_PROJECT'] ?? null,
            getenv('GCLOUD_PROJECT') ?: null,
        ];

        foreach ($candidates as $candidate) {
            if (\is_string($candidate) && '' !== $candidate) {
                $this->projectId = $candidate;

                return $this->projectId;
            }
        }

        try {
            $psr18Client = new Psr18Client(HttpClient::create(['timeout' => 2.0]));
            $httpHandler = static fn (RequestInterface $request): ResponseInterface => $psr18Client->sendRequest($request);
            $credentials = ApplicationDefaultCredentials::getCredentials(
                [Variables::TRACE_APPEND_SCOPE],
                $httpHandler,
                null,
                new MemoryCacheItemPool(),
            );
            if ($credentials instanceof ProjectIdProviderInterface) {
                $detected = $credentials->getProjectId();
                if (\is_string($detected) && '' !== $detected) {
                    $this->projectId = $detected;
                }
            }
        } catch (\Throwable) {
        }

        return $this->projectId;
    }

    private function resolveServerlessServiceName(): ?string
    {
        $candidates = [
            $_SERVER['K_SERVICE'] ?? null,
            getenv('K_SERVICE') ?: null,
            $_SERVER['GAE_SERVICE'] ?? null,
            getenv('GAE_SERVICE') ?: null,
        ];

        foreach ($candidates as $candidate) {
            if (\is_string($candidate) && '' !== $candidate) {
                return $candidate;
            }
        }

        return null;
    }
}
