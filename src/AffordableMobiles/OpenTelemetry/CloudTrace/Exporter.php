<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use OpenTelemetry\Contrib\Otlp\SpanExporter as OtlpSpanExporter;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Psr\Log\NullLogger;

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

    private readonly ?AuthenticatedOtlpTransport $transport;

    public function __construct(
        AuthenticatedOtlpTransport|SpanExporterInterface $exporterOrTransport,
        private readonly SpanNormalizer $normalizer = new SpanNormalizer(),
        ?AuthenticatedOtlpTransport $transport = null,
        private readonly int $maxChunkAttributes = self::MAX_CHUNK_ATTRIBUTES,
        private readonly int $maxChunkBytes = self::MAX_CHUNK_BYTES,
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

            foreach ($chunks as $chunk) {
                $ok = (bool) $exporter->export($chunk, $cancellation)->await();

                if (!$ok) {
                    $allSucceeded = false;
                    $lastError    = $this->transport?->getLastError();
                    $detail       = null !== $lastError
                        ? (string) $lastError
                        : 'OTLP SpanExporter returned false without throwing an exception.';

                    trigger_error(
                        \sprintf('CloudTrace Exporter failed to flush spans: %s', $detail),
                        E_USER_WARNING,
                    );
                }
            }

            return $allSucceeded;
        } catch (\Throwable $e) {
            trigger_error(
                \sprintf('CloudTrace Exporter failed to flush spans: %s', (string) $e),
                E_USER_WARNING,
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

    /**
     * Splits normalized spans into chunks staying safely below Google Cloud Telemetry API's
     * 8,192 attributes-per-ResourceSpans limit and 4 MiB OTLP payload limit.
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

        foreach ($spans as $span) {
            [$spanAttributes, $spanBytes] = self::estimateSpanCost($span);

            if ([] === $currentChunk) {
                $resourceAttrs   = $span->getResource()->getAttributes();
                $scopeAttrs      = $span->getInstrumentationScope()->getAttributes();
                $chunkAttributes = $resourceAttrs->count()                       + $scopeAttrs->count();
                $chunkBytes      = self::estimateAttributesBytes($resourceAttrs) + self::estimateAttributesBytes($scopeAttrs);
            } elseif (
                ($chunkAttributes + $spanAttributes) > $this->maxChunkAttributes
                || ($chunkBytes + $spanBytes)        > $this->maxChunkBytes
            ) {
                $chunks[]        = $currentChunk;
                $currentChunk    = [];
                $resourceAttrs   = $span->getResource()->getAttributes();
                $scopeAttrs      = $span->getInstrumentationScope()->getAttributes();
                $chunkAttributes = $resourceAttrs->count()                       + $scopeAttrs->count();
                $chunkBytes      = self::estimateAttributesBytes($resourceAttrs) + self::estimateAttributesBytes($scopeAttrs);
            }

            $currentChunk[]   = $span;
            $chunkAttributes += $spanAttributes;
            $chunkBytes      += $spanBytes;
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
            $attributes += $linkAttrs->count();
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
            ? new OtlpSpanExporter($this->transport, new NullLogger())
            : new OtlpSpanExporter($this->transport);

        return $this->delegateExporter;
    }
}
