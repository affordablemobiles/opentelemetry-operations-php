<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

class SpanExporterFactory implements SpanExporterFactoryInterface
{
    public function create(): SpanExporterInterface
    {
        $endpoint = Configuration::has(Variables::OTEL_EXPORTER_CLOUD_TRACE_ENDPOINT)
            ? Configuration::getString(Variables::OTEL_EXPORTER_CLOUD_TRACE_ENDPOINT)
            : Variables::DEFAULT_OTLP_ENDPOINT;

        $timeout = Configuration::has(Variables::OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT)
            ? (float) Configuration::getInt(Variables::OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT)
            : 10.0;

        $transport = new AuthenticatedOtlpTransport(
            endpoint: $endpoint,
            timeout: $timeout,
        );

        return new Exporter($transport);
    }
}
