<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\Tests;

use AffordableMobiles\OpenTelemetry\CloudTrace\Exporter;
use AffordableMobiles\OpenTelemetry\CloudTrace\SpanExporterFactory;
use PHPUnit\Framework\TestCase;

final class SpanExporterFactoryTest extends TestCase
{
    public function testCreateHandlesFloatAndNonPositiveTimeoutsAndOtlpTracesEndpointFallback(): void
    {
        putenv('OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT=2.5');
        putenv('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=https://telemetry.europe-west1.rep.googleapis.com/v1/traces');

        try {
            $exporter = (new SpanExporterFactory())->create();
            self::assertInstanceOf(Exporter::class, $exporter);

            $transportProp = new \ReflectionProperty(Exporter::class, 'transport');
            $transport     = $transportProp->getValue($exporter);

            $timeoutProp  = new \ReflectionProperty($transport::class, 'timeout');
            $endpointProp = new \ReflectionProperty($transport::class, 'endpoint');

            self::assertSame(2.5, $timeoutProp->getValue($transport));
            self::assertSame('https://telemetry.europe-west1.rep.googleapis.com/v1/traces', $endpointProp->getValue($transport));

            putenv('OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT=0');
            $zeroExporter  = (new SpanExporterFactory())->create();
            $zeroTransport = $transportProp->getValue($zeroExporter);
            self::assertSame(10.0, $timeoutProp->getValue($zeroTransport), 'Zero/non-positive timeout must clamp back to 10.0s.');
        } finally {
            putenv('OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT');
            putenv('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT');
        }
    }
}
