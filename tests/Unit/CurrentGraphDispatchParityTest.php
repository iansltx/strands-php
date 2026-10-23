<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\MultiAgent\ExecutionSupport;
use Strands\MultiAgent\Graph;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\GraphNodeResult;
use Strands\MultiAgent\GraphRunResult;
use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\Session\SessionCodec;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\InMemoryStorage;
use Strands\Support\Json;
use Strands\Tests\Fixtures\MultiAgent\StatusOrchestrator;

/** Parity with upstream 2ea678aa5 dispatch and 109c15b5d failed-edge pruning. */
final class CurrentGraphDispatchParityTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function inFlightStatuses(): iterable
    {
        yield 'executing' => ['executing'];
        yield 'dispatched' => ['dispatched'];
    }

    #[DataProvider('inFlightStatuses')]
    public function testDispatchedSiblingExcludedFromResumeFrontier(string $status): void
    {
        $left = $this->node('left');
        $right = $this->node('right');
        $graph = $this->twoEntryGraph($left, $right, $this->node('join'));
        $result = new GraphRunResult([
            new GraphNodeResult(
                'left',
                $left,
                ExecutionSupport::syntheticAgentResult('left done'),
            ),
            new GraphNodeResult(
                'right',
                $right,
                ExecutionSupport::syntheticAgentResult(''),
                MultiAgentStatus::from($status),
            ),
        ], status: MultiAgentStatus::Executing);

        // Upstream test_graph.py:3783: right has no completed ancestor to seed it.
        $state = $graph->serializeState($result);

        self::assertSame(['right'], $state['nextNodesToExecute']);
        self::assertSame(['left'], $state['completedNodeIds']);
        self::assertSame([], $state['failedNodeIds']);
        self::assertSame([], $state['interruptedNodeIds']);
    }

    /** @return iterable<string, array{string}> */
    public static function dispatchedSpellings(): iterable
    {
        yield 'lowercase' => ['dispatched'];
        yield 'uppercase' => ['DISPATCHED'];
    }

    #[DataProvider('dispatchedSpellings')]
    public function testDispatchedStatusDeserializesWithoutBecomingPending(string $status): void
    {
        $graph = $this->twoEntryGraph($this->node('left'), $this->node('right'), $this->node('join'));
        $graph->deserializeState([
            'type' => 'graph',
            'status' => 'executing',
            'nodeResults' => [
                ['nodeId' => 'left', 'status' => 'completed', 'text' => 'left done'],
                ['nodeId' => 'right', 'status' => $status],
            ],
            'nextNodesToExecute' => ['right'],
        ]);

        $state = $graph->serializeState();
        self::assertSame('dispatched', $state['nodeStatuses']['right']);
        self::assertSame(['right'], $state['nextNodesToExecute']);
        $graph->deserializeState($state);
        self::assertSame($state, $graph->serializeState());
    }

    /** @return iterable<string, array{bool}> */
    public static function batchTypes(): iterable
    {
        yield 'entry batch' => [false];
        yield 'successor batch' => [true];
    }

    #[DataProvider('batchTypes')]
    public function testWholeBatchIsDispatchedBeforeAnyNodeHookOrExecution(bool $withRoot): void
    {
        $root = $this->node('root');
        $left = $this->node('left');
        $right = $this->node('right');
        $builder = GraphBuilder::create();
        if ($withRoot) {
            $builder->addNode('root', $root);
        }
        $builder->addNode('left', $left)->addNode('right', $right);
        if ($withRoot) {
            $builder->addEdge('root', 'left')->addEdge('root', 'right');
        } else {
            $builder->entryPoint('right');
        }
        $graph = $builder->build();
        $snapshots = [];
        $graph->addHook('multiAgentBeforeNode', static function (MultiAgentEvent $event) use (
            $graph,
            &$snapshots,
        ): void {
            if ($event->data['nodeId'] === 'left') {
                $snapshots[] = $graph->serializeState();
            }
        });

        $stream = $graph->stream('batch task');
        foreach ($stream as $event) {
            if (
                $event instanceof MultiAgentEvent &&
                $event->type === 'multiAgentBeforeNode' &&
                $event->data['nodeId'] === 'left'
            ) {
                break;
            }
        }

        self::assertCount(1, $snapshots);
        $state = $snapshots[0];
        self::assertSame('executing', $state['status']);
        self::assertSame('executing', $state['nodeStatuses']['left']);
        self::assertSame('dispatched', $state['nodeStatuses']['right']);
        self::assertSame(['left', 'right'], $state['nextNodesToExecute']);
        self::assertSame($withRoot ? ['root'] : [], $state['path']);
        self::assertCount($withRoot ? 1 : 0, $state['nodeResults']);
        self::assertSame($withRoot ? 1 : 0, $state['executionCount']);
        self::assertSame(0, $left->calls);
        self::assertSame(0, $right->calls);
    }

    /** @return iterable<string, array{bool}> */
    public static function snapshotModes(): iterable
    {
        yield 'serializeState' => [false];
        yield 'node-strategy snapshot' => [true];
    }

    #[DataProvider('snapshotModes')]
    public function testRestoreRunsFanInOnceAfterLeftStopsWithRightStillDispatched(bool $persist): void
    {
        $left = $this->node('left');
        $right = $this->node('right');
        $join = $this->node('join');
        $storage = new InMemoryStorage();
        $graph = $this->twoEntryGraph(
            $left,
            $right,
            $join,
            $persist ? new SnapshotSessionManager('dispatch', $storage) : null,
        );
        $stream = $graph->stream('two entry points');
        foreach ($stream as $event) {
            if (
                $event instanceof MultiAgentEvent &&
                $event->type === 'multiAgentNodeStop' &&
                $event->data['nodeId'] === 'left'
            ) {
                break;
            }
        }

        $state = $graph->serializeState();
        if ($persist) {
            $raw = $storage->read('session/dispatch/scopes/multiAgent/graph/snapshots/snapshot_latest.json');
            self::assertNotNull($raw);
            $snapshot = Snapshot::fromArray(SessionCodec::decode(Json::decodeObject($raw)));
            $state = $snapshot->data()['state'];
            self::assertIsArray($state);
        }

        self::assertSame(['right'], $state['nextNodesToExecute']);
        self::assertSame('completed', $state['nodeStatuses']['left']);
        self::assertSame('dispatched', $state['nodeStatuses']['right']);
        self::assertSame(['left'], $state['path']);
        self::assertCount(1, $state['nodeResults']);
        self::assertSame(1, $state['executionCount']);
        self::assertSame(0, $right->calls);
        self::assertSame(0, $join->calls);

        $resumedLeft = $this->node('left');
        $resumedRight = $this->node('right');
        $resumedJoin = $this->node('join');
        $resumed = $this->twoEntryGraph($resumedLeft, $resumedRight, $resumedJoin);
        $resumed->deserializeState($state);
        $resumedSnapshots = [];
        $resumed->addHook('multiAgentBeforeNode', static function (MultiAgentEvent $event) use (
            $resumed,
            &$resumedSnapshots,
        ): void {
            if ($event->data['nodeId'] === 'right') {
                $resumedSnapshots[] = $resumed->serializeState();
            }
        });
        $result = $resumed->run('two entry points');

        self::assertCount(1, $resumedSnapshots);
        self::assertSame(['left'], $resumedSnapshots[0]['path']);
        self::assertSame(['right'], $resumedSnapshots[0]['nextNodesToExecute']);
        self::assertSame(1, $resumedSnapshots[0]['executionCount']);
        self::assertSame('executing', $resumedSnapshots[0]['nodeStatuses']['right']);
        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(['left', 'right', 'join'], $result->path());
        self::assertSame(0, $resumedLeft->calls);
        self::assertSame(1, $resumedRight->calls);
        self::assertSame(1, $resumedJoin->calls);
        self::assertCount(1, $resumedJoin->inputs);
        /** @var list<\Strands\Messages\ContentBlock> $joinInput */
        $joinInput = $resumedJoin->inputs[0];
        self::assertSame(
            "Original Task: two entry points\nInputs from previous nodes:\nFrom left:  - Agent: left done\nFrom right:  - Agent: right done",
            ExecutionSupport::inputToText($joinInput),
        );
        self::assertSame(3, $result->executionCount);
        self::assertSame(['left', 'right', 'join'], $result->completedNodeIds());
    }

    public function testFreshInvocationDoesNotReusePreviousBatchStatuses(): void
    {
        $left = $this->node('left');
        $right = $this->node('right');
        $graph = $this->twoEntryGraph($left, $right, $this->node('join'));
        $graph->run('first');

        $stream = $graph->stream('second');
        foreach ($stream as $event) {
            if (
                $event instanceof MultiAgentEvent &&
                $event->type === 'multiAgentNodeStop' &&
                $event->data['nodeId'] === 'left'
            ) {
                break;
            }
        }

        $state = $graph->serializeState();
        self::assertSame(['left'], $state['path']);
        self::assertSame(['right'], $state['nextNodesToExecute']);
        self::assertSame('dispatched', $state['nodeStatuses']['right']);
        self::assertSame(1, $right->calls);
    }

    public function testFailedNodePrunesItsWholeBranchWithoutEvaluatingOutgoingConditions(): void
    {
        $failed = $this->node('failed', MultiAgentStatus::Failed);
        $downstream = $this->node('downstream');
        $leaf = $this->node('leaf');
        $conditionCalls = 0;
        $graph = GraphBuilder::create()
            ->addNode('failed', $failed)
            ->addNode('downstream', $downstream)
            ->addNode('leaf', $leaf)
            ->addEdge('failed', 'downstream', static function () use (&$conditionCalls): bool {
                $conditionCalls++;
                return true;
            })
            ->addEdge('downstream', 'leaf')
            ->build();

        $result = $graph->run('failed branch');

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertSame(['failed'], $result->path());
        self::assertSame(['failed'], $result->failedNodeIds());
        self::assertSame([], $result->completedNodeIds());
        self::assertSame(0, $conditionCalls);
        self::assertSame(0, $downstream->calls);
        self::assertSame(0, $leaf->calls);
    }

    public function testFailedBranchDoesNotBlockHealthySiblingOrItsDownstream(): void
    {
        $afterFailed = $this->node('after_failed');
        $healthy = $this->node('healthy');
        $afterHealthy = $this->node('after_healthy');
        $graph = GraphBuilder::create()
            ->addNode('failed', $this->node('failed', MultiAgentStatus::Failed))
            ->addNode('healthy', $healthy)
            ->addNode('after_failed', $afterFailed)
            ->addNode('after_healthy', $afterHealthy)
            ->entryPoint('healthy')
            ->addEdge('failed', 'after_failed')
            ->addEdge('healthy', 'after_healthy')
            ->build();

        $result = $graph->run('parallel branches');

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertSame(['failed', 'healthy', 'after_healthy'], $result->path());
        self::assertSame(['healthy', 'after_healthy'], $result->completedNodeIds());
        self::assertSame(['failed'], $result->failedNodeIds());
        self::assertSame(0, $afterFailed->calls);
        self::assertSame(1, $healthy->calls);
        self::assertSame(1, $afterHealthy->calls);
        self::assertCount(1, $afterHealthy->inputs);
        /** @var list<\Strands\Messages\ContentBlock> $healthyInput */
        $healthyInput = $afterHealthy->inputs[0];
        self::assertSame(
            "Original Task: parallel branches\nInputs from previous nodes:\nFrom healthy:  - Agent: healthy done",
            ExecutionSupport::inputToText($healthyInput),
        );
    }

    public function testFailedEdgeCannotNominateSharedSuccessorWhenHealthyEdgeIsFalse(): void
    {
        $join = $this->node('join');
        $conditionCalls = 0;
        $graph = GraphBuilder::create()
            ->addNode('failed', $this->node('failed', MultiAgentStatus::Failed))
            ->addNode('healthy', $this->node('healthy'))
            ->addNode('join', $join)
            ->entryPoint('healthy')
            ->addEdge('failed', 'join', static function () use (&$conditionCalls): bool {
                $conditionCalls++;
                return true;
            })
            ->addEdge('healthy', 'join', static fn(): bool => false)
            ->build();

        $result = $graph->run('shared successor');

        self::assertSame(['failed', 'healthy'], $result->path());
        self::assertSame(0, $conditionCalls);
        self::assertSame(0, $join->calls);
    }

    public function testFailedNodeDoesNotOverrideInterruptedSiblingStatus(): void
    {
        $graph = GraphBuilder::create()
            ->addNode('failed', $this->node('failed', MultiAgentStatus::Failed))
            ->addNode('interrupted', $this->node('interrupted', MultiAgentStatus::Interrupted))
            ->entryPoint('interrupted')
            ->build();

        $result = $graph->run('interrupt wins');

        self::assertSame(MultiAgentStatus::Interrupted, $result->status());
        self::assertSame(['failed'], $result->failedNodeIds());
        self::assertSame(['interrupted'], $result->interruptedNodeIds());
    }

    private function node(
        string $id,
        MultiAgentStatus $status = MultiAgentStatus::Completed,
    ): StatusOrchestrator {
        return new StatusOrchestrator($id, $id . ' done', $status);
    }

    private function twoEntryGraph(
        StatusOrchestrator $left,
        StatusOrchestrator $right,
        StatusOrchestrator $join,
        ?SnapshotSessionManager $sessionManager = null,
    ): Graph {
        return GraphBuilder::create()
            ->addNode('left', $left)
            ->addNode('right', $right)
            ->addNode('join', $join)
            ->entryPoint('right')
            ->addEdge('left', 'join')
            ->addEdge('right', 'join')
            ->sessionManager($sessionManager)
            ->build();
    }
}
