<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Support\Json;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\ExportingTracer;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\OtlpHttpTelemetryExporter;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryContext;

final class CurrentOtlpSpanContextTest extends TestCase
{
    public function testExporterAndRecorderPreserveParentIdsAndTimestampedSpanEvents(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200), new Response(200)]));
        $stack->push(Middleware::history($history));
        $config = new TelemetryConfig();
        $time = 1_800_000_000_000_000_000;
        $clock = static function () use (&$time): int {
            return $time += 1_000;
        };
        $recorder = new InMemoryTracer($clock);
        $telemetry = Telemetry::create($config, new ExportingTracer(
            $recorder,
            new OtlpHttpTelemetryExporter(new Client(['handler' => $stack]), endpoint: 'http://collector.example'),
            $config->resource(),
            $clock,
        ));
        $upstream = TelemetryContext::create(traceId: str_repeat('a', 32), spanId: str_repeat('b', 16), traceFlags: '00');
        $session = CurrentContext::run($upstream, static fn () => $telemetry->startSpan('session'));
        $response = CurrentContext::run($session->context, static fn () => $telemetry->startSpan('response'));
        $response->addEvent('first_audio', ['chunk' => 1]);
        $response->end();
        $session->end();

        self::assertIsArray($history);
        self::assertCount(2, $history);
        $payloads = array_map(static function (array $exchange): array {
            $body = Json::decodeObject((string) $exchange['request']->getBody());
            $span = $body['resourceSpans'][0]['scopeSpans'][0]['spans'][0];
            self::assertIsArray($span);
            return $span;
        }, $history);
        [$first, $second] = $payloads;
        self::assertSame($upstream->traceId, $first['traceId']);
        self::assertSame($upstream->traceId, $second['traceId']);
        self::assertSame($response->context->spanId, $first['spanId']);
        self::assertSame($session->context->spanId, $first['parentSpanId']);
        self::assertSame($first['parentSpanId'], $second['spanId']);
        self::assertSame($upstream->spanId, $second['parentSpanId']);
        self::assertSame(0, $second['flags']);
        self::assertSame('first_audio', $first['events'][0]['name']);
        self::assertSame([['key' => 'chunk', 'value' => ['intValue' => '1']]], $first['events'][0]['attributes']);
        self::assertGreaterThan((int) $first['startTimeUnixNano'], (int) $first['events'][0]['timeUnixNano']);
        self::assertLessThan((int) $first['endTimeUnixNano'], (int) $first['events'][0]['timeUnixNano']);

        [$recorded] = $recorder->spans();
        self::assertSame($response->context, $recorded->context);
        self::assertSame('first_audio', $recorded->events[0]->name);
        self::assertSame($first['parentSpanId'], $recorded->toArray()['parentSpanId']);
    }

    public function testDirectTracerCallsAllocateIndependentRootSpans(): void
    {
        $tracer = new InMemoryTracer();
        $tracer->startSpan('one')->end();
        $tracer->startSpan('two')->end();
        [$one, $two] = $tracer->spans();

        self::assertInstanceOf(TelemetryContext::class, $one->context);
        self::assertInstanceOf(TelemetryContext::class, $two->context);
        self::assertNull($one->context->parentSpanId);
        self::assertNotSame($one->context->traceId, $two->context->traceId);
        self::assertGreaterThanOrEqual(1_700_000_000_000_000_000, $one->startedAt);
    }

    public function testTraceEndpointAndHeadersHonorSignalAndConstructorPrecedence(): void
    {
        $environment = [
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://base.example/otlp',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'https://signal.example/custom/path',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'X-Source=general,x-shared=shared',
            'OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 'x-source=traces,x-trace=trace%20value',
        ];
        $previous = [];
        foreach ($environment as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        try {
            $history = [];
            $stack = HandlerStack::create(new MockHandler([new Response(), new Response()]));
            $stack->push(Middleware::history($history));
            $client = new Client(['handler' => $stack]);
            $config = new TelemetryConfig();
            foreach ([null, 'https://explicit.example'] as $endpoint) {
                $telemetry = Telemetry::create($config, new ExportingTracer(null, new OtlpHttpTelemetryExporter(
                    $client,
                    $endpoint,
                    ['X-Source' => 'explicit'],
                ), $config->resource()));
                $telemetry->startSpan('probe')->end();
            }

            self::assertSame('https://signal.example/custom/path', (string) $history[0]['request']->getUri());
            self::assertSame('https://explicit.example/v1/traces', (string) $history[1]['request']->getUri());
            self::assertSame('explicit', $history[0]['request']->getHeaderLine('X-Source'));
            self::assertSame('shared', $history[0]['request']->getHeaderLine('X-Shared'));
            self::assertSame('trace value', $history[0]['request']->getHeaderLine('X-Trace'));
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }
}
