<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Memory\AggregateMemoryException;
use Strands\Memory\MemoryInjectionConfig;
use Strands\Memory\MemoryManager;
use Strands\Memory\MemorySearchOptions;
use Strands\Memory\MemoryStoreConfig;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Tests\Fixtures\UpstreamInjectionRecordingModel;
use Strands\Tests\Fixtures\UpstreamMemoryStore;

final class CurrentMemorySpanIntegrationTest extends TestCase
{
    public function testSearchUsesHelperAttributesAndPreservesPartialFailureBehavior(): void
    {
        $tracer = new InMemoryTracer();
        $good = new UpstreamMemoryStore(new MemoryStoreConfig('good', maxSearchResults: 7));
        $manager = new MemoryManager([
            $good, new UpstreamMemoryStore(new MemoryStoreConfig('bad'), fail: true),
        ], telemetry: Telemetry::create(tracer: $tracer));
        $entries = $manager->search('query', new MemorySearchOptions(5));
        self::assertCount(1, $entries);
        self::assertSame(5, $good->lastOptions?->maxSearchResults);
        $record = $tracer->spans()[0];
        self::assertSame('memory.search', $record->attributes['gen_ai.operation.name']);
        self::assertSame('["good","bad"]', $record->attributes['memory.store.names']);
        self::assertSame(2, $record->attributes['memory.store.count']);
        self::assertSame(5, $record->attributes['memory.max_search_results']);
        self::assertSame(1, $record->attributes['memory.result.count']);
        self::assertSame(1, $record->attributes['memory.store.failure_count']);
        self::assertSame('good', json_decode((string) $record->attributes['content'], true, flags: JSON_THROW_ON_ERROR)[0]['store_name']);
        self::assertSame([], $record->exceptions);
        self::assertNotNull($record->endedAt);
        self::assertArrayNotHasKey('memory.results.count', $record->attributes);
    }

    public function testAddAttemptsAllStoresAndEndsWithOneAggregateException(): void
    {
        $tracer = new InMemoryTracer();
        $good = new UpstreamMemoryStore(new MemoryStoreConfig('good', writable: true));
        $manager = new MemoryManager([
            new UpstreamMemoryStore(new MemoryStoreConfig('bad', writable: true), fail: true), $good,
        ], telemetry: Telemetry::create(tracer: $tracer));
        try {
            $manager->add('private fact');
            self::fail('Expected aggregate failure.');
        } catch (AggregateMemoryException $error) {
            self::assertCount(1, $error->errors);
        }
        self::assertSame(['private fact'], $good->writes);
        $record = $tracer->spans()[0];
        self::assertSame('memory.add', $record->attributes['gen_ai.operation.name']);
        self::assertSame(1, $record->attributes['memory.store.failure_count']);
        self::assertSame('private fact', $record->attributes['content']);
        self::assertCount(1, $record->exceptions);
        self::assertSame(AggregateMemoryException::class, $record->exceptions[0]->class);
        self::assertNotNull($record->endedAt);
    }

    public function testMemoryContentRemainsRedactedIncludingSearchResults(): void
    {
        $tracer = new InMemoryTracer();
        $manager = new MemoryManager([
            new UpstreamMemoryStore(new MemoryStoreConfig('facts', writable: true)),
        ], telemetry: Telemetry::create(new TelemetryConfig(unredactedAttributes: []), $tracer));
        $manager->add('secret');
        $manager->search('secret');
        self::assertSame('[REDACTED]', $tracer->spans()[0]->attributes['content']);
        self::assertSame('[REDACTED]', $tracer->spans()[1]->attributes['content']);
        self::assertStringNotContainsString('secret', json_encode($tracer->spans(), JSON_THROW_ON_ERROR));
    }

    public function testInjectionSpansCoverSuccessEmptyResultsAndFailOpenFormatting(): void
    {
        foreach (['success', 'empty', 'format_error', 'no_query'] as $scenario) {
            $tracer = new InMemoryTracer();
            $model = new UpstreamInjectionRecordingModel(false);
            $config = match ($scenario) {
                'format_error' => new MemoryInjectionConfig(format: static function (): never {
                    throw new \RuntimeException('formatter failed');
                }),
                'no_query' => new MemoryInjectionConfig(query: static fn(): null => null),
                default => true,
            };
            $manager = new MemoryManager([
                new UpstreamMemoryStore(new MemoryStoreConfig('facts'), fail: $scenario === 'empty'),
            ], injection: $config, telemetry: Telemetry::create(tracer: $tracer));
            $agent = new Agent(new AgentConfig($model, plugins: [$manager]));
            $agent->invoke('preferences');
            $records = $tracer->spans();
            self::assertNotEmpty($records);
            $record = array_pop($records) ?? throw new \LogicException('Expected an injection span.');
            self::assertSame('memory.inject', $record->name);
            self::assertSame($scenario === 'success', $record->attributes['memory.injected']);
            self::assertSame(in_array($scenario, ['success', 'format_error'], true) ? 1 : 0, $record->attributes['memory.entry.count']);
            self::assertSame([], $record->exceptions);
            self::assertNotNull($record->endedAt);
            if ($scenario === 'format_error') {
                self::assertTrue($record->attributes['memory.inject.format_error']);
            }
            if ($scenario === 'success') {
                self::assertStringContainsString('<memory>', $model->inputs[0][0]->text());
            } else {
                self::assertStringNotContainsString('<memory>', $model->inputs[0][0]->text());
            }
        }
    }
}
