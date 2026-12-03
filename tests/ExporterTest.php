<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\Tests;

use AffordableMobiles\OpenTelemetry\CloudTrace\AuthenticatedOtlpTransport;
use AffordableMobiles\OpenTelemetry\CloudTrace\Exporter;
use AffordableMobiles\OpenTelemetry\CloudTrace\SpanNormalizer;
use Google\Auth\FetchAuthTokenInterface;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScope;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\StatusData;
use PHPUnit\Framework\TestCase;

final class ExporterTest extends TestCase
{
    public function testShutdownSkipsExportAndAuthWhenBatchIsEmpty(): void
    {
        $credentialsCalled = false;
        $transport         = new AuthenticatedOtlpTransport(
            credentialsFactory: static function () use (&$credentialsCalled): FetchAuthTokenInterface {
                $credentialsCalled = true;

                throw new \RuntimeException('Should not be called when batch is empty');
            },
        );

        $exporter = new Exporter($transport, new SpanNormalizer('test-project'));

        self::assertTrue($exporter->shutdown());
        self::assertFalse($credentialsCalled, 'ADC credentials must not be fetched when 0 spans were recorded.');
    }

    public function testExportBuffersSpansAndShutdownSerializesOtlpProtobufOnceAndDrainsBatch(): void
    {
        $capturedPayloads = [];
        $capturedHeaders  = [];

        $credentials = $this->createMock(FetchAuthTokenInterface::class);
        $credentials->expects(self::once())
            ->method('fetchAuthToken')
            ->willReturn(['access_token' => 'ya29.mock-token']);

        $mockInnerTransport = $this->createMock(TransportInterface::class);
        $mockInnerTransport->expects(self::once())
            ->method('send')
            ->willReturnCallback(static function (string $payload) use (&$capturedPayloads) {
                $capturedPayloads[] = $payload;

                return new CompletedFuture('');
            });

        $transport = new AuthenticatedOtlpTransport(
            endpoint: 'https://telemetry.googleapis.com/v1/traces',
            timeout: 10.0,
            credentialsFactory: static fn (): FetchAuthTokenInterface => $credentials,
            transportBuilder: static function (string $endpoint, string $contentType, array $headers, float $timeout) use (&$capturedHeaders, $mockInnerTransport): TransportInterface {
                $capturedHeaders = [
                    'endpoint'    => $endpoint,
                    'contentType' => $contentType,
                    'headers'     => $headers,
                    'timeout'     => $timeout,
                ];

                return $mockInnerTransport;
            },
        );

        $exporter = new Exporter($transport, new SpanNormalizer('a1comms-frontend-development'));
        $span     = $this->createDummySpan();

        self::assertTrue($exporter->export([$span])->await());
        self::assertCount(1, Exporter::getSpans());
        self::assertCount(0, $capturedPayloads, 'No network call should occur during export() before shutdown.');

        self::assertTrue($exporter->shutdown());
        self::assertSame([], Exporter::getSpans(), 'Batch must be drained on flush.');
        self::assertCount(1, $capturedPayloads);
        self::assertNotEmpty($capturedPayloads[0]);
        self::assertSame('https://telemetry.googleapis.com/v1/traces', $capturedHeaders['endpoint']);
        self::assertSame('application/x-protobuf', $capturedHeaders['contentType']);
        self::assertSame(['Authorization' => 'Bearer ya29.mock-token'], $capturedHeaders['headers']);

        // Second flush must be a no-op
        self::assertTrue($exporter->forceFlush());
        self::assertCount(1, $capturedPayloads);
    }

    public function testForceFlushTriggersUserWarningWhenOtlpTransportFails(): void
    {
        $credentials = $this->createMock(FetchAuthTokenInterface::class);
        $credentials->method('fetchAuthToken')->willReturn(['access_token' => 'ya29.mock-token']);

        $mockInnerTransport = $this->createMock(TransportInterface::class);
        $mockInnerTransport->method('send')
            ->willReturn(new ErrorFuture(new \RuntimeException('HTTP 403 PERMISSION_DENIED from telemetry.googleapis.com')));

        $transport = new AuthenticatedOtlpTransport(
            credentialsFactory: static fn (): FetchAuthTokenInterface => $credentials,
            transportBuilder: static fn (): TransportInterface => $mockInnerTransport,
        );

        $exporter = new Exporter($transport, new SpanNormalizer('test-project'));
        $exporter->export([$this->createDummySpan()]);

        $capturedWarning = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$capturedWarning): bool {
            if (E_USER_WARNING === $errno) {
                $capturedWarning = $errstr;

                return true;
            }

            return false;
        });

        try {
            $result = $exporter->forceFlush();
        } finally {
            restore_error_handler();
        }

        self::assertFalse($result);
        self::assertNotNull($capturedWarning);
        self::assertStringContainsString('CloudTrace Exporter failed to flush spans:', $capturedWarning);
        self::assertStringContainsString('HTTP 403 PERMISSION_DENIED from telemetry.googleapis.com', $capturedWarning);
    }

    public function testForceFlushTriggersUserWarningWhenDelegateThrowsDirectly(): void
    {
        $delegate = $this->createMock(SpanExporterInterface::class);
        $delegate->method('export')->willThrowException(new \RuntimeException('Direct exporter failure'));

        $exporter = new Exporter($delegate, new SpanNormalizer('test-project'));
        $exporter->export([$this->createDummySpan()]);

        $capturedWarning = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$capturedWarning): bool {
            if (E_USER_WARNING === $errno) {
                $capturedWarning = $errstr;

                return true;
            }

            return false;
        });

        try {
            $result = $exporter->forceFlush();
        } finally {
            restore_error_handler();
        }

        self::assertFalse($result);
        self::assertNotNull($capturedWarning);
        self::assertStringContainsString('Direct exporter failure', $capturedWarning);
    }

    private function createDummySpan(): SpanDataInterface
    {
        $span = $this->createMock(SpanDataInterface::class);
        $ctx  = SpanContext::create('0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331');

        $span->method('getName')->willReturn('GET /test');
        $span->method('getKind')->willReturn(SpanKind::KIND_SERVER);
        $span->method('getContext')->willReturn($ctx);
        $span->method('getParentContext')->willReturn(SpanContext::getInvalid());
        $span->method('getParentSpanId')->willReturn('');
        $span->method('getSpanId')->willReturn('b7ad6b7169203331');
        $span->method('getTraceId')->willReturn('0af7651916cd43dd8448eb211c80319c');
        $span->method('hasEnded')->willReturn(true);
        $span->method('getStartEpochNanos')->willReturn(1793190422005432005);
        $span->method('getEndEpochNanos')->willReturn(1793190422105432005);
        $span->method('getInstrumentationScope')->willReturn(new InstrumentationScope('test-scope', '1.0.0', null, Attributes::create([])));
        $span->method('getResource')->willReturn(ResourceInfo::create(Attributes::create(['service.name' => 'default'])));
        $span->method('getAttributes')->willReturn(Attributes::create(['http.request.method' => 'GET']));
        $span->method('getLinks')->willReturn([]);
        $span->method('getEvents')->willReturn([]);
        $span->method('getStatus')->willReturn(StatusData::unset());
        $span->method('getTotalDroppedAttributes')->willReturn(0);
        $span->method('getTotalDroppedEvents')->willReturn(0);
        $span->method('getTotalDroppedLinks')->willReturn(0);

        return $span;
    }
}
