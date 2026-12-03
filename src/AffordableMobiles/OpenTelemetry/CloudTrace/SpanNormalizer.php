<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\ProjectIdProviderInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SemConv\TraceAttributes;

/**
 * Normalizes spans prior to OTLP serialization:
 *  1. Converts legacy serialized PHP `stackTrace` attributes into standard OTel `code.*` attributes
 *     (supporting up to 64 KiB `code.stacktrace` values on `telemetry.googleapis.com`).
 *  2. Ensures `gcp.project_id` (required by `telemetry.googleapis.com`) and serverless `service.name`
 *     fallbacks are present on the span's `ResourceInfo`.
 */
class SpanNormalizer
{
    private const MAX_ATTRIBUTE_BYTES = 65536;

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
        $normalizedAttrs    = $originalAttributes;
        $droppedAttributes  = $span->getTotalDroppedAttributes();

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

            $normalizedAttrs = Attributes::create($attrMap);
        }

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

        if (!$attributesChanged && [] === $resourceAdditions) {
            return $span;
        }

        return new NormalizedSpanData(
            $span,
            $normalizedAttrs,
            $normalizedResource,
            $droppedAttributes,
        );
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

            $attributes[TraceAttributes::CODE_FILEPATH] = (string) $callerFrame['file'];

            if (isset($callerFrame['line'])) {
                $attributes[TraceAttributes::CODE_LINENO] = (int) $callerFrame['line'];
            }

            if (!empty($enclosingFrame['function'])) {
                $attributes[TraceAttributes::CODE_FUNCTION] = (string) $enclosingFrame['function'];
            }

            if (!empty($enclosingFrame['class'])) {
                $attributes[TraceAttributes::CODE_NAMESPACE] = (string) $enclosingFrame['class'];
            }
        }

        if ([] !== $lines) {
            $stacktrace = implode("\n", $lines);
            if (\strlen($stacktrace) > self::MAX_ATTRIBUTE_BYTES) {
                $stacktrace = substr($stacktrace, 0, self::MAX_ATTRIBUTE_BYTES);
            }

            $attributes[TraceAttributes::CODE_STACKTRACE] = $stacktrace;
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
            $credentials = ApplicationDefaultCredentials::getCredentials([Variables::TRACE_APPEND_SCOPE]);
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
