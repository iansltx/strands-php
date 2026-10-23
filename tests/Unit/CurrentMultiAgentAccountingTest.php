<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Models\Metrics;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Models\Usage;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\MultiAgentAccounting;
use Strands\MultiAgent\Swarm;
use Strands\MultiAgent\SwarmContext;
use Strands\MultiAgent\SwarmHandoff;
use Strands\MultiAgent\SwarmMemberResult;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

/** Upstream 823eabffa: graph.py nested NodeResult; graph/swarm _accumulate_metrics and restore tests. */
final class CurrentMultiAgentAccountingTest extends TestCase
{
    public function testNestedSwarmAccountsForEveryTurnIncludingRepeatedMember(): void
    {
        $alpha = new Agent(new AgentConfig(new ScriptedModel([$this->events('alpha')])));
        $beta = new Agent(new AgentConfig(new ScriptedModel([$this->events('beta')])));
        $swarm = new Swarm(
            ['alpha' => $alpha, 'beta' => $beta],
            handoffDecider: static function (SwarmMemberResult $result, SwarmContext $context): ?SwarmHandoff {
                return match (count($context->history)) {
                    1 => new SwarmHandoff('alpha', 'beta', 'continue'),
                    2 => new SwarmHandoff('beta', 'alpha', 'review'),
                    default => null,
                };
            },
        );
        $graph = GraphBuilder::create()->addNode('team', $swarm)->build();
        $result = $graph->run('work');
        $nested = $result->last()->result;

        self::assertInstanceOf(MultiAgentAccounting::class, $nested);
        self::assertSame(['alpha', 'beta', 'alpha'], $nested->path());
        self::assertSame((new Usage(30, 15, 240, 60, 345))->toArray(), $result->accumulatedUsage()->toArray());
        self::assertSame($nested->accumulatedUsage()->toArray(), $result->accumulatedUsage()->toArray());
        self::assertSame(37.5, $result->accumulatedMetrics()->latencyMs);
        self::assertSame(3, $result->executionCount);
        self::assertSame($nested->executionTime(), $result->last()->executionTime);
        // Captured totals do not alias the Agent's mutable lifetime metrics.
        $alpha->invoke('outside this run');
        self::assertSame(345, $nested->accumulatedUsage()->totalTokens());
        self::assertSame(37.5, $nested->accumulatedMetrics()->latencyMs);
    }

    #[DataProvider('orchestrators')]
    public function testToolLoopCountsOneExecutorInvocationRatherThanModelCycles(bool $swarm): void
    {
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([
                Events::toolUse('lookup', 'tool-1', '{}'),
                $this->events('done'),
            ]),
            tools: [FunctionTool::fromCallable(static fn (): string => 'found', 'lookup', 'Lookup')],
        ));
        $runner = $swarm ? new Swarm(['worker' => $agent])
            : GraphBuilder::create()->addNode('worker', $agent)->build();
        $result = $runner->run('work');
        self::assertSame(2, $agent->eventLoopMetrics()->cycleCount);
        self::assertSame(1, $result->executionCount);
        self::assertSame(115, $result->accumulatedUsage()->totalTokens());
    }

    /** @return iterable<string, array{bool}> */
    public static function orchestrators(): iterable
    {
        yield 'graph' => [false];
        yield 'swarm' => [true];
    }

    #[DataProvider('orchestrators')]
    public function testRepeatedInvocationsExcludePreviousAgentLifetimeMetrics(bool $swarm): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([$this->events('done')])));
        $runner = $swarm ? new Swarm(['worker' => $agent])
            : GraphBuilder::create()->addNode('worker', $agent)->build();
        $agent->invoke('preexisting lifetime usage');
        $first = $runner->run('first');
        $second = $runner->run('second');
        foreach ([$first, $second] as $result) {
            self::assertSame((new Usage(10, 5, 80, 20, 115))->toArray(), $result->accumulatedUsage()->toArray());
            self::assertSame(12.5, $result->accumulatedMetrics()->latencyMs);
            self::assertSame(1, $result->executionCount);
        }
    }

    #[DataProvider('orchestrators')]
    public function testResumeRoundTripPreservesAndAccumulatesIndependentCounters(bool $swarm): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([$this->events('new output')])));
        $runner = $swarm ? new Swarm(['worker' => $agent])
            : GraphBuilder::create()->addNode('worker', $agent)->build();
        $payload = [
            'type' => $swarm ? 'swarm' : 'graph',
            'status' => 'executing',
            'nextNodesToExecute' => ['worker'],
            'readyMemberIds' => ['worker'],
            'currentMemberId' => 'worker',
            'accumulatedUsage' => (new Usage(11, 22, 7, 9, 149))->toArray(),
            'accumulatedMetrics' => ['latencyMs' => 44.0],
            'executionCount' => 3,
            'executionTime' => 555,
            'shared' => ['worker' => ['fact' => 'persist me']],
        ];
        $runner->deserializeState($payload);
        $saved = Json::decodeObject(Json::encode($runner->serializeState()));
        $runner->deserializeState($saved);
        $resaved = $runner->serializeState();
        foreach (['accumulatedUsage', 'accumulatedMetrics', 'executionCount', 'executionTime', 'shared'] as $key) {
            self::assertEquals($payload[$key], $resaved[$key], $key);
        }

        $result = $runner->run('resume');
        self::assertSame((new Usage(21, 27, 87, 29, 264))->toArray(), $result->accumulatedUsage()->toArray());
        self::assertSame(56.5, $result->accumulatedMetrics()->latencyMs);
        self::assertSame(4, $result->executionCount);
        self::assertGreaterThanOrEqual(555, $result->executionTime);
        self::assertSame($result->executionTime, $runner->serializeState()['executionTime']);
        self::assertSame($result->accumulatedUsage()->toArray(), $result->jsonSerialize()['accumulatedUsage']);
    }

    /** @return list<ModelStreamEvent> */
    private function events(string $text): array
    {
        $events = Events::text($text);
        array_pop($events);
        $events[] = new ModelMetadataEvent(new Usage(10, 5, 80, 20, 115), new Metrics(12.5));
        return $events;
    }
}
