<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Messages\Message;
use Strands\Models\Metrics;
use Strands\Models\Usage;
use Strands\Telemetry\EventLoopMetrics;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\MetricsClient;
use Strands\Telemetry\StrandsTelemetry;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\Trace;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class TelemetryResultParityTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStrandsTelemetryFacadeDefersToConfiguredTelemetry(): void
    {
        $clockValues = [100, 125];
        $clock = static function () use (&$clockValues): int {
            return array_shift($clockValues) ?? 125;
        };
        $tracer = new InMemoryTracer($clock);
        $meter = new InMemoryMeter();
        $telemetry = new Telemetry(
            new TelemetryConfig(serviceName: "parity-service"),
            $tracer,
            $meter,
        );

        $facade = new StrandsTelemetry($telemetry);

        self::assertSame($telemetry, $facade->configuredTelemetry());
        self::assertSame($telemetry, StrandsTelemetry::telemetry());
        self::assertSame($tracer, StrandsTelemetry::getTracer());
        self::assertSame(
            $tracer,
            StrandsTelemetry::__callStatic("get_tracer", []),
        );
        self::assertSame($meter, StrandsTelemetry::getMeter());
        self::assertSame(
            StrandsTelemetry::metricsClient(),
            StrandsTelemetry::metricsClient(),
        );
        $console = [];
        $otlp = new Client(['handler' => HandlerStack::create(new MockHandler([new Response()]))]);
        self::assertSame($facade, $facade->setupConsoleExporter(writer: static function (string $entry) use (&$console): void {
            $console[] = $entry;
        })->setupOtlpExporter(client: $otlp)->setupMeter());

        StrandsTelemetry::metricsClient()->eventLoopCycleCount->add(1, [
            "case" => "facade",
        ]);

        $measurements = $meter->measurements();
        self::assertCount(1, $measurements);
        self::assertCount(1, $console);
        self::assertSame(
            MetricsClient::STRANDS_EVENT_LOOP_CYCLE_COUNT,
            $measurements[0]->name,
        );
        self::assertSame("facade", $measurements[0]->attributes["case"]);
    }

    public function testTraceSerializesDeterministically(): void
    {
        $trace = new Trace(
            name: "root",
            startTime: 10.0,
            metadata: ["phase" => "unit"],
            message: Message::assistant("done"),
            id: "trace-root",
        );
        $child = new Trace(
            name: "child",
            parentId: "trace-root",
            startTime: 10.125,
            rawName: "raw-child",
            id: "trace-child",
        );

        $trace->addChild($child);
        $child->end(10.25);
        $trace->end(10.5);

        self::assertSame(
            [
                "id" => "trace-root",
                "name" => "root",
                "raw_name" => null,
                "parent_id" => null,
                "start_time" => 10.0,
                "end_time" => 10.5,
                "duration" => 0.5,
                "children" => [
                    [
                        "id" => "trace-child",
                        "name" => "child",
                        "raw_name" => "raw-child",
                        "parent_id" => "trace-root",
                        "start_time" => 10.125,
                        "end_time" => 10.25,
                        "duration" => 0.125,
                        "children" => [],
                        "metadata" => [],
                        "message" => null,
                    ],
                ],
                "metadata" => ["phase" => "unit"],
                "message" => Message::assistant("done")->toArray(),
            ],
            $trace->toArray(),
        );
    }

    public function testEventLoopMetricsTracksUsageProjectionAndSummary(): void
    {
        $meter = new InMemoryMeter();
        $clockValues = [10.0, 10.25];
        $clock = static function () use (&$clockValues): float {
            return array_shift($clockValues) ?? 10.25;
        };
        $metrics = new EventLoopMetrics(new MetricsClient($meter), $clock);
        $metrics->resetUsageMetrics();

        [$startedAt, $trace] = $metrics->startCycle([
            "event_loop_cycle_id" => "cycle-a",
        ]);
        $metrics->updateUsage(new Usage(7, 5, 1, 2));
        $metrics->updateMetrics(new Metrics(33.0));
        $metrics->endCycle($startedAt, $trace, [
            "event_loop_cycle_id" => "cycle-a",
        ]);

        self::assertSame(7, $metrics->latestContextSize());
        self::assertSame(12, $metrics->projectedContextSize());
        self::assertSame(1, $metrics->cycleCount);
        self::assertSame(0.25, $metrics->cycleDurations[0]);

        $summary = $metrics->getSummary();
        self::assertSame(1, $summary["total_cycles"]);
        self::assertSame(0.25, $summary["total_duration"]);
        self::assertSame(0.25, $summary["average_cycle_time"]);
        self::assertSame(
            [
                "inputTokens" => 7,
                "outputTokens" => 5,
                "totalTokens" => 12,
                "cacheReadInputTokens" => 1,
                "cacheWriteInputTokens" => 2,
            ],
            $summary["accumulated_usage"],
        );
        self::assertSame(
            ["latencyMs" => 33.0],
            $summary["accumulated_metrics"],
        );
        self::assertSame(
            "cycle-a",
            $summary["agent_invocations"][0]["cycles"][0][
                "event_loop_cycle_id"
            ],
        );
        self::assertSame("cycle-a", $summary["traces"][0]["id"]);

        $names = array_map(
            static fn($measurement): string => $measurement->name,
            $meter->measurements(),
        );
        self::assertContains(
            MetricsClient::STRANDS_EVENT_LOOP_INPUT_TOKENS,
            $names,
        );
        self::assertContains(
            MetricsClient::STRANDS_EVENT_LOOP_CYCLE_DURATION,
            $names,
        );
    }

    public function testEventLoopMetricsCapsAgentInvocationHistory(): void
    {
        $metrics = new EventLoopMetrics(new MetricsClient(new InMemoryMeter()));

        for ($index = 1; $index <= 55; $index++) {
            $metrics->resetUsageMetrics();
            $metrics->updateUsage(new Usage($index, 0));
        }

        self::assertCount(50, $metrics->agentInvocations);
        self::assertSame(6, $metrics->agentInvocations[0]->usage->inputTokens);
        self::assertSame(
            55,
            $metrics->latestAgentInvocation()?->usage->inputTokens,
        );
        self::assertCount(50, $metrics->getSummary()["agent_invocations"]);
    }

    public function testAgentResultExposesMetricsStateAndContextProjection(): void
    {
        $agent = new Agent(
            new AgentConfig(new ScriptedModel([Events::text("hello")])),
        );

        $result = $agent->invoke(
            "hi",
            new InvokeOptions(invocationState: ["trace" => "seed"]),
        );

        self::assertSame("hello", $result->text());
        self::assertSame($result->lastMessage, $result->message);
        self::assertSame($result->lastMessage, $result->message());
        self::assertSame(["trace" => "seed"], $result->invocationState);
        self::assertSame(["trace" => "seed"], $result->state);
        self::assertSame(["trace" => "seed"], $result->state());
        self::assertSame(2, $result->contextSize);
        self::assertSame(2, $result->contextSize());
        self::assertSame(5, $result->projectedContextSize);
        self::assertSame(5, $result->projectedContextSize());
        self::assertSame(1, $result->metrics->cycleCount);
        self::assertSame($result->metrics, $result->metrics());

        $summary = $result->metrics->getSummary();
        self::assertSame(
            [
                "inputTokens" => 2,
                "outputTokens" => 3,
                "totalTokens" => 5,
            ],
            $summary["accumulated_usage"],
        );
        self::assertSame(
            ["latencyMs" => 12.5],
            $summary["accumulated_metrics"],
        );
        self::assertSame(
            2,
            $summary["agent_invocations"][0]["cycles"][0]["usage"][
                "inputTokens"
            ],
        );
    }
}
