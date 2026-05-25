<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Strands\Messages\Message;
use Strands\Plugins\PluginRegistry;
use Strands\Retry\ExponentialBackoffConfig;
use Strands\Retry\ModelRetryStrategy;
use Strands\Retry\RetryingModel;
use Strands\Retry\RetryPlugin;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryModel;
use Strands\Telemetry\TelemetryPlugin;
use Strands\Tests\Fixtures\FlakyStreamingModel;

final class PluginRetryTelemetryTest extends TestCase
{
    public function testRetryingModelRetriesStreamsWithExponentialBackoff(): void
    {
        $delays = [];
        $inner = new FlakyStreamingModel(failuresBeforeSuccess: 2);
        $strategy = new ModelRetryStrategy(
            new ExponentialBackoffConfig(
                maxAttempts: 3,
                initialDelayMs: 10,
                maxDelayMs: 25,
                multiplier: 2.0,
            ),
            static function (int $delayMs) use (&$delays): void {
                $delays[] = $delayMs;
            },
        );
        $model = new RetryingModel($inner, $strategy);

        $events = iterator_to_array(
            $model->stream([Message::user("hello")]),
            false,
        );

        self::assertCount(6, $events);
        self::assertSame(3, $inner->calls);
        self::assertSame([10, 20], $delays);
    }

    public function testRetryingModelStopsAtMaxAttempts(): void
    {
        $delays = [];
        $inner = new FlakyStreamingModel(failuresBeforeSuccess: 3);
        $strategy = new ModelRetryStrategy(
            new ExponentialBackoffConfig(
                maxAttempts: 2,
                initialDelayMs: 5,
                maxDelayMs: 50,
                multiplier: 3.0,
            ),
            static function (int $delayMs) use (&$delays): void {
                $delays[] = $delayMs;
            },
        );
        $model = new RetryingModel($inner, $strategy);

        try {
            iterator_to_array($model->stream([Message::user("hello")]), false);
            self::fail(
                "Expected retry exhaustion to rethrow the model exception.",
            );
        } catch (RuntimeException $exception) {
            self::assertSame("transient failure", $exception->getMessage());
        }

        self::assertSame(2, $inner->calls);
        self::assertSame([5], $delays);
    }

    public function testPluginRegistryComposesRetryAndTelemetryDecorators(): void
    {
        $clockValues = [100, 140];
        $clock = static function () use (&$clockValues): int {
            return array_shift($clockValues) ?? 140;
        };
        $tracer = new InMemoryTracer($clock);
        $meter = new InMemoryMeter();
        $telemetry = new Telemetry(
            new TelemetryConfig(
                serviceName: "unit-service",
                attributes: ["component" => "test"],
            ),
            $tracer,
            $meter,
        );
        $delays = [];
        $retryStrategy = new ModelRetryStrategy(
            new ExponentialBackoffConfig(
                maxAttempts: 2,
                initialDelayMs: 1,
                maxDelayMs: 10,
                multiplier: 2.0,
            ),
            static function (int $delayMs) use (&$delays): void {
                $delays[] = $delayMs;
            },
        );
        $registry = new PluginRegistry([
            new RetryPlugin($retryStrategy),
            new TelemetryPlugin($telemetry),
        ]);
        $inner = new FlakyStreamingModel(failuresBeforeSuccess: 1);

        $decorated = $registry->decorateModel($inner);

        self::assertInstanceOf(TelemetryModel::class, $decorated);
        self::assertInstanceOf(RetryingModel::class, $decorated->innerModel());
        iterator_to_array($decorated->stream([Message::user("hello")]), false);

        self::assertSame(2, $inner->calls);
        self::assertSame([1], $delays);
        self::assertTrue($registry->has("retry"));
        self::assertTrue($registry->has("telemetry"));

        $spans = $tracer->spans();
        self::assertCount(1, $spans);
        self::assertSame("model.stream", $spans[0]->name);
        self::assertSame(40, $spans[0]->duration());
        self::assertSame("unit-service", $spans[0]->attributes["service.name"]);
        self::assertSame("flaky", $spans[0]->attributes["model.id"]);
        self::assertSame(6, $spans[0]->attributes["stream.event_count"]);

        $measurements = $meter->measurements();
        self::assertCount(2, $measurements);
        self::assertSame("model.stream.calls", $measurements[0]->name);
        self::assertSame(1, $measurements[0]->value);
        self::assertSame("ok", $measurements[0]->attributes["status"]);
        self::assertSame("model.stream.events", $measurements[1]->name);
        self::assertSame(6, $measurements[1]->value);
    }

    public function testTelemetryConvenienceFactoriesComposePlugins(): void
    {
        $tracer = new InMemoryTracer();
        $meter = new InMemoryMeter();
        $telemetry = Telemetry::forService(
            "checkout",
            ["component" => "api"],
            $tracer,
            $meter,
        )
            ->withServiceName("checkout-worker")
            ->withAttributes(["component" => "worker"]);
        $plugin = $telemetry->plugin("otel");

        self::assertSame("otel", $plugin->name());
        self::assertSame(
            "checkout-worker",
            $plugin->telemetry()->config->serviceName,
        );
        self::assertSame(
            "worker",
            $plugin->telemetry()->config->attributes["component"],
        );

        $disabledPlugin = TelemetryPlugin::disabled(
            serviceName: "quiet-service",
            tracer: $tracer,
            meter: $meter,
        );
        $decorated = $disabledPlugin->decorateModel(
            new FlakyStreamingModel(failuresBeforeSuccess: 0),
        );
        iterator_to_array($decorated->stream([Message::user("hello")]), false);

        self::assertCount(0, $tracer->spans());
        self::assertCount(0, $meter->measurements());
    }

    public function testInMemoryTracerAndMeterAreDeterministic(): void
    {
        $clockValues = [1_000, 1_075];
        $clock = static function () use (&$clockValues): int {
            return array_shift($clockValues) ?? 1_075;
        };
        $tracer = new InMemoryTracer($clock);
        $span = $tracer->startSpan("operation", ["component" => "unit"]);
        $span->setAttribute("answer", 42);
        $span->recordException(new RuntimeException("boom", 7));
        $span->end();
        $span->end();

        $spans = $tracer->spans();
        self::assertCount(1, $spans);
        self::assertSame(75, $spans[0]->duration());
        self::assertSame(42, $spans[0]->attributes["answer"]);
        self::assertCount(1, $spans[0]->exceptions);
        self::assertSame(
            RuntimeException::class,
            $spans[0]->exceptions[0]->class,
        );
        self::assertSame("boom", $spans[0]->exceptions[0]->message);
        self::assertSame(7, $spans[0]->exceptions[0]->code);

        $meter = new InMemoryMeter();
        $meter->increment("requests", 2, ["status" => "ok"]);
        $meter->record("latency", 12.5, ["unit" => "ms"]);

        self::assertSame(2.0, $meter->sum("requests"));
        self::assertCount(2, $meter->measurements());

        $meter->reset();
        self::assertSame([], $meter->measurements());
    }
}
