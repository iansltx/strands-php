<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Limits;
use Strands\Agent\Snapshot;
use Strands\Messages\TextBlock;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\MultiAgentSnapshot;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\Swarm;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\VendedPlugins\HumanInTheLoop;

final class CurrentMultiAgentInterruptTest extends TestCase
{
    public function testGraphRestartsAtItsInterruptedNodeAndPreservesRequestBudget(): void
    {
        $tool = new FunctionTool('check', 'Confirm the review.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ): string {
            self::assertSame(false, $context->interrupt('confirm'));

            return 'confirmed';
        });
        $initial = GraphBuilder::create()
            ->addNode('first', new Agent(new AgentConfig(new ScriptedModel([Events::text('first finished')]))))
            ->addNode('review', new Agent(new AgentConfig(new ScriptedModel([
                Events::toolUse('check', 'confirm', '{}'),
            ]), tools: [$tool])))
            ->addEdge('first', 'review')->build();

        $waiting = $initial->run(new TextBlock('original task'), new InvokeOptions(limits: new Limits(turns: 3)));
        self::assertSame(MultiAgentStatus::Interrupted, $waiting->status());
        $snapshot = $this->roundTrip(MultiAgentSnapshot::takeSnapshot($initial));
        $first = new ScriptedModel([Events::text('duplicate')]);
        $review = new ScriptedModel([Events::text('review finished')]);
        $restored = GraphBuilder::create()
            ->addNode('first', new Agent(new AgentConfig($first)))
            ->addNode('review', new Agent(new AgentConfig($review, tools: [$tool])))
            ->addEdge('first', 'review')->build();
        MultiAgentSnapshot::loadSnapshot($restored, $snapshot);

        $result = $restored->run($this->response($waiting->interrupts(), false));

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame('review finished', $result->text());
        self::assertSame(['first', 'review'], $result->path());
        self::assertSame(0, $first->calls);
        self::assertSame(1, $review->calls);
        self::assertSame(3, $result->invocationContext?->turnsTaken());
    }

    public function testSwarmRebindsTheInterruptedHandoffToItsRestoredCoordinator(): void
    {
        $origin = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('handoff_to_agent', 'handoff', '{"agent_name":"finish","message":"finish the review"}'),
        ]), plugins: [new HumanInTheLoop()]));
        $initial = new Swarm([
            'start' => $origin,
            'finish' => new Agent(new AgentConfig(new ScriptedModel([Events::text('final')]))),
        ]);
        $waiting = $initial->run('original task');
        self::assertSame(MultiAgentStatus::Interrupted, $waiting->status());
        $snapshot = $this->roundTrip(MultiAgentSnapshot::takeSnapshot($initial));

        $origin = new Agent(new AgentConfig(new ScriptedModel([Events::text('handoff recorded')]), plugins: [new HumanInTheLoop()]));
        $finish = new AgenticScriptedModel([Events::text('final')]);
        $restored = new Swarm(['start' => $origin, 'finish' => new Agent(new AgentConfig($finish))]);
        MultiAgentSnapshot::loadSnapshot($restored, $snapshot);
        $result = $restored->run($this->response($waiting->interrupts(), true));

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(['start', 'finish'], $result->path());
        self::assertSame('final', $result->text());
        self::assertCount(1, $result->handoffs);
        self::assertStringContainsString('original task', $finish->inputs[0][0]->text());
    }

    public function testInvocationToolOverridesRequireMatchingSpecsAfterRestore(): void
    {
        $runs = 0;
        $tool = new FunctionTool('ephemeral', 'Original tool.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use (&$runs): string {
            $context->interrupt('confirm');
            $runs++;

            return 'confirmed';
        });
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::toolUse('ephemeral', 'check', '{}')])));
        $waiting = $agent->invoke('start', new InvokeOptions(tools: [$tool]));
        $restored = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])));
        $restored->loadSnapshot($this->roundTrip($agent->takeSnapshot()));
        $response = [$waiting->interrupts[0]->id => true];

        try {
            $restored->resume($response, tools: [new FunctionTool(
                'ephemeral',
                'Different tool.',
                ['type' => 'object'],
                static fn (): string => 'wrong',
            )]);
            self::fail('Expected an incompatible invocation tool to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('original tool specifications', $exception->getMessage());
        }
        self::assertTrue($restored->isInterrupted());
        self::assertSame(0, $runs);
        self::assertSame('done', $restored->resume($response, tools: [$tool])->text());
        self::assertSame(1, $runs);
    }

    private function roundTrip(Snapshot $snapshot): Snapshot
    {
        return Snapshot::fromDict(Json::decodeObject(Json::encode($snapshot->toDict())));
    }

    /**
     * @param list<mixed> $interrupts
     * @return list<array<string, mixed>>
     */
    private function response(array $interrupts, mixed $answer): array
    {
        self::assertCount(1, $interrupts);
        self::assertInstanceOf(\Strands\Interrupt\Interrupt::class, $interrupts[0]);

        return [['interruptResponse' => ['interruptId' => $interrupts[0]->id, 'response' => $answer]]];
    }
}
