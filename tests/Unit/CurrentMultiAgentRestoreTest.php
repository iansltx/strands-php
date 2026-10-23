<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\Message;
use Strands\Messages\JsonBlock;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\Swarm;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\MultiAgent\RecordingScriptedModel;

/** Upstream 823eabffa: Graph.deserialize_state and Swarm._reset_for_fresh_run. */
final class CurrentMultiAgentRestoreTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function orchestrators(): iterable
    {
        yield 'graph' => [false];
        yield 'swarm' => [true];
    }

    #[DataProvider('orchestrators')]
    public function testTerminalRestoreResetsRunAndAgentStateBeforeFreshInvocation(bool $swarm): void
    {
        $model = new RecordingScriptedModel([Events::text('old output'), Events::text('fresh output')]);
        $agent = new Agent(new AgentConfig($model, messages: [Message::assistant('constructor history')]));
        $runner = $swarm ? new Swarm(['worker' => $agent])
            : GraphBuilder::create()->addNode('worker', $agent)->build();
        $runner->run('old task');
        $saved = Json::decodeObject(Json::encode($runner->serializeState()));
        $saved['executionTime'] = 900000;
        $runner->deserializeState($saved);

        self::assertSame('pending', $runner->serializeState()['status']);
        self::assertSame([], $runner->serializeState()['path']);
        self::assertSame([], $runner->serializeState()['shared']);
        self::assertSame(0, $runner->serializeState()['executionCount']);
        self::assertSame(0, $runner->serializeState()['executionTime']);
        self::assertCount(1, $agent->messages());
        self::assertSame('constructor history', $agent->messages()[0]->text());
        $result = $runner->run('new task');

        self::assertSame('fresh output', $result->text());
        self::assertSame(['worker'], $result->path());
        self::assertSame(1, $result->executionCount);
        self::assertSame(5, $result->accumulatedUsage()->totalTokens());
        self::assertSame(12.5, $result->accumulatedMetrics()->latencyMs);
        self::assertCount(2, $model->invocations);
        self::assertCount(2, $model->invocations[1]);
        self::assertSame('new task', $model->invocations[1][1]->text());
        self::assertStringNotContainsString('old output', Json::encode($model->invocations[1]));
        self::assertLessThan(900000, $result->executionTime);
    }

    #[DataProvider('orchestrators')]
    public function testInterruptedRestoreKeepsHistorySharedContextAndAccounting(bool $swarm): void
    {
        $model = new RecordingScriptedModel([
            Events::text('waiting', StopReason::Interrupt),
            Events::text('approved output'),
        ]);
        $agent = new Agent(new AgentConfig($model));
        $runner = $swarm ? new Swarm(['worker' => $agent])
            : GraphBuilder::create()->addNode('worker', $agent)->build();
        self::assertSame(MultiAgentStatus::Interrupted, $runner->run('original')->status());
        $saved = Json::decodeObject(Json::encode($runner->serializeState()));
        $saved['executionTime'] = 555;
        $runner->deserializeState($saved);
        self::assertSame('interrupted', $runner->serializeState()['status']);
        self::assertCount(2, $agent->messages());
        self::assertSame($saved['shared'], $runner->serializeState()['shared']);
        $result = $runner->run('approved');

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(10, $result->accumulatedUsage()->totalTokens());
        self::assertSame(25.0, $result->accumulatedMetrics()->latencyMs);
        self::assertSame(2, $result->executionCount);
        self::assertGreaterThanOrEqual(555, $result->executionTime);
        self::assertStringContainsString('approved', $model->invocations[1][2]->text());
    }

    #[DataProvider('orchestrators')]
    public function testRejectedSnapshotDoesNotResetExistingAgentOrRun(bool $swarm): void
    {
        $agent = new Agent(new AgentConfig(new RecordingScriptedModel([Events::text('done')])));
        $runner = $swarm ? new Swarm(['worker' => $agent])
            : GraphBuilder::create()->addNode('worker', $agent)->build();
        $runner->run('work');
        $state = $runner->serializeState();
        try {
            $runner->deserializeState(['type' => $swarm ? 'swarm' : 'graph', 'id' => 'wrong id']);
            self::fail('Mismatched identity must be rejected before resetting state.');
        } catch (\InvalidArgumentException) {
            self::assertSame($state, $runner->serializeState());
            self::assertCount(2, $agent->messages());
        }
    }

    public function testGraphResumeRetainsOriginalContentBlocksInDependencyTemplate(): void
    {
        $rootModel = new RecordingScriptedModel([Events::text('root output')]);
        $sinkModel = new RecordingScriptedModel([Events::text('done')]);
        $graph = GraphBuilder::create()
            ->addNode('root', new Agent(new AgentConfig($rootModel)))
            ->addNode('sink', new Agent(new AgentConfig($sinkModel)))
            ->addEdge('root', 'sink')->build();
        $task = [new TextBlock('original'), new JsonBlock(['data' => 1])];
        foreach ($graph->stream($task) as $event) {
            if ($event instanceof MultiAgentEvent && $event->type === 'multiAgentNodeStop') {
                break;
            }
        }
        $saved = Json::decodeObject(Json::encode($graph->serializeState()));
        $graph->deserializeState($saved);
        $graph->run('not the original task');

        self::assertSame(1, $rootModel->calls);
        self::assertSame(1, $sinkModel->calls);
        $blocks = $sinkModel->invocations[0][0]->content;
        self::assertEquals([
            new TextBlock('Original Task:'), ...$task,
            new TextBlock("\nInputs from previous nodes:"),
            new TextBlock("\nFrom root:"),
            new TextBlock('  - Agent: root output'),
        ], $blocks);
    }

    public function testGraphUsesExactDependencyBlocksForOneAndMultiplePredecessors(): void
    {
        $a = new Agent(new AgentConfig(new RecordingScriptedModel([Events::text('alpha')])));
        $b = new Agent(new AgentConfig(new RecordingScriptedModel([Events::text('beta')])));
        $one = new RecordingScriptedModel([Events::text('one')]);
        $join = new RecordingScriptedModel([Events::text('joined')]);
        $graph = GraphBuilder::create()
            ->addNode('a', $a)->addNode('b', $b)->entryPoint('b')
            ->addNode('one', new Agent(new AgentConfig($one)))
            ->addNode('join', new Agent(new AgentConfig($join)))
            ->addEdge('a', 'one')->addEdge('a', 'join')->addEdge('b', 'join')->build();
        $graph->run('original');
        $texts = static fn (array $blocks): array => array_map(
            static fn (TextBlock $block): string => $block->text,
            $blocks,
        );
        self::assertSame([
            'Original Task: original', "\nInputs from previous nodes:", "\nFrom a:", '  - Agent: alpha',
        ], $texts($one->invocations[0][0]->content));
        self::assertSame([
            'Original Task: original', "\nInputs from previous nodes:", "\nFrom a:", '  - Agent: alpha',
            "\nFrom b:", '  - Agent: beta',
        ], $texts($join->invocations[0][0]->content));
    }
}
