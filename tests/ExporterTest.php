<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\Tests;

use AffordableMobiles\OpenTelemetry\CloudTrace\Exporter;
use Google\Cloud\Trace\Trace;
use Google\Cloud\Trace\TraceClient;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScope;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusData;
use PHPUnit\Framework\TestCase;

final class ExporterTest extends TestCase
{
    public function testShutdownSkipsInsertWhenBatchIsEmpty(): void
    {
        $traceClient = $this->createMock(TraceClient::class);
        $traceClient->expects(self::never())->method('insert');

        $exporter = new Exporter($traceClient);

        self::assertSame([], Exporter::getSpans());
        self::assertTrue($exporter->shutdown());
    }

    public function testExportBuffersSpansAndShutdownFlushesOnceAndDrainsBatch(): void
    {
        $traceClient = $this->createMock(TraceClient::class);
        $traceClient
            ->expects(self::once())
            ->method('insert')
            ->with(self::callback(static function (Trace $trace): bool {
                return 1 === \count($trace->spans());
            }))
            ->willReturn(true)
        ;

        $exporter = new Exporter($traceClient);
        $spanData = $this->createMockSpanData();

        $future = $exporter->export([$spanData]);
        self::assertTrue($future->await());
        self::assertCount(1, Exporter::getSpans());

        self::assertTrue($exporter->shutdown());
        self::assertSame([], Exporter::getSpans());

        // Second shutdown/forceFlush must be a no-op since batch was drained
        self::assertTrue($exporter->forceFlush());
    }

    public function testForceFlushCatchesThrowableAndTriggersUserWarning(): void
    {
        $traceClient = $this->createMock(TraceClient::class);
        $traceClient
            ->expects(self::once())
            ->method('insert')
            ->willThrowException(new \RuntimeException('RATE_LIMIT_EXCEEDED: Quota exceeded'))
        ;

        $exporter = new Exporter($traceClient);
        $exporter->export([$this->createMockSpanData()]);

        $capturedErrno  = null;
        $capturedErrstr = null;

        set_error_handler(static function (int $errno, string $errstr) use (&$capturedErrno, &$capturedErrstr): bool {
            $capturedErrno  = $errno;
            $capturedErrstr = $errstr;

            return true;
        });

        try {
            $result = $exporter->forceFlush();
        } finally {
            restore_error_handler();
        }

        self::assertFalse($result);
        self::assertSame(E_USER_WARNING, $capturedErrno);
        self::assertNotNull($capturedErrstr);
        self::assertStringContainsString('CloudTrace Exporter failed to flush spans:', $capturedErrstr);
        self::assertStringContainsString('RATE_LIMIT_EXCEEDED: Quota exceeded', $capturedErrstr);
    }

    private function createMockSpanData(): SpanDataInterface
    {
        $span = $this->createMock(SpanDataInterface::class);
        $span->method('getTraceId')->willReturn('fd67a05fb757fec062ea19630102d8e6');
        $span->method('getSpanId')->willReturn('1234567890abcdef');
        $span->method('getName')->willReturn('GET /phones');
        $span->method('getStartEpochNanos')->willReturn(1793190422005432005);
        $span->method('getEndEpochNanos')->willReturn(1793190422105432005);
        $span->method('getParentContext')->willReturn(SpanContext::getInvalid());
        $span->method('getStatus')->willReturn(StatusData::unset());
        $span->method('getInstrumentationScope')->willReturn(new InstrumentationScope('test-scope', '1.0.0', null, Attributes::create([])));
        $span->method('getAttributes')->willReturn(Attributes::create([]));
        $span->method('getResource')->willReturn(ResourceInfo::emptyResource());
        $span->method('getEvents')->willReturn([]);
        $span->method('getLinks')->willReturn([]);
        $span->method('getTotalDroppedEvents')->willReturn(0);
        $span->method('getTotalDroppedLinks')->willReturn(0);

        return $span;
    }
}
