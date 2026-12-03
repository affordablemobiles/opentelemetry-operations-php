<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use OpenTelemetry\API\LoggerHolder;
use OpenTelemetry\Contrib\Otlp\SpanExporter as OtlpSpanExporter;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * Buffers spans in memory during the request (supporting Laravel Debugbar's
 * `Exporter::getSpans()` inspection and zero in-request HTTP calls when paired
 * with `SimpleSpanProcessor`) and flushes OTLP batches to Google Cloud's
 * `telemetry.googleapis.com` API on shutdown, automatically splitting outlier
 * batches before reaching Google's 8,192-attribute or 4 MiB request ceilings.
 */
class Exporter implements SpanExporterInterface
{
    public const MAX_CHUNK_ATTRIBUTES = 7000;
    public const MAX_CHUNK_BYTES      = 3145728;

    private static ?Exporter $instance = null;

    private bool $running = true;

    /** @var list<SpanDataInterface> */
    private array $batch = [];

    private ?SpanExporterInterface $delegateExporter = null;

    private ?AbstractLogger $partialSuccessLogger = null;

    private ?string $lastExporterDiagnostic = null;

    private readonly ?AuthenticatedOtlpTransport $transport;

    public function __construct(
        AuthenticatedOtlpTransport|SpanExporterInterface $exporterOrTransport,
        private readonly SpanNormalizer $normalizer = new SpanNormalizer(),
        ?AuthenticatedOtlpTransport $transport = null,
        private readonly int $maxChunkAttributes = self::MAX_CHUNK_ATTRIBUTES,
        private readonly int $maxChunkBytes = self::MAX_CHUNK_BYTES,
        private readonly ?\Closure $errorReporter = null,
    ) {
        if ($exporterOrTransport instanceof SpanExporterInterface) {
            $this->delegateExporter = $exporterOrTransport;
            $this->transport        = $transport;
        } else {
            $this->transport = $exporterOrTransport;
        }

        self::$instance = $this;
    }

    /**
     * @param iterable<SpanDataInterface> $batch
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        if (!$this->running) {
            return new CompletedFuture(false);
        }

        foreach ($batch as $span) {
            $this->batch[] = $span;
        }

        return new CompletedFuture(true);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        $this->running = false;

        $flushed = $this->forceFlush($cancellation);

        if (null !== $this->delegateExporter) {
            $this->delegateExporter->shutdown($cancellation);
        }

        return $flushed;
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        if ([] === $this->batch) {
            return true;
        }

        $spans       = $this->batch;
        $this->batch = [];

        try {
            $normalizedSpans = $this->normalizer->normalizeBatch($spans);
            $chunks          = $this->chunkSpans($normalizedSpans);
            $exporter        = $this->resolveDelegateExporter();
            $allSucceeded    = true;

            $hadGlobalLogger = LoggerHolder::isSet();
            $previousLogger  = $hadGlobalLogger ? LoggerHolder::get() : null;
            LoggerHolder::set($this->getPartialSuccessLogger());

            try {
                foreach ($chunks as $chunk) {
                    $this->lastExporterDiagnostic = null;
                    $ok                           = (bool) $exporter->export($chunk, $cancellation)->await();

                    if (!$ok) {
                        $allSucceeded = false;
                        $lastError    = $this->transport?->getLastError();
                        $detail       = null !== $lastError
                            ? (string) $lastError
                            : ($this->lastExporterDiagnostic ?? 'OTLP SpanExporter returned false without throwing an exception.');

                        $this->reportWarning(
                            \sprintf('CloudTrace Exporter failed to flush spans: %s', $detail),
                            $lastError,
                        );
                    }
                }
            } finally {
                if ($hadGlobalLogger && null !== $previousLogger) {
                    LoggerHolder::set($previousLogger);
                } else {
                    LoggerHolder::unset();
                }
            }

            return $allSucceeded;
        } catch (\Throwable $e) {
            $this->reportWarning(
                \sprintf('CloudTrace Exporter failed to flush spans: %s', (string) $e),
                $e,
            );

            return false;
        }
    }

    /**
     * @return list<SpanDataInterface>
     */
    public static function getSpans(): array
    {
        return self::$instance?->batch ?? [];
    }

    private function reportWarning(string $message, ?\Throwable $exception = null): void
    {
        if (null !== $this->errorReporter) {
            try {
                ($this->errorReporter)($message, $exception);

                return;
            } catch (\Throwable) {
            }
        }

        try {
            trigger_error($message, E_USER_WARNING);
        } catch (\Throwable $convertedException) {
            if (\function_exists('report')) {
                try {
                    report($convertedException);

                    return;
                } catch (\Throwable) {
                }
            }

            error_log($message);
        }
    }

    /**
     * Splits normalized spans into chunks staying safely below Google Cloud Telemetry API's
     * 8,192 attributes-per-ResourceSpans limit and 4 MiB OTLP payload limit, accounting for
     * multiple InstrumentationScopes or ResourceInfo objects within a single batch.
     *
     * @param list<SpanDataInterface> $spans
     *
     * @return list<list<SpanDataInterface>>
     */
    private function chunkSpans(array $spans): array
    {
        $chunks          = [];
        $currentChunk    = [];
        $chunkAttributes = 0;
        $chunkBytes      = 0;
        $seenResources   = [];
        $seenScopes      = [];

        foreach ($spans as $span) {
            [$spanAttributes, $spanBytes] = self::estimateSpanCost($span);

            $resource   = $span->getResource();
            $scope      = $span->getInstrumentationScope();
            $resourceId = spl_object_id($resource);
            $scopeId    = spl_object_id($scope);

            $addedResourceAttrs = 0;
            $addedResourceBytes = 0;
            if (!isset($seenResources[$resourceId])) {
                $resourceAttrs      = $resource->getAttributes();
                $addedResourceAttrs = $resourceAttrs->count();
                $addedResourceBytes = self::estimateAttributesBytes($resourceAttrs);
            }

            $addedScopeAttrs = 0;
            $addedScopeBytes = 0;
            if (!isset($seenScopes[$scopeId])) {
                $scopeAttrs      = $scope->getAttributes();
                $addedScopeAttrs = $scopeAttrs->count();
                $addedScopeBytes = self::estimateAttributesBytes($scopeAttrs);
            }

            $deltaAttributes = $spanAttributes + $addedResourceAttrs + $addedScopeAttrs;
            $deltaBytes      = $spanBytes      + $addedResourceBytes + $addedScopeBytes;

            if (
                [] !== $currentChunk
                && (
                    ($chunkAttributes + $deltaAttributes) > $this->maxChunkAttributes
                    || ($chunkBytes + $deltaBytes)        > $this->maxChunkBytes
                )
            ) {
                $chunks[]        = $currentChunk;
                $currentChunk    = [];
                $chunkAttributes = 0;
                $chunkBytes      = 0;
                $seenResources   = [];
                $seenScopes      = [];

                $resourceAttrs   = $resource->getAttributes();
                $scopeAttrs      = $scope->getAttributes();
                $deltaAttributes = $spanAttributes                       + $resourceAttrs->count() + $scopeAttrs->count();
                $deltaBytes      = $spanBytes                            + self::estimateAttributesBytes($resourceAttrs) + self::estimateAttributesBytes($scopeAttrs);
            }

            $seenResources[$resourceId] = true;
            $seenScopes[$scopeId]       = true;
            $currentChunk[]             = $span;
            $chunkAttributes += $deltaAttributes;
            $chunkBytes      += $deltaBytes;
        }

        if ([] !== $currentChunk) {
            $chunks[] = $currentChunk;
        }

        return $chunks;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function estimateSpanCost(SpanDataInterface $span): array
    {
        $attributes = $span->getAttributes()->count();
        $bytes      = 128 + \strlen($span->getName()) + self::estimateAttributesBytes($span->getAttributes());

        foreach ($span->getEvents() as $event) {
            $eventAttrs  = $event->getAttributes();
            $attributes += $eventAttrs->count();
            $bytes      += 64 + \strlen($event->getName()) + self::estimateAttributesBytes($eventAttrs);
        }

        foreach ($span->getLinks() as $link) {
            $linkAttrs   = $link->getAttributes();
            $attributes += $link->getAttributes()->count();
            $bytes      += 64 + self::estimateAttributesBytes($linkAttrs);
        }

        return [$attributes, $bytes];
    }

    private static function estimateAttributesBytes(AttributesInterface $attributes): int
    {
        $bytes = 0;

        foreach ($attributes as $key => $value) {
            $bytes += \strlen((string) $key) + 8;

            if (\is_string($value)) {
                $bytes += \strlen($value);
            } elseif (\is_array($value)) {
                foreach ($value as $item) {
                    $bytes += \is_string($item) ? (\strlen($item) + 4) : 8;
                }
            } else {
                $bytes += 8;
            }
        }

        return $bytes;
    }

    private function getPartialSuccessLogger(): AbstractLogger
    {
        if (null !== $this->partialSuccessLogger) {
            return $this->partialSuccessLogger;
        }

        $this->partialSuccessLogger = new class(function (string $message, ?\Throwable $exception): void {
            $this->reportWarning($message, $exception);
        }, function (string $diagnostic): void {
            $this->lastExporterDiagnostic = $diagnostic;
        }) extends AbstractLogger {
            public function __construct(
                private readonly \Closure $onWarning,
                private readonly \Closure $onErrorDiagnostic,
            ) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $levelStr = (string) $level;
                if (LogLevel::WARNING !== $levelStr && LogLevel::ERROR !== $levelStr) {
                    return;
                }

                $parts = [(string) $message];
                foreach ($context as $k => $v) {
                    if (\is_scalar($v)) {
                        $parts[] = \sprintf('%s=%s', (string) $k, (string) $v);
                    }
                }

                $formatted = implode(', ', $parts);

                if (LogLevel::WARNING === $levelStr) {
                    $exception = ($context['exception'] ?? null) instanceof \Throwable
                        ? $context['exception']
                        : null;

                    ($this->onWarning)(
                        \sprintf('CloudTrace Exporter warning: %s', $formatted),
                        $exception,
                    );

                    return;
                }

                // OTLP SpanExporter 1.x logs partial rejections at ERROR level and returns false
                ($this->onErrorDiagnostic)($formatted);
            }
        };

        return $this->partialSuccessLogger;
    }

    private function resolveDelegateExporter(): SpanExporterInterface
    {
        if (null !== $this->delegateExporter) {
            return $this->delegateExporter;
        }

        if (null === $this->transport) {
            throw new \LogicException('Neither a SpanExporterInterface nor an AuthenticatedOtlpTransport was configured.');
        }

        $reflection = new \ReflectionClass(OtlpSpanExporter::class);
        $paramCount = $reflection->getConstructor()?->getNumberOfParameters() ?? 1;

        $this->delegateExporter = $paramCount >= 2
            ? new OtlpSpanExporter($this->transport, $this->getPartialSuccessLogger())
            : new OtlpSpanExporter($this->transport);

        return $this->delegateExporter;
    }
}
