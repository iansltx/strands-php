<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\Snapshot;
use Strands\Agent\StateStore;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\MultiAgent\Spec\AgentSpec;
use Strands\MultiAgent\Spec\Fixed;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\VendedPlugins\HumanInTheLoop;
use Strands\VendedTools\Graph;
use Strands\VendedTools\Swarm;

final class CurrentMultiAgentToolsTest extends TestCase
{
    public function testGraphRejectsCyclesBeforeBuildingChildren(): void
    {
        $tool = Graph::create(
            builder: static fn (AgentSpec $spec): Agent => throw new \LogicException('Builder must never run.'),
            instructions: new Fixed('Check the task.'),
        );
        $this->assertGraphError($tool, [
            ['from_node' => 'one', 'to_node' => 'two'],
            ['from_node' => 'two', 'to_node' => 'one'],
        ], 'edges form a cycle');
    }

    public function testGraphSchedulesRootsFirstAndReportsPartialOutputAtItsStepLimit(): void
    {
        $root = new ScriptedModel([Events::text('root completed')]);
        $leaf = new ScriptedModel([Events::text('must not run')]);
        $graph = Graph::create(
            builder: static fn (AgentSpec $spec): Agent => new Agent(new AgentConfig($spec->name === 'two' ? $root : $leaf)),
            instructions: new Fixed('Check the task.'),
            maxNodeExecutions: 1,
        );

        $this->assertGraphError($graph, [['from_node' => 'two', 'to_node' => 'one']], 'two: root completed');
        self::assertSame(1, $root->calls);
        self::assertSame(0, $leaf->calls);
    }

    public function testVendedSwarmResumesUnderARebuiltParentAndStreamsTheHandoff(): void
    {
        $start = new ScriptedModel([
            Events::toolUse('handoff_to_agent', 'handoff', '{"agent_name":"finish","message":"check"}'),
            Events::text('starter reply'),
        ]);
        $finish = new ScriptedModel([Events::text('finished reply')]);
        $swarm = Swarm::create(
            builder: static fn (AgentSpec $spec): Agent => $spec->name === 'start'
                ? new Agent(new AgentConfig($start, plugins: [new HumanInTheLoop()]))
                : new Agent(new AgentConfig($finish)),
            instructions: new Fixed('Check the task.'),
        );
        $toolCall = Json::encode(['task' => 'Review', 'agents' => [['name' => 'finish'], ['name' => 'start']], 'entry_point' => 'start']);
        $parent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('swarm', 'team/1', $toolCall),
        ]), tools: [$swarm]));

        $waiting = $parent->invoke('go');
        self::assertSame(StopReason::Interrupt, $waiting->stopReason);
        self::assertStringStartsWith('v1:swarm:team%2F1:', $waiting->interrupts[0]->id);
        self::assertSame(0, $finish->calls);

        $restored = new Agent(new AgentConfig(new ScriptedModel([Events::text('parent finished')]), tools: [$swarm]));
        $restored->loadSnapshot(Snapshot::fromDict(Json::decodeObject(Json::encode($parent->takeSnapshot()->toDict()))));
        $result = $restored->resume([$waiting->interrupts[0]->id => 'yes']);

        self::assertSame('parent finished', $result->text());
        self::assertSame(1, $finish->calls);
        $retainedResult = Json::encode($restored->messages()[2]);
        self::assertStringContainsString('start: starter reply', $retainedResult);
        self::assertStringContainsString('finish: finished reply', $retainedResult);
    }

    /** @param list<array{from_node: string, to_node: string}> $edges */
    private function assertGraphError(Tool $tool, array $edges, string $expected): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('unused')])));
        $input = ['task' => 'Review', 'nodes' => [['name' => 'one'], ['name' => 'two']], 'edges' => $edges];
        $stream = $tool->stream(new ToolContext(new ToolUseBlock('graph', 'graph-1', $input), $agent, new StateStore()));
        foreach ($stream as $_) {
        }
        $result = $stream->getReturn();

        self::assertSame('error', $result->status);
        self::assertInstanceOf(TextBlock::class, $result->content[0]);
        self::assertStringContainsString($expected, $result->content[0]->text);
    }
}
