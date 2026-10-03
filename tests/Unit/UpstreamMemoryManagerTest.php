<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Memory\AggregateMemoryException;
use Strands\Memory\MemoryAddOptions;
use Strands\Memory\MemoryManager;
use Strands\Memory\MemorySearchOptions;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\MemoryToolConfig;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tests\Fixtures\UpstreamInjectionRecordingModel;
use Strands\Tests\Fixtures\UpstreamMemoryStore;

final class UpstreamMemoryManagerTest extends TestCase
{
    public function testSearchIsolatesStoreFailuresAndAttributesResults(): void
    {
        $good = new UpstreamMemoryStore(new MemoryStoreConfig('good', maxSearchResults: 7));
        $bad = new UpstreamMemoryStore(new MemoryStoreConfig('bad'), fail: true);
        $manager = new MemoryManager([$good, $bad]);

        $results = $manager->search('preferences');

        self::assertCount(1, $results);
        self::assertSame('good', $results[0]->storeName);
        self::assertSame(7, $good->lastOptions?->maxSearchResults);
        self::assertSame([], $manager->search('preferences', new MemorySearchOptions(stores: [])));
    }

    public function testWritesAttemptEveryStoreAndAggregateFailures(): void
    {
        $good = new UpstreamMemoryStore(new MemoryStoreConfig('good', writable: true));
        $bad = new UpstreamMemoryStore(new MemoryStoreConfig('bad', writable: true), fail: true);
        $manager = new MemoryManager([$bad, $good]);
        try {
            $manager->add('remember this');
            self::fail('Expected aggregate failure.');
        } catch (AggregateMemoryException $error) {
            self::assertCount(1, $error->errors);
            self::assertSame('write failure', $error->errors[0]->getMessage());
        }
        self::assertSame(['remember this'], $good->writes);
    }

    public function testUnknownWriteTargetsAreRejectedBeforeAnyStoreIsCalled(): void
    {
        $store = new UpstreamMemoryStore(new MemoryStoreConfig('good', writable: true));
        $manager = new MemoryManager([$store]);
        try {
            $manager->add('remember this', new MemoryAddOptions(stores: ['good', 'missing']));
            self::fail('Expected unknown store failure.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $store->writes);
        }
    }

    public function testMemoryInjectionEscapesXmlAndLeavesHistoryUntouched(): void
    {
        $model = new UpstreamInjectionRecordingModel(false);
        $store = new UpstreamMemoryStore(new MemoryStoreConfig('facts'));
        $agent = new Agent(new AgentConfig($model, plugins: [new MemoryManager([$store])]));

        $agent->invoke('preferences');

        self::assertStringContainsString('<memory>', $model->inputs[0][0]->text());
        self::assertStringContainsString('&lt;tag&gt; &amp; preferences', $model->inputs[0][0]->text());
        self::assertSame('preferences', $agent->messages()[0]->text());
        self::assertNotNull($agent->toolRegistry()->get('search_memory'));
        self::assertNull($agent->toolRegistry()->get('add_memory'));
    }

    public function testToolsValidateInputsAndRespectWriteScope(): void
    {
        $first = new UpstreamMemoryStore(new MemoryStoreConfig('first', writable: true));
        $second = new UpstreamMemoryStore(new MemoryStoreConfig('second', writable: true));
        $manager = new MemoryManager([$first, $second], addTool: new MemoryToolConfig(stores: ['first']), injection: false);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), plugins: [$manager]));

        self::assertSame('error', $agent->callToolResult('add_memory', ['entries' => [12]])->status);
        self::assertSame('error', $agent->callToolResult('add_memory', ['entries' => ['fact'], 'stores' => ['second']])->status);
        self::assertSame([], $first->writes);
        self::assertSame([], $second->writes);
        self::assertSame('success', $agent->callToolResult('add_memory', ['entries' => ['fact'], 'stores' => []])->status);
        self::assertSame(['fact'], $first->writes);
        self::assertSame([], $second->writes);
    }

    public function testFlushAttemptsEveryCapableStoreAndAggregatesFailures(): void
    {
        $first = new UpstreamMemoryStore(new MemoryStoreConfig('first'), fail: true);
        $second = new UpstreamMemoryStore(new MemoryStoreConfig('second'));
        $manager = new MemoryManager([$first, $second]);
        try {
            $manager->flush();
            self::fail('Expected flush failure.');
        } catch (AggregateMemoryException $error) {
            self::assertSame('flush failure', $error->errors[0]->getMessage());
        }
        self::assertSame(1, $first->flushes);
        self::assertSame(1, $second->flushes);
    }

    public function testDuplicateNamesAreRejected(): void
    {
        $store = new UpstreamMemoryStore(new MemoryStoreConfig('same'));

        $this->expectException(\InvalidArgumentException::class);
        new MemoryManager([$store, $store]);
    }
}
