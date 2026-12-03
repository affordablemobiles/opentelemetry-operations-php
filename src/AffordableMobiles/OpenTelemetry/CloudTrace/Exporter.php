<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use OpenTelemetry\Contrib\Otlp\SpanExporter as OtlpSpanExporter;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Psr\Log\NullLogger;

/**
 * Buffers spans in memory during the request (supporting Laravel Debugbar's
 * `Exporter::getSpans()` inspection and zero in-request HTTP calls when paired
 * with `SimpleSpanProcessor`) and flushes a single OTLP batch to Google Cloud's
 * `telemetry.googleapis.com` API on shutdown.
 */
class Exporter implements SpanExporterInterface
{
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
            $exporter        = $this->resolveDelegateExporter();
            $ok              = (bool) $exporter->export($normalizedSpans, $cancellation)->await();

            if (!$ok) {
                $lastError = $this->transport?->getLastError();
                $detail    = null !== $lastError
                    ? (string) $lastError
                    : 'OTLP SpanExporter returned false without throwing an exception.';

                trigger_error(
                    \sprintf('CloudTrace Exporter failed to flush spans: %s', $detail),
                    E_USER_WARNING,
                );

                return false;
            }

            return true;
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
