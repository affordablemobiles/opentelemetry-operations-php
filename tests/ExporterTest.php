<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\Tests;

use AffordableMobiles\OpenTelemetry\CloudTrace\AuthenticatedOtlpTransport;
use AffordableMobiles\OpenTelemetry\CloudTrace\Exporter;
use AffordableMobiles\OpenTelemetry\CloudTrace\SpanNormalizer;
use Google\Auth\FetchAuthTokenInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTracePartialSuccess;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceResponse;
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

    public function testExportBuffersSpansAndCachesOAuthTokenAcrossMultipleChunks(): void
    {
        $capturedPayloads = [];
        $capturedHeaders  = [];

        $credentials = $this->createMock(FetchAuthTokenInterface::class);
        $credentials->expects(self::once())
            ->method('fetchAuthToken')
            ->willReturn([
                'access_token' => 'ya29.cached-token',
                'expires_in'   => 3600,
            ]);

        $mockInnerTransport = $this->createMock(TransportInterface::class);
        $mockInnerTransport->expects(self::exactly(2))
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

        $exporter = new Exporter(
            exporterOrTransport: $transport,
            normalizer: new SpanNormalizer('a1comms-frontend-development'),
            maxChunkAttributes: 5,
        );

        $exporter->export([
            $this->createDummySpan(['a1' => '1', 'a2' => '2', 'a3' => '3']),
            $this->createDummySpan(['b1' => '1', 'b2' => '2', 'b3' => '3']),
        ]);

        self::assertCount(2, Exporter::getSpans());
        self::assertCount(0, $capturedPayloads, 'No network call should occur during export() before shutdown.');

        self::assertTrue($exporter->shutdown());
        self::assertSame([], Exporter::getSpans(), 'Batch must be drained on flush.');
        self::assertCount(2, $capturedPayloads, '2 chunks sent while reusing 1 cached ADC token fetch.');
        self::assertSame('https://telemetry.googleapis.com/v1/traces', $capturedHeaders['endpoint']);
        self::assertSame('application/x-protobuf', $capturedHeaders['contentType']);
        self::assertSame(['Authorization' => 'Bearer ya29.cached-token'], $capturedHeaders['headers']);

        self::assertTrue($exporter->forceFlush());
        self::assertCount(2, $capturedPayloads);
    }

    public function testPartialSuccessRejectedSpansForwardsWarningToErrorReporter(): void
    {
        $partial = new ExportTracePartialSuccess();
        $partial->setRejectedSpans(3);
        $partial->setErrorMessage('Span attribute limit exceeded');

        $responseProto = new ExportTraceServiceResponse();
        $responseProto->setPartialSuccess($partial);

        $credentials = $this->createMock(FetchAuthTokenInterface::class);
        $credentials->method('fetchAuthToken')->willReturn(['access_token' => 'ya29.mock']);

        $mockInnerTransport = $this->createMock(TransportInterface::class);
        $mockInnerTransport->method('send')
            ->willReturn(new CompletedFuture($responseProto->serializeToString()));

        $transport = new AuthenticatedOtlpTransport(
            credentialsFactory: static fn (): FetchAuthTokenInterface => $credentials,
            transportBuilder: static fn (): TransportInterface => $mockInnerTransport,
        );

        $reportedWarnings = [];
        $exporter         = new Exporter(
            exporterOrTransport: $transport,
            normalizer: new SpanNormalizer('test-project'),
            errorReporter: static function (string $msg, ?\Throwable $ex) use (&$reportedWarnings): void {
                $reportedWarnings[] = [$msg, $ex];
            },
        );

        $exporter->export([$this->createDummySpan()]);
        $exporter->forceFlush();

        self::assertCount(1, $reportedWarnings);
        self::assertStringContainsString('Span attribute limit exceeded', $reportedWarnings[0][0]);
        self::assertStringContainsString('3', $reportedWarnings[0][0]);
    }

    public function testHttpErrorResponseBodySnippetIsCapturedViaRecordHttpError(): void
    {
        $credentials = $this->createMock(FetchAuthTokenInterface::class);
        $credentials->method('fetchAuthToken')->willReturn(['access_token' => 'ya29.mock']);

        $transport = new AuthenticatedOtlpTransport(
            endpoint: 'https://telemetry.googleapis.com/v1/traces',
            credentialsFactory: static fn (): FetchAuthTokenInterface => $credentials,
        );

        $ref    = new \ReflectionMethod(AuthenticatedOtlpTransport::class, 'recordHttpError');
        $psrReq = (new Psr17Factory())->createRequest('POST', 'https://telemetry.googleapis.com/v1/traces');
        $psrRes = new Response(403, [], '{"error":{"code":403,"message":"Permission telemetry.traces.write denied on resource projects/test"}}');

        $ref->invoke($transport, 403, $psrRes, $psrReq);

        $prop = new \ReflectionProperty(AuthenticatedOtlpTransport::class, 'lastHttpError');
        $err  = $prop->getValue($transport);

        self::assertInstanceOf(\RuntimeException::class, $err);
        self::assertStringContainsString('OTLP HTTP 403', $err->getMessage());
        self::assertStringContainsString('Permission telemetry.traces.write denied', $err->getMessage());
    }

    public function testForceFlushNeverThrowsEvenIfErrorHandlerConvertsWarningToException(): void
    {
        $delegate = $this->createMock(SpanExporterInterface::class);
        $delegate->method('export')->willThrowException(new \RuntimeException('Simulated transport crash'));

        $exporter = new Exporter($delegate, new SpanNormalizer('test-project'));
        $exporter->export([$this->createDummySpan()]);

        set_error_handler(static function (int $errno, string $errstr): bool {
            throw new \ErrorException($errstr, 0, $errno);
        });

        try {
            $result = $exporter->forceFlush();
        } finally {
            restore_error_handler();
        }

        self::assertFalse($result, 'Exporter::forceFlush must swallow ErrorException thrown by framework error handlers.');
    }

    public function testForceFlushSplitsBatchWhenCumulativeAttributesExceed7000(): void
    {
        $exportedChunks = [];
        $delegate       = $this->createMock(SpanExporterInterface::class);
        $delegate->method('export')
            ->willReturnCallback(static function (iterable $batch) use (&$exportedChunks) {
                $exportedChunks[] = \is_array($batch) ? $batch : iterator_to_array($batch);

                return new CompletedFuture(true);
            });

        $exporter = new Exporter($delegate, new SpanNormalizer('test-project'));

        $tenAttrs = [];
        for ($i = 0; $i < 10; ++$i) {
            $tenAttrs['attr_'.$i] = 'val_'.$i;
        }

        $spans = [];
        for ($s = 0; $s < 750; ++$s) {
            $spans[] = $this->createDummySpan($tenAttrs);
        }

        $exporter->export($spans);
        self::assertTrue($exporter->forceFlush());

        self::assertCount(2, $exportedChunks);
        self::assertSame(750, \count($exportedChunks[0]) + \count($exportedChunks[1]));
    }

    public function testForceFlushSplitsBatchWhenEstimatedBytesExceed3MiB(): void
    {
        $exportedChunks = [];
        $delegate       = $this->createMock(SpanExporterInterface::class);
        $delegate->method('export')
            ->willReturnCallback(static function (iterable $batch) use (&$exportedChunks) {
                $exportedChunks[] = \is_array($batch) ? $batch : iterator_to_array($batch);

                return new CompletedFuture(true);
            });

        $exporter     = new Exporter($delegate, new SpanNormalizer('test-project'));
        $largeSqlAttr = ['db.statement' => str_repeat('S', 60000)];

        $spans = [];
        for ($s = 0; $s < 60; ++$s) {
            $spans[] = $this->createDummySpan($largeSqlAttr);
        }

        $exporter->export($spans);
        self::assertTrue($exporter->forceFlush());

        self::assertCount(2, $exportedChunks);
        self::assertSame(60, \count($exportedChunks[0]) + \count($exportedChunks[1]));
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

    /**
     * @param array<string, mixed> $attributes
     */
    private function createDummySpan(array $attributes = ['http.request.method' => 'GET']): SpanDataInterface
    {
        $span  = $this->createMock(SpanDataInterface::class);
        $ctx   = SpanContext::create('0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331');
        $scope = new InstrumentationScope('test-scope', '1.0.0', null, Attributes::create([]));
        $res   = ResourceInfo::create(Attributes::create([
            'gcp.project_id' => 'test-project',
            'service.name'   => 'default',
        ]));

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
        $span->method('getInstrumentationScope')->willReturn($scope);
        $span->method('getResource')->willReturn($res);
        $span->method('getAttributes')->willReturn(Attributes::create($attributes));
        $span->method('getLinks')->willReturn([]);
        $span->method('getEvents')->willReturn([]);
        $span->method('getStatus')->willReturn(StatusData::unset());
        $span->method('getTotalDroppedEvents')->willReturn(0);
        $span->method('getTotalDroppedLinks')->willReturn(0);

        return $span;
    }
}
