<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\DeferredFuture;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Limits;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Memory\AddMessagesContext;
use Strands\Memory\AddMessagesMemoryStore;
use Strands\Memory\Extraction\ExtractionBinding;
use Strands\Memory\Extraction\ExtractionConfig;
use Strands\Memory\Extraction\ExtractionCoordinator;
use Strands\Memory\Extraction\ExtractionResolver;
use Strands\Memory\Extraction\InvocationTrigger;
use Strands\Memory\Extraction\ModelExtractor;
use Strands\Memory\MemoryManager;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\WritableMemoryStore;
use Strands\Messages\Message;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\SpanRecord;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryContext;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;

final class CurrentBackgroundMemoryTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStreamingReturnsBeforeExtractionAndSharesUsageWhenFlushed(): void
    {
        $saveContext = null;
        $invocationTrace = null;
        $aux = new AgenticScriptedModel([Events::text('[{"content":"Use dark mode"}]')]);
        $store = $this->createMock(WritableMemoryStore::class);
        $store->method('config')->willReturn(new MemoryStoreConfig(
            'preferences',
            writable: true,
            extraction: new ExtractionConfig(trigger: new InvocationTrigger(), extractor: new ModelExtractor($aux)),
        ));
        $store->expects(self::once())->method('add')->with('Use dark mode', null)->willReturnCallback(static function () use (&$saveContext): void {
            $saveContext = CurrentContext::current();
        });
        $previous = Telemetry::current();
        $telemetry = Telemetry::inMemory();
        $tracer = $telemetry->tracer;
        self::assertInstanceOf(InMemoryTracer::class, $tracer);
        Telemetry::setGlobal($telemetry);
        try {
            $manager = new MemoryManager([$store], injection: false);
            $agent = new Agent(new AgentConfig(
                new AgenticScriptedModel([Events::text('Noted')]),
                plugins: [$telemetry->plugin()],
                memoryManager: $manager,
            ));
            $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$invocationTrace): void {
                if ($event instanceof AfterInvocationEvent) {
                    $invocationTrace = $event->telemetryContext;
                }
            });
            $stream = $agent->stream('I prefer dark mode', new InvokeOptions(limits: new Limits(turns: 1)));
            foreach ($stream as $_) {
            }
            $result = $stream->getReturn();
            self::assertSame('Noted', $result->text());
            self::assertSame(0, $aux->calls);
            self::assertNotNull($result->invocationContext);
            self::assertSame(5, $result->invocationContext->usage()->totalTokens());

            $manager->flush();

            self::assertSame(1, $aux->calls);
            self::assertSame(10, $result->invocationContext->usage()->totalTokens());
            self::assertSame(1, $result->invocationContext->turnsTaken());
            self::assertInstanceOf(TelemetryContext::class, $invocationTrace);
            self::assertInstanceOf(TelemetryContext::class, $saveContext);
            self::assertNotSame($invocationTrace->traceId, $saveContext->traceId);
            $span = array_find($tracer->spans(), static fn (SpanRecord $span): bool => $span->name === 'memory.extract');
            self::assertSame($invocationTrace->traceId, $span?->attributes['memory.parent.trace_id'] ?? null);
            self::assertSame($invocationTrace->spanId, $span?->attributes['memory.parent.span_id'] ?? null);
        } finally {
            Telemetry::setGlobal($previous);
        }
    }

    public function testConcurrentSavesKeepMessagesNeededByAFailingStoreRetry(): void
    {
        $started = new DeferredFuture();
        $siblingFinished = new DeferredFuture();
        $attempts = [];
        $slow = $this->createMock(AddMessagesMemoryStore::class);
        $slow->method('config')->willReturn(new MemoryStoreConfig('slow', writable: true));
        $slow->expects(self::exactly(2))->method('addMessages')->willReturnCallback(static function (
            array $messages,
            ?AddMessagesContext $context,
        ) use (
            &$attempts,
            $started,
            $siblingFinished
): void {
            $attempts[] = [$messages[0]->text(), $context?->sequenceNumbers];
            if (count($attempts) === 1) {
                $started->complete();
                $siblingFinished->getFuture()->await();
                throw new \RuntimeException('First write failed.');
            }
        });
        $fast = $this->createMock(AddMessagesMemoryStore::class);
        $fast->method('config')->willReturn(new MemoryStoreConfig('fast', writable: true));
        $fast->expects(self::once())->method('addMessages')->willReturnCallback(static function () use ($started, $siblingFinished): void {
            $started->getFuture()->await();
            $siblingFinished->complete();
        });
        $slowConfig = ExtractionResolver::resolve(true, $slow);
        $fastConfig = ExtractionResolver::resolve(true, $fast);
        self::assertNotNull($slowConfig);
        self::assertNotNull($fastConfig);
        $coordinator = new ExtractionCoordinator([
            new ExtractionBinding($slow, $slowConfig),
            new ExtractionBinding($fast, $fastConfig),
        ], new AgenticScriptedModel([]));
        $coordinator->record(Message::user('First entry'));
        $coordinator->schedule($slow);
        $coordinator->schedule($fast);
        $coordinator->flush();

        self::assertSame([['First entry', [0]], ['First entry', [0]]], $attempts);
    }
}
