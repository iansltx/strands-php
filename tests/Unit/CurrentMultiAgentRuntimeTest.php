<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\CancelledException;
use Amp\DeferredFuture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\CancellationSignal;
use Strands\Agent\CancellationToken;
use Strands\Agent\InvokeOptions;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\MultiAgent\ExecutionSupport;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\Swarm;
use Strands\Runtime\CancellationBridge;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class CurrentMultiAgentRuntimeTest extends TestCase
{
    public function testFastSiblingStreamsAndFinishesWhileTheFirstIsWaiting(): void
    {
        /** @var DeferredFuture<null> $started */
        $started = new DeferredFuture();
        /** @var DeferredFuture<null> $release */
        $release = new DeferredFuture();
        $first = self::agent('first', static function (?CancellationSignal $signal) use ($started, $release): void {
            $started->complete(null);
            self::waitFor($release, $signal);
        });
        $second = self::agent('second', static function (?CancellationSignal $signal) use ($started): void {
            self::waitFor($started, $signal);
        });
        $join = new Agent(new AgentConfig(new ScriptedModel([Events::text('combined')]), id: 'join'));
        $graph = GraphBuilder::create()->addNode('first', $first)->addNode('second', $second)->addNode('join', $join)
            ->entryPoint('second')->addEdge('first', 'join')->addEdge('second', 'join')->overallTimeout(1)->build();
        $stream = $graph->stream('classify');
        $sawSecondDelta = false;
        foreach ($stream as $event) {
            if (!$event instanceof MultiAgentEvent || ($event->data['nodeId'] ?? null) !== 'second') {
                continue;
            }
            if (($event->data['event'] ?? null) instanceof ModelContentBlockDeltaEvent) {
                self::assertFalse($release->getFuture()->isComplete());
                $sawSecondDelta = true;
            }
            if ($event->type === 'multiAgentNodeStop') {
                self::assertTrue($sawSecondDelta);
                $release->complete(null);
            }
        }
        $result = $stream->getReturn();
        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(['second', 'first', 'join'], $result->path());
        self::assertSame('combined', $result->text());
        self::assertSame(6, $result->accumulatedUsage()->inputTokens);
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function terminationModes(): iterable
    {
        yield 'graph node deadline' => [false, 'node', 'Node "waiting" execution timed out'];
        yield 'whole graph deadline' => [false, 'overall', 'Graph execution timed out'];
        yield 'external graph abort' => [false, 'cancel', 'Graph execution cancelled'];
        yield 'swarm member deadline' => [true, 'node', 'Swarm member "waiting" execution timed out'];
        yield 'whole swarm deadline' => [true, 'overall', 'Swarm execution timed out'];
        yield 'external swarm abort' => [true, 'cancel', 'Swarm execution cancelled'];
    }

    #[DataProvider('terminationModes')]
    public function testDeadlinesAndCancellationCloseAStillWaitingChild(bool $swarm, string $mode, string $expectedReason): void
    {
        /** @var DeferredFuture<null> $unresolved */
        $unresolved = new DeferredFuture();
        $cancelled = false;
        $agent = self::agent('waiting', static function (?CancellationSignal $signal) use ($unresolved, &$cancelled): void {
            self::waitFor($unresolved, $signal);
            $cancelled = $signal?->isCancelled() ?? false;
        });
        $token = new CancellationToken();
        $timer = $mode === 'cancel' ? EventLoop::delay(0.03, $token->cancel(...)) : null;
        if ($swarm) {
            $orchestrator = new Swarm(['waiting' => $agent], nodeTimeout: $mode === 'node' ? 0.03 : null, overallTimeout: $mode === 'overall' ? 0.03 : null);
        } else {
            $builder = GraphBuilder::create()->addNode('waiting', $agent);
            if ($mode === 'node') {
                $builder->nodeTimeout(0.03);
            } elseif ($mode === 'overall') {
                $builder->overallTimeout(0.03);
            }
            $orchestrator = $builder->build();
        }

        try {
            $result = $orchestrator->run('wait', new InvokeOptions(cancellationSignal: $token));
            self::assertSame(MultiAgentStatus::Failed, $result->status());
            self::assertStringContainsString($expectedReason, $result->failureReason() ?? '');
            self::assertTrue($cancelled);
            self::assertFalse($agent->isInvoking());
        } finally {
            if ($timer !== null) {
                EventLoop::cancel($timer);
            }
        }
    }

    public function testAllInterruptedSiblingsReceiveTheirOwnResponsesOnResume(): void
    {
        $first = $this->interruptedAgent('first');
        $second = $this->interruptedAgent('second');
        $graph = GraphBuilder::create()->addNode('first', $first)->addNode('second', $second)->entryPoint('second')->build();
        $paused = $graph->run('approval');
        self::assertSame(MultiAgentStatus::Interrupted, $paused->status());
        self::assertEqualsCanonicalizing(['first', 'second'], $paused->interruptedNodeIds());
        $interrupts = ExecutionSupport::interruptMap($paused->interrupts());
        self::assertEqualsCanonicalizing(['approval-first', 'approval-second'], array_keys($interrupts));

        $resumed = $graph->run(ExecutionSupport::interruptInput(['approval-first' => 'yes', 'approval-second' => 'yes']));
        self::assertSame(MultiAgentStatus::Completed, $resumed->status());
        self::assertEqualsCanonicalizing(['first', 'second'], $resumed->completedNodeIds());
        self::assertSame([], $resumed->interrupts());
    }

    public function testClosingTheStreamCancelsItsActiveChildren(): void
    {
        /** @var DeferredFuture<null> $started */
        $started = new DeferredFuture();
        /** @var DeferredFuture<null> $unresolved */
        $unresolved = new DeferredFuture();
        $closed = false;
        $first = self::agent('waiting', static function (?CancellationSignal $signal) use ($started, $unresolved, &$closed): void {
            $started->complete(null);
            self::waitFor($unresolved, $signal);
            $closed = $signal?->isCancelled() ?? false;
        });
        $second = self::agent('fast', static function (?CancellationSignal $signal) use ($started): void {
            self::waitFor($started, $signal);
        });
        $graph = GraphBuilder::create()->addNode('waiting', $first)->addNode('fast', $second)->entryPoint('fast')->overallTimeout(1)->build();
        $stream = $graph->stream('start');
        foreach ($stream as $event) {
            if ($event instanceof MultiAgentEvent && ($event->data['event'] ?? null) instanceof ModelContentBlockDeltaEvent) {
                self::assertSame('fast', $event->data['nodeId']);
                break;
            }
        }
        unset($stream);
        self::assertTrue($closed);
        self::assertFalse($first->isInvoking());
        self::assertFalse($second->isInvoking());
    }

    public function testGraphRejectsReusingTheSameExecutorConcurrently(): void
    {
        $agent = self::agent('single', static function (): void {
        });
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('distinct executor instance');
        GraphBuilder::create()->addNode('a', $agent)->addNode('b', $agent)->build();
    }

    private function interruptedAgent(string $id): Agent
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text($id)]), id: $id));
        $agent->addHook(BeforeInvocationEvent::class, static function (object $event) use ($id): void {
            if ($event instanceof BeforeInvocationEvent && $event->agent->appState->get('asked') !== true) {
                $event->agent->appState->set('asked', true);
                throw new InterruptException(new Interrupt('approval-' . $id, 'approval', 'Confirm'));
            }
        });

        return $agent;
    }

    /** @param \Closure(?CancellationSignal): void $beforeAnswer */
    private static function agent(string $id, \Closure $beforeAnswer): Agent
    {
        $model = new class ($id, $beforeAnswer) extends Model {
            /** @param \Closure(?CancellationSignal): void $before */
            public function __construct(private readonly string $answer, private readonly \Closure $before)
            {
                parent::__construct();
            }

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                ($this->before)($options?->cancellationSignal);
                if (!$options?->cancellationSignal?->isCancelled()) {
                    yield from Events::text($this->answer);
                }
            }
        };

        return new Agent(new AgentConfig($model, id: $id));
    }

    /** @param DeferredFuture<null> $gate */
    private static function waitFor(DeferredFuture $gate, ?CancellationSignal $signal): void
    {
        $bridge = $signal === null ? null : new CancellationBridge($signal);
        try {
            $gate->getFuture()->await($bridge?->cancellation());
        } catch (CancelledException $error) {
            if (!$signal?->isCancelled()) {
                throw $error;
            }
        } finally {
            $bridge?->close();
        }
    }
}
