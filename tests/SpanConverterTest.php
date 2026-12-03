<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\Tests;

use AffordableMobiles\OpenTelemetry\CloudTrace\SpanNormalizer;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScope;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusData;
use OpenTelemetry\SemConv\TraceAttributes;
use PHPUnit\Framework\TestCase;

final class SpanConverterTest extends TestCase
{
    public function testNormalizerExtractsFull64KiBCodeAttributesAndRemovesRawStackTrace(): void
    {
        $frames = [
            [
                'file'     => '/workspace/src/Trace/Instrumentation/Guzzle/GuzzleInstrumentation.php',
                'line'     => 44,
                'class'    => 'AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle\GuzzleInstrumentation',
                'type'     => '::',
                'function' => 'pre',
            ],
            [
                'file'     => '/workspace/vendor/guzzlehttp/guzzle/src/Client.php',
                'line'     => 189,
                'class'    => 'GuzzleHttp\Client',
                'type'     => '->',
                'function' => 'transfer',
            ],
            [
                'file'     => '/workspace/app/Services/OrderService.php',
                'line'     => 142,
                'class'    => 'GuzzleHttp\Client',
                'type'     => '->',
                'function' => 'request',
            ],
            [
                'file'     => '/workspace/app/Http/Controllers/CheckoutController.php',
                'line'     => 88,
                'class'    => 'App\Services\OrderService',
                'type'     => '->',
                'function' => 'submitOrder',
            ],
        ];

        for ($i = 0; $i < 15; ++$i) {
            $frames[] = [
                'file'     => '/workspace/app/Pipeline/MiddlewareStage'.$i.'.php',
                'line'     => 20 + $i,
                'class'    => 'App\Pipeline\MiddlewareStage'.$i,
                'type'     => '->',
                'function' => 'handle',
            ];
        }

        $span = $this->buildSpan(
            attributes: [
                'http.request.method' => 'POST',
                'stackTrace'          => serialize($frames),
            ],
            resourceAttributes: [
                'service.name' => 'unknown_service:php',
            ],
        );

        $_SERVER['GAE_SERVICE'] = 'checkout-service';

        try {
            $normalizer = new SpanNormalizer('universal-checkout-development');
            $normalized = $normalizer->normalize($span);
        } finally {
            unset($_SERVER['GAE_SERVICE']);
        }

        $attrs = $normalized->getAttributes();
        self::assertFalse($attrs->has('stackTrace'), 'Raw serialized stackTrace must be stripped before OTLP export.');
        self::assertSame('POST', $attrs->get('http.request.method'));
        self::assertSame('/workspace/app/Services/OrderService.php', $attrs->get(TraceAttributes::CODE_FILEPATH));
        self::assertSame(142, $attrs->get(TraceAttributes::CODE_LINENO));
        self::assertSame('submitOrder', $attrs->get(TraceAttributes::CODE_FUNCTION));
        self::assertSame('App\Services\OrderService', $attrs->get(TraceAttributes::CODE_NAMESPACE));

        $formattedTrace = $attrs->get(TraceAttributes::CODE_STACKTRACE);
        self::assertIsString($formattedTrace);
        self::assertGreaterThan(500, \strlen($formattedTrace), 'OTLP stacktrace must not be truncated at 256 bytes.');
        self::assertStringNotContainsString('GuzzleInstrumentation', $formattedTrace);
        self::assertStringStartsWith('#0 /workspace/vendor/guzzlehttp/guzzle/src/Client.php(189):', $formattedTrace);

        $resAttrs = $normalized->getResource()->getAttributes();
        self::assertSame('universal-checkout-development', $resAttrs->get('gcp.project_id'));
        self::assertSame('checkout-service', $resAttrs->get('service.name'));
    }

    public function testTruncatesOversizedMultibyteUtf8SqlAndKeyWithoutSplittingCodepoints(): void
    {
        // Place a 3-byte UTF-8 Euro sign ('€' = \xE2\x82\xAC) straddling byte index 65,532 (65530..65532)
        $oversizedSql = str_repeat('A', 65530).'€'.str_repeat('Z', 100);
        $oversizedKey = str_repeat('k', 510).'£extra';

        $span = $this->buildSpan(
            attributes: [
                'db.statement' => $oversizedSql,
                $oversizedKey  => 'ok',
            ],
            resourceAttributes: [
                'gcp.project_id' => 'a1comms-frontend-development',
                'service.name'   => 'default',
            ],
        );

        $normalizer = new SpanNormalizer('a1comms-frontend-development');
        $normalized = $normalizer->normalize($span);
        $attrs      = $normalized->getAttributes()->toArray();

        $truncatedSql = $attrs['db.statement'];
        self::assertIsString($truncatedSql);
        self::assertLessThanOrEqual(65532, \strlen($truncatedSql));
        self::assertSame(1, preg_match('//u', $truncatedSql), 'Truncated UTF-8 string must remain valid UTF-8 for Protobuf.');
        self::assertSame(65530, \strlen($truncatedSql), '3-byte € straddling 65,532 must be cleanly omitted rather than split.');

        $keys = array_keys($attrs);
        foreach ($keys as $key) {
            self::assertLessThanOrEqual(512, \strlen((string) $key));
            self::assertSame(1, preg_match('//u', (string) $key));
        }
    }

    public function testNormalizerReturnsSameSpanInstanceWhenNoChangesNeeded(): void
    {
        $span = $this->buildSpan(
            attributes: ['db.statement' => 'SELECT 1'],
            resourceAttributes: [
                'gcp.project_id' => 'a1comms-frontend-development',
                'service.name'   => 'default',
            ],
        );

        $normalizer = new SpanNormalizer('a1comms-frontend-development');
        self::assertSame($span, $normalizer->normalize($span));
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $resourceAttributes
     */
    private function buildSpan(array $attributes, array $resourceAttributes): SpanDataInterface
    {
        $span = $this->createMock(SpanDataInterface::class);
        $ctx  = SpanContext::create('0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331');

        $span->method('getName')->willReturn('GuzzleHttp/request');
        $span->method('getKind')->willReturn(SpanKind::KIND_CLIENT);
        $span->method('getContext')->willReturn($ctx);
        $span->method('getParentContext')->willReturn(SpanContext::getInvalid());
        $span->method('getParentSpanId')->willReturn('');
        $span->method('getSpanId')->willReturn('b7ad6b7169203331');
        $span->method('getTraceId')->willReturn('0af7651916cd43dd8448eb211c80319c');
        $span->method('hasEnded')->willReturn(true);
        $span->method('getStartEpochNanos')->willReturn(1793190422005432005);
        $span->method('getEndEpochNanos')->willReturn(1793190422105432005);
        $span->method('getInstrumentationScope')->willReturn(new InstrumentationScope('test', '1.0.0', null, Attributes::create([])));
        $span->method('getResource')->willReturn(ResourceInfo::create(Attributes::create($resourceAttributes)));
        $span->method('getAttributes')->willReturn(Attributes::create($attributes));
        $span->method('getLinks')->willReturn([]);
        $span->method('getEvents')->willReturn([]);
        $span->method('getStatus')->willReturn(StatusData::unset());
        $span->method('getTotalDroppedEvents')->willReturn(0);
        $span->method('getTotalDroppedLinks')->willReturn(0);

        return $span;
    }
}
