<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

class SpanExporterFactory implements SpanExporterFactoryInterface
{
    public function __construct(
        private readonly ?\Closure $errorReporter = null,
    ) {}

    public function create(): SpanExporterInterface
    {
        $endpoint = self::resolveEndpoint();
        $timeout  = self::resolveTimeout();

        $transport = new AuthenticatedOtlpTransport(
            endpoint: $endpoint,
            timeout: $timeout,
        );

        return new Exporter(
            exporterOrTransport: $transport,
            errorReporter: $this->errorReporter,
        );
    }

    private static function resolveEndpoint(): string
    {
        foreach ([Variables::OTEL_EXPORTER_CLOUD_TRACE_ENDPOINT, Variables::OTEL_EXPORTER_OTLP_TRACES_ENDPOINT] as $var) {
            try {
                if (Configuration::has($var)) {
                    $value = trim(Configuration::getString($var));
                    if ('' !== $value) {
                        return $value;
                    }
                }
            } catch (\Throwable) {
            }
        }

        return Variables::DEFAULT_OTLP_ENDPOINT;
    }

    private static function resolveTimeout(): float
    {
        try {
            if (Configuration::has(Variables::OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT)) {
                $raw = trim(Configuration::getString(Variables::OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT));
                if (is_numeric($raw)) {
                    $parsed = (float) $raw;
                    if ($parsed > 0.0) {
                        return $parsed;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return 10.0;
    }
}
