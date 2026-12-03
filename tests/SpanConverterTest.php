<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\Tests;

use AffordableMobiles\OpenTelemetry\CloudTrace\SpanConverter;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScope;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusData;
use OpenTelemetry\SemConv\TraceAttributes;
use PHPUnit\Framework\TestCase;

final class SpanConverterTest extends TestCase
{
    public function testNanoEpochToZuluZeroPadsMicrosecondsAndNanoseconds(): void
    {
        $converter = new SpanConverter();

        // .005432005s (5,432 microseconds + 5 nanoseconds)
        $spanData = $this->createSpanData(
            startNanos: 1793190422005432005,
            endNanos: 1793190422000000000,
        );

        $googleSpan = $converter->convertSpan($spanData);
        $info       = $googleSpan->info();

        self::assertSame('2026-10-28T12:27:02.005432005Z', $info['startTime']);
        self::assertSame('2026-10-28T12:27:02.000000000Z', $info['endTime']);
    }

    public function testConvertSpanMapsModernSemConvHttpAttributes(): void
    {
        $converter = new SpanConverter();

        $spanData = $this->createSpanData(
            attributes: [
                TraceAttributes::URL_SCHEME                => 'https',
                TraceAttributes::HTTP_REQUEST_METHOD       => 'POST',
                TraceAttributes::HTTP_REQUEST_BODY_SIZE    => 512,
                TraceAttributes::HTTP_RESPONSE_BODY_SIZE   => 2048,
                TraceAttributes::HTTP_ROUTE                => '/checkout/submit',
                TraceAttributes::HTTP_RESPONSE_STATUS_CODE => 200,
                TraceAttributes::URL_FULL                  => 'https://www.affordablemobiles.co.uk/checkout/submit',
                TraceAttributes::USER_AGENT_ORIGINAL       => 'Mozilla/5.0',
                TraceAttributes::SERVER_ADDRESS            => 'www.affordablemobiles.co.uk',
            ],
        );

        $googleSpan = $converter->convertSpan($spanData);
        $info       = $googleSpan->info();
        $attrs      = $info['attributes']['attributeMap'] ?? [];

        self::assertSame('https', $attrs['/http/client_protocol']['stringValue']['value'] ?? null);
        self::assertSame('POST', $attrs['/http/method']['stringValue']['value'] ?? null);
        self::assertSame('512', $attrs['/http/request/size']['stringValue']['value'] ?? null);
        self::assertSame('2048', $attrs['/http/response/size']['stringValue']['value'] ?? null);
        self::assertSame('/checkout/submit', $attrs['/http/route']['stringValue']['value'] ?? null);
        self::assertSame('200', $attrs['/http/status_code']['stringValue']['value'] ?? null);
        self::assertSame('https://www.affordablemobiles.co.uk/checkout/submit', $attrs['/http/url']['stringValue']['value'] ?? null);
        self::assertSame('Mozilla/5.0', $attrs['/http/user_agent']['stringValue']['value'] ?? null);
        self::assertSame('www.affordablemobiles.co.uk', $attrs['/http/host']['stringValue']['value'] ?? null);
    }

    public function testConvertSpanExtractsCodeAttributesFromSerializedStackTrace(): void
    {
        $converter = new SpanConverter();

        $fakeBacktrace = [
            [
                'file'     => '/workspace/vendor/affordablemobiles/g-serverless-support-laravel/src/AffordableMobiles/GServerlessSupportLaravel/Trace/Instrumentation/SimpleSpan.php',
                'line'     => 28,
                'function' => 'debug_backtrace',
            ],
            [
                'file'     => '/workspace/vendor/laravel/framework/src/Illuminate/Database/Connection.php',
                'line'     => 580,
                'function' => 'select',
                'class'    => 'Illuminate\\Database\\Connection',
                'type'     => '->',
            ],
            [
                'file'     => '/workspace/app/Repositories/HandsetRepository.php',
                'line'     => 74,
                'function' => 'get',
                'class'    => 'Illuminate\\Database\\Query\\Builder',
                'type'     => '->',
            ],
            [
                'file'     => '/workspace/app/Http/Controllers/HandsetController.php',
                'line'     => 31,
                'function' => 'findActiveHandsets',
                'class'    => 'App\\Repositories\\HandsetRepository',
                'type'     => '->',
            ],
        ];

        $spanData = $this->createSpanData(
            attributes: [
                'stackTrace' => serialize($fakeBacktrace),
            ],
        );

        $googleSpan = $converter->convertSpan($spanData);
        $info       = $googleSpan->info();
        $attrs      = $info['attributes']['attributeMap'] ?? [];

        self::assertArrayNotHasKey('stackTrace', $info);
        self::assertSame('/workspace/app/Repositories/HandsetRepository.php', $attrs[TraceAttributes::CODE_FILEPATH]['stringValue']['value'] ?? null);
        self::assertSame('74', $attrs[TraceAttributes::CODE_LINENO]['stringValue']['value'] ?? null);
        self::assertSame('findActiveHandsets', $attrs[TraceAttributes::CODE_FUNCTION]['stringValue']['value'] ?? null);
        self::assertSame('App\\Repositories\\HandsetRepository', $attrs[TraceAttributes::CODE_NAMESPACE]['stringValue']['value'] ?? null);
        self::assertStringContainsString('#1 /workspace/app/Repositories/HandsetRepository.php(74): Illuminate\\Database\\Query\\Builder->get()', $attrs[TraceAttributes::CODE_STACKTRACE]['stringValue']['value'] ?? '');
    }

    public function testConvertSpanSanitisesDroppedCountsToStrings(): void
    {
        $converter = new SpanConverter();

        $spanData = $this->createSpanData(
            attributes: [
                'bool.true'  => true,
                'bool.false' => false,
                'list.items' => ['one', 'two', 'three'],
            ],
            droppedEvents: 3,
            droppedLinks: 2,
        );

        $googleSpan = $converter->convertSpan($spanData);
        $info       = $googleSpan->info();
        $attrs      = $info['attributes']['attributeMap'] ?? [];

        self::assertSame('3', $attrs[SpanConverter::KEY_DROPPED_EVENTS_COUNT]['stringValue']['value'] ?? null);
        self::assertSame('2', $attrs[SpanConverter::KEY_DROPPED_LINKS_COUNT]['stringValue']['value'] ?? null);
        self::assertSame('true', $attrs['bool.true']['stringValue']['value'] ?? null);
        self::assertSame('false', $attrs['bool.false']['stringValue']['value'] ?? null);
        self::assertSame('one,two,three', $attrs['list.items']['stringValue']['value'] ?? null);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createSpanData(
        int $startNanos = 1793190422005432005,
        int $endNanos = 1793190422105432005,
        array $attributes = [],
        int $droppedEvents = 0,
        int $droppedLinks = 0,
    ): SpanDataInterface {
        $span = $this->createMock(SpanDataInterface::class);
        $span->method('getTraceId')->willReturn('fd67a05fb757fec062ea19630102d8e6');
        $span->method('getSpanId')->willReturn('1234567890abcdef');
        $span->method('getName')->willReturn('test-span');
        $span->method('getStartEpochNanos')->willReturn($startNanos);
        $span->method('getEndEpochNanos')->willReturn($endNanos);
        $span->method('getParentContext')->willReturn(SpanContext::getInvalid());
        $span->method('getStatus')->willReturn(StatusData::ok());
        $span->method('getInstrumentationScope')->willReturn(new InstrumentationScope('test-scope', '1.0.0', null, Attributes::create([])));
        $span->method('getAttributes')->willReturn(Attributes::create($attributes));
        $span->method('getResource')->willReturn(ResourceInfo::emptyResource());
        $span->method('getEvents')->willReturn([]);
        $span->method('getLinks')->willReturn([]);
        $span->method('getTotalDroppedEvents')->willReturn($droppedEvents);
        $span->method('getTotalDroppedLinks')->willReturn($droppedLinks);

        return $span;
    }
}
