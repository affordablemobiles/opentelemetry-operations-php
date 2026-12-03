<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\Tests;

use AffordableMobiles\OpenTelemetry\CloudTrace\Exporter;
use AffordableMobiles\OpenTelemetry\CloudTrace\SpanExporterFactory;
use PHPUnit\Framework\TestCase;

final class SpanExporterFactoryTest extends TestCase
{
    public function testCreateReturnsExporterWithoutContactingMetadataServer(): void
    {
        $exporter = (new SpanExporterFactory())->create();

        self::assertInstanceOf(Exporter::class, $exporter);
        self::assertTrue($exporter->shutdown());
    }
}
