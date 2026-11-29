<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceRequest;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Support\Json;
use Strands\Telemetry\ExceptionEvent;
use Strands\Telemetry\MetricKind;
use Strands\Telemetry\MetricRecord;
use Strands\Telemetry\OtlpHttpTelemetryExporter;
use Strands\Telemetry\SpanEvent;
use Strands\Telemetry\SpanRecord;
use Strands\Telemetry\StrandsTelemetry;
use Strands\Telemetry\TelemetryContext;
use Strands\Telemetry\TelemetryResource;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CurrentOtlpProtocolTest extends TestCase
{
    public function testSignalOverridesEncodeBinaryTracesWithGzipAndKeepJsonMetrics(): void
    {
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT=http://collector:4318/base');
        putenv('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=http://collector:4318/custom-traces');
        putenv('OTEL_EXPORTER_OTLP_METRICS_ENDPOINT');
        putenv('OTEL_EXPORTER_OTLP_HEADERS=x-common=shared');
        putenv('OTEL_EXPORTER_OTLP_TRACES_HEADERS=x-test=trace%20value');
        putenv('OTEL_EXPORTER_OTLP_METRICS_HEADERS');
        putenv('OTEL_EXPORTER_OTLP_PROTOCOL=http/json');
        putenv('OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=http/protobuf');
        putenv('OTEL_EXPORTER_OTLP_METRICS_PROTOCOL');
        putenv('OTEL_EXPORTER_OTLP_COMPRESSION=gzip');
        putenv('OTEL_EXPORTER_OTLP_TRACES_COMPRESSION');
        putenv('OTEL_EXPORTER_OTLP_METRICS_COMPRESSION=none');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200), new Response(200)]));
        $stack->push(Middleware::history($history));
        $exporter = new OtlpHttpTelemetryExporter(client: new Client(['handler' => $stack]), throwOnFailure: true);
        $context = new TelemetryContext(str_repeat('ab', 16), str_repeat('cd', 8), '01', parentSpanId: str_repeat('e0', 8));
        $resource = new TelemetryResource('unit-service');
        $exporter->exportSpan(new SpanRecord(
            'stream',
            1771000000000000000,
            1771000000000000100,
            ['streaming' => true, 'signed' => -123],
            [new ExceptionEvent('TestException', 'failure', 7)],
            $context,
            [new SpanEvent('first_chunk', 1771000000000000050)],
        ), $resource);
        $exporter->exportMetric(new MetricRecord(MetricKind::Counter, 'requests', 2), $resource);

        $trace = $history[0]['request'];
        $metric = $history[1]['request'];
        self::assertInstanceOf(RequestInterface::class, $trace);
        self::assertSame('/custom-traces', $trace->getUri()->getPath());
        self::assertSame('application/x-protobuf', $trace->getHeaderLine('content-type'));
        self::assertSame('gzip', $trace->getHeaderLine('content-encoding'));
        self::assertSame('shared', $trace->getHeaderLine('x-common'));
        self::assertSame('trace value', $trace->getHeaderLine('x-test'));

        $body = gzdecode((string) $trace->getBody());
        self::assertIsString($body);
        $traceData = new ExportTraceServiceRequest();
        $traceData->mergeFromString($body);
        $traceResource = $traceData->getResourceSpans()[0];
        self::assertSame('unit-service', $traceResource->getResource()?->getAttributes()[0]->getValue()?->getStringValue());
        $span = $traceResource->getScopeSpans()[0]->getSpans()[0];
        self::assertSame($context->traceId, bin2hex($span->getTraceId()));
        self::assertSame($context->spanId, bin2hex($span->getSpanId()));
        self::assertSame($context->parentSpanId, bin2hex($span->getParentSpanId()));
        self::assertSame(1, $span->getFlags());
        self::assertSame('1771000000000000100', (string) $span->getEndTimeUnixNano());
        self::assertTrue($span->getAttributes()[0]->getValue()?->getBoolValue());
        self::assertSame('-123', (string) $span->getAttributes()[1]->getValue()?->getIntValue());
        self::assertSame('first_chunk', $span->getEvents()[0]->getName());
        self::assertSame('exception', $span->getEvents()[1]->getName());

        self::assertInstanceOf(RequestInterface::class, $metric);
        self::assertSame('/base/v1/metrics', $metric->getUri()->getPath());
        self::assertSame('application/json', $metric->getHeaderLine('content-type'));
        self::assertFalse($metric->hasHeader('content-encoding'));
        self::assertArrayHasKey('resourceMetrics', Json::decodeObject((string) $metric->getBody()));
    }

    public function testExplicitExporterProtocolEncodesMetricsWithUnixTimestamps(): void
    {
        putenv('OTEL_EXPORTER_OTLP_METRICS_PROTOCOL=http/json');
        putenv('OTEL_EXPORTER_OTLP_METRICS_COMPRESSION=none');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200)]));
        $stack->push(Middleware::history($history));
        $facade = (new StrandsTelemetry())->setupMeter(
            enableOtlpExporter: true,
            client: new Client(['handler' => $stack]),
            endpoint: 'http://collector:4318',
            protocol: 'http/protobuf',
            throwOnFailure: true,
        );
        self::assertCount(1, $facade->exporters());
        $start = (int) (microtime(true) * 1e9);
        StrandsTelemetry::getMeter()->increment('requests', 3);
        $request = $history[0]['request'];
        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertSame('application/x-protobuf', $request->getHeaderLine('content-type'));

        $metricData = new ExportMetricsServiceRequest();
        $metricData->mergeFromString((string) $request->getBody());
        $metric = $metricData->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics()[0];
        $sum = $metric->getSum();
        self::assertNotNull($sum);
        $point = $sum->getDataPoints()[0];
        self::assertSame('requests', $metric->getName());
        self::assertSame(3.0, $point->getAsDouble());
        self::assertGreaterThanOrEqual($start, (int) $point->getTimeUnixNano());
        self::assertLessThanOrEqual((int) (microtime(true) * 1e9), (int) $point->getTimeUnixNano());
    }
}
