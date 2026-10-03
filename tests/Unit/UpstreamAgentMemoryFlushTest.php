<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\ModelException;
use Strands\Memory\AggregateMemoryException;
use Strands\Memory\MemoryManager;
use Strands\Memory\MemoryStoreConfig;
use Strands\Models\Model;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tests\Fixtures\UpstreamMemoryStore;

final class UpstreamAgentMemoryFlushTest extends TestCase
{
    public function testSyncInvokeAndShutdownFlushWhileStreamingDoesNot(): void
    {
        $store = new UpstreamMemoryStore(new MemoryStoreConfig("facts"));
        $manager = new MemoryManager([$store]);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text("done"), Events::text("again")]),
            memoryManager: $manager,
        ));

        self::assertSame($manager, $agent->memoryManager());
        self::assertNotNull($agent->toolRegistry()->get("search_memory"));
        $stream = $agent->stream("work");
        iterator_to_array($stream, false);
        self::assertSame(0, $store->flushes);
        self::assertSame("again", $agent->invoke("next")->text());
        self::assertSame(1, $store->flushes);
        $agent->shutdown();
        $agent->shutdown();
        self::assertSame(3, $store->flushes);
    }

    public function testPluginOnlyMemoryManagerStaysOutOfTheSyncFlushPath(): void
    {
        $store = new UpstreamMemoryStore(new MemoryStoreConfig("facts"));
        $manager = new MemoryManager([$store]);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text("done")]),
            plugins: [$manager],
        ));

        self::assertNull($agent->memoryManager());
        self::assertSame("done", $agent->invoke("work")->text());
        self::assertSame(0, $store->flushes);
        $agent->shutdown();
        self::assertSame(0, $store->flushes);
    }

    public function testMemoryManagerCannotBeRegisteredTwice(): void
    {
        $manager = new MemoryManager([
            new UpstreamMemoryStore(new MemoryStoreConfig("facts")),
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("memoryManager parameter");
        new Agent(new AgentConfig(
            new ScriptedModel([Events::text("done")]),
            plugins: [$manager],
            memoryManager: $manager,
        ));
    }

    public function testInvocationFailureStillFlushesAndKeepsTheOriginalError(): void
    {
        $store = new UpstreamMemoryStore(new MemoryStoreConfig("facts"));
        $agent = new Agent(new AgentConfig(
            $this->failingModel(),
            retryStrategy: null,
            memoryManager: new MemoryManager([$store], injection: false),
        ));

        try {
            $agent->invoke("work");
            self::fail("The model failure should have propagated.");
        } catch (ModelException $exception) {
            self::assertSame("failed", $exception->getMessage());
        }
        self::assertSame(1, $store->flushes);

        try {
            $agent->resume([]);
            self::fail("Resume should have been rejected.");
        } catch (ConfigurationException) {
            self::assertSame(2, $store->flushes);
        }
    }

    public function testFlushFailureReplacesAnInvocationFailure(): void
    {
        $store = new UpstreamMemoryStore(new MemoryStoreConfig("facts"), fail: true);
        $agent = new Agent(new AgentConfig(
            $this->failingModel(),
            retryStrategy: null,
            memoryManager: new MemoryManager([$store], injection: false),
        ));

        try {
            $agent->invoke("work");
            self::fail("The flush failure should have propagated.");
        } catch (AggregateMemoryException $exception) {
            self::assertStringContainsString("flush failure", $exception->getMessage());
        }
        self::assertSame(1, $store->flushes);
    }

    public function testFlushFailureSurfacesAfterASuccessfulInvoke(): void
    {
        $store = new UpstreamMemoryStore(new MemoryStoreConfig("facts"), fail: true);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text("done")]),
            memoryManager: new MemoryManager([$store]),
        ));

        $this->expectException(AggregateMemoryException::class);
        $agent->invoke("work");
    }

    private function failingModel(): Model
    {
        return new class extends Model {
            public function __construct()
            {
                parent::__construct();
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                throw new ModelException("failed");
            }
        };
    }
}
