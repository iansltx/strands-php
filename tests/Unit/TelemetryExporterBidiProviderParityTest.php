<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Experimental\Bidi\Models\FakeBidiTransport;
use Strands\Experimental\Bidi\Models\GeminiLiveBidiModel;
use Strands\Experimental\Bidi\Models\NovaSonicBidiModel;
use Strands\Experimental\Bidi\Models\OpenAIRealtimeBidiModel;
use Strands\Experimental\Bidi\Types\BidiAudioInputEvent;
use Strands\Experimental\Bidi\Types\BidiAudioStreamEvent;
use Strands\Experimental\Bidi\Types\BidiConnectionStartEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiTextInputEvent;
use Strands\Experimental\Bidi\Types\BidiTranscriptStreamEvent;
use Strands\Messages\Message;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\MetricKind;
use Strands\Telemetry\MetricRecord;
use Strands\Telemetry\OtlpHttpTelemetryExporter;
use Strands\Telemetry\SpanRecord;
use Strands\Telemetry\StrandsTelemetry;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryContext;
use Strands\Telemetry\TelemetryResource;

final class TelemetryExporterBidiProviderParityTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConsoleExporterResourceAndPropagatorArePractical(): void
    {
        $lines = [];
        $facade = new StrandsTelemetry(
            new Telemetry(
                new TelemetryConfig(serviceName: "base-service"),
                new InMemoryTracer(),
                new InMemoryMeter(),
            ),
        );
        $facade
            ->setupResource("console-service", ["deployment" => "unit"])
            ->setupConsoleExporter(static function (string $line) use (
                &$lines,
            ): void {
                $lines[] = $line;
            });

        $span = StrandsTelemetry::getTracer()->startSpan("bidi.invoke", [
            "provider" => "fake",
        ]);
        $span->setAttribute("streaming", true);
        $span->end();
        StrandsTelemetry::getMeter()->increment("bidi.events", 2, [
            "modality" => "audio",
        ]);

        self::assertCount(2, $lines);
        $spanPayload = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $metricPayload = json_decode(
            $lines[1],
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertSame("span", $spanPayload["kind"]);
        self::assertSame(
            "console-service",
            $spanPayload["resource"]["service_name"],
        );
        self::assertSame("bidi.invoke", $spanPayload["span"]["name"]);
        self::assertTrue($spanPayload["span"]["attributes"]["streaming"]);
        self::assertSame("metric", $metricPayload["kind"]);
        self::assertSame("bidi.events", $metricPayload["metric"]["name"]);
        self::assertSame(2, $metricPayload["metric"]["value"]);

        $context = new TelemetryContext(
            traceId: str_repeat("a", 32),
            spanId: str_repeat("b", 16),
            baggage: ["tenant" => "acme"],
        );
        $carrier = $facade->injectTraceContext($context, ["x-test" => "1"]);
        self::assertSame(
            "00-" . str_repeat("a", 32) . "-" . str_repeat("b", 16) . "-01",
            $carrier["traceparent"],
        );
        self::assertSame("tenant=acme", $carrier["baggage"]);
        self::assertSame(
            $context->toArray(),
            $facade->extractTraceContext($carrier)?->toArray(),
        );
    }

    public function testOtlpHttpExporterSendsTraceAndMetricRequests(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(200), new Response(200)]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(["handler" => $stack]);
        $exporter = new OtlpHttpTelemetryExporter(
            client: $client,
            endpoint: "http://collector:4318",
            headers: ["x-otel-test" => "yes"],
        );
        $resource = new TelemetryResource("otlp-service", [
            "deployment.environment" => "test",
        ]);

        $exporter->exportSpan(
            new SpanRecord("span-a", 10, 20, ["phase" => "unit"]),
            $resource,
        );
        $exporter->exportMetric(
            new MetricRecord(MetricKind::Counter, "metric-a", 3, [
                "source" => "unit",
            ]),
            $resource,
        );

        self::assertCount(2, $history);
        $traceRequest = $history[0]["request"];
        $metricRequest = $history[1]["request"];
        self::assertInstanceOf(RequestInterface::class, $traceRequest);
        self::assertInstanceOf(RequestInterface::class, $metricRequest);
        self::assertSame("/v1/traces", $traceRequest->getUri()->getPath());
        self::assertSame("/v1/metrics", $metricRequest->getUri()->getPath());
        self::assertSame("yes", $traceRequest->getHeaderLine("x-otel-test"));

        $traceBody = json_decode(
            (string) $traceRequest->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $metricBody = json_decode(
            (string) $metricRequest->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertSame(
            "span-a",
            $traceBody["resourceSpans"][0]["scopeSpans"][0]["spans"][0]["name"],
        );
        self::assertSame(
            "metric-a",
            $metricBody["resourceMetrics"][0]["scopeMetrics"][0]["metrics"][0][
                "name"
            ],
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(true)]
    public function testBidiProvidersUseFakeTransportsForTextAndAudioStreams(): void
    {
        $openAiTransport = new FakeBidiTransport(
            [
                ["type" => "response.output_text.delta", "delta" => "open"],
                [
                    "type" => "response.output_audio.delta",
                    "delta" => base64_encode("oa"),
                ],
            ],
            "openai-connection",
        );
        $geminiTransport = new FakeBidiTransport(
            [
                ["text" => "gemini", "is_final" => true],
                ["audio" => base64_encode("gl")],
            ],
            "gemini-connection",
        );
        $novaTransport = new FakeBidiTransport(
            [
                ["textOutput" => ["content" => "nova", "role" => "ASSISTANT"]],
                ["audioOutput" => ["content" => base64_encode("ns")]],
            ],
            "nova-connection",
        );

        $cases = [
            [
                new OpenAIRealtimeBidiModel(
                    clientConfig: ["api_key" => "test-key"],
                    transport: $openAiTransport,
                ),
                $openAiTransport,
                "openai_realtime",
            ],
            [
                new GeminiLiveBidiModel(
                    clientConfig: ["api_key" => "test-key"],
                    transport: $geminiTransport,
                ),
                $geminiTransport,
                "gemini_live",
            ],
            [
                new NovaSonicBidiModel(transport: $novaTransport),
                $novaTransport,
                "nova_sonic",
            ],
        ];

        foreach ($cases as [$model, $transport, $provider]) {
            $model->start(
                systemPrompt: "stream deterministically",
                messages: [Message::user("hello")],
            );
            $model->send(new BidiTextInputEvent("hello"));
            $model->send(
                new BidiAudioInputEvent(
                    audio: base64_encode("audio"),
                    format: "pcm",
                    sampleRate: 16000,
                    channels: 1,
                ),
            );

            $events = iterator_to_array($model->receive(), false);
            $model->stop();

            self::assertSame($provider, $transport->connections[0]["provider"]);
            self::assertSame("text", $transport->sent[0]["type"]);
            self::assertSame("audio", $transport->sent[1]["type"]);
            self::assertInstanceOf(BidiConnectionStartEvent::class, $events[0]);
            self::assertContainsOnlyInstancesOf(
                BidiOutputEvent::class,
                $events,
            );
            self::assertNotEmpty(
                $this->eventsOfType($events, BidiTranscriptStreamEvent::class),
            );
            self::assertNotEmpty(
                $this->eventsOfType($events, BidiAudioStreamEvent::class),
            );
        }
    }

    public function testNovaSonicTurnDetectionIsV2Only(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("turn_detection is only supported");

        new NovaSonicBidiModel(
            modelId: NovaSonicBidiModel::NOVA_SONIC_V1_MODEL_ID,
            providerConfig: [
                "turn_detection" => ["endpointingSensitivity" => "HIGH"],
            ],
        );
    }

    /**
     * @template T of BidiOutputEvent
     * @param list<BidiOutputEvent> $events
     * @param class-string<T> $class
     * @return list<T>
     */
    private function eventsOfType(array $events, string $class): array
    {
        return array_values(
            array_filter(
                $events,
                static fn(BidiOutputEvent $event): bool => $event instanceof
                    $class,
            ),
        );
    }
}
