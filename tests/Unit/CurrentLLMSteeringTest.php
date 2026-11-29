<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvocationContext;
use Strands\Messages\CachePointBlock;
use Strands\Messages\StopReason;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Metrics;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Models\Usage;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\StructuredOutputTool;
use Strands\VendedInterventions\Steering\LLMSteeringHandler;
use Strands\VendedPlugins\SteeringContext;
use Strands\VendedPlugins\SteeringLedgerProvider;

final class CurrentLLMSteeringTest extends TestCase
{
    public function testAuxiliaryModelUsesThePendingAndCompletedLedgerAndChargesUsageToTheCaller(): void
    {
        $model = new AgenticScriptedModel([
            Events::toolUse('work', 'first', '{"attempt":1}'),
            Events::toolUse('work', 'second', '{"attempt":2}'),
            Events::text('done'),
        ]);
        $steering = new AgenticScriptedModel([
            self::decision('proceed', 'Initial attempt.'),
            self::decision('guide', 'Use the result from the first attempt.'),
        ]);
        $runs = 0;
        $tool = new FunctionTool('work', 'Perform work.', ['type' => 'object'], static function () use (&$runs): string {
            $runs++;
            return 'previous result';
        });
        $agent = new Agent(new AgentConfig(
            $model,
            tools: [$tool],
            auxModel: $steering,
            interventions: [new LLMSteeringHandler('Check for repeated work.')],
        ));

        $result = $agent->invoke('work');

        self::assertSame('done', $result->text());
        self::assertSame(1, $runs);
        self::assertSame(2, $steering->calls);
        self::assertSame('Check for repeated work.', $steering->options[0]?->systemPrompt);
        self::assertInstanceOf(CachePointBlock::class, $steering->inputs[0][0]->content[1]);
        self::assertStringContainsString('"tool_use_id":"first","tool_name":"work","tool_args":{"attempt":1},"status":"pending"', $steering->inputs[0][0]->text());
        self::assertCount(1, $steering->inputs[1]);
        $secondPrompt = $steering->inputs[1][0]->text();
        self::assertStringContainsString('"status":"success"', $secondPrompt);
        self::assertStringContainsString('previous result', $secondPrompt);
        self::assertStringContainsString('"tool_use_id":"second"', $secondPrompt);
        self::assertStringContainsString('Use the result from the first attempt.', Json::encode($model->inputs[2]));
        $invocation = $result->invocationContext;
        self::assertInstanceOf(InvocationContext::class, $invocation);
        self::assertSame(3, $invocation->turnsTaken());
        self::assertSame(16, $invocation->usage()->inputTokens);
        self::assertSame(7, $invocation->usage()->outputTokens);
    }

    public function testConfiguredModelConfirmsOnceAndAppliesTheStoredDecline(): void
    {
        $runs = 0;
        $tool = new FunctionTool('work', 'Perform work.', ['type' => 'object'], static function () use (&$runs): string {
            $runs++;
            return 'executed';
        });
        $model = new AgenticScriptedModel([Events::toolUse('work', 'one', '{}'), Events::text('done')]);
        $fallback = new ScriptedModel([]);
        $steering = new ScriptedModel([
            self::decision('confirm', 'Approve this work?'),
            self::decision('proceed', 'A second judgment would proceed.'),
        ]);
        $agent = new Agent(new AgentConfig(
            $model,
            tools: [$tool],
            auxModel: $fallback,
            interventions: [new LLMSteeringHandler('Ask before proceeding.', $steering)],
        ));

        $paused = $agent->invoke('work');
        self::assertSame(StopReason::Interrupt, $paused->stopReason);
        self::assertSame('Approve this work?', $paused->interrupts[0]->reason);
        self::assertSame(0, $runs);
        self::assertSame('done', $agent->resume([$paused->interrupts[0]->id => 'no'])->text());
        self::assertSame(0, $runs);
        self::assertSame(1, $steering->calls);
        self::assertSame(0, $fallback->calls);
        self::assertStringContainsString('CONFIRMATION_FAILED', Json::encode($model->inputs[1]));
    }

    public function testCustomPromptCanDisableContextProviders(): void
    {
        $steering = new AgenticScriptedModel([self::decision('proceed', 'Allowed.')]);
        $handler = new LLMSteeringHandler(
            systemPrompt: 'Check this work.',
            model: $steering,
            promptBuilder: static function (SteeringContext $context, ToolUseBlock $tool): string {
                self::assertSame([], $context->all());
                return 'Inspect ' . $tool->toolUseId;
            },
            contextProviders: [],
        );
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::toolUse('work', 'job-1', '{}'), Events::text('done')]),
            tools: [self::tool()],
            interventions: [$handler],
        ));

        self::assertSame('done', $agent->invoke('work')->text());
        self::assertSame('Inspect job-1', $steering->inputs[0][0]->text());
    }

    public function testHandlerKeepsSeparateBoundedLedgersWhenSharedAcrossAgents(): void
    {
        $steering = new AgenticScriptedModel([self::decision('proceed', 'Allowed.')]);
        $handler = new LLMSteeringHandler(
            systemPrompt: 'Review the ledger.',
            model: $steering,
            contextProviders: [new SteeringLedgerProvider(maxEntries: 1)],
        );
        $first = new Agent(new AgentConfig(
            new ScriptedModel([
                Events::toolUse('work', 'agent-a-1', '{}'),
                Events::toolUse('work', 'agent-a-2', '{}'),
                Events::text('done'),
            ]),
            tools: [self::tool()],
            interventions: [$handler],
        ));
        $second = new Agent(new AgentConfig(
            new ScriptedModel([Events::toolUse('work', 'agent-b-1', '{}'), Events::text('done')]),
            tools: [self::tool()],
            interventions: [$handler],
        ));

        $first->invoke('work');
        $second->invoke('work');
        self::assertSame(3, $steering->calls);
        self::assertStringContainsString('"agent-a-2"', $steering->inputs[1][0]->text());
        self::assertStringNotContainsString('"agent-a-1"', $steering->inputs[1][0]->text());
        self::assertStringContainsString('"agent-b-1"', $steering->inputs[2][0]->text());
        self::assertStringNotContainsString('"agent-a-2"', $steering->inputs[2][0]->text());
    }

    /** @return list<ModelStreamEvent> */
    private static function decision(string $type, string $reason): array
    {
        return [
            ...Events::toolUse(StructuredOutputTool::NAME, 'decision', Json::encode(['type' => $type, 'reason' => $reason])),
            new ModelMetadataEvent(new Usage(7, 2), new Metrics(12.5)),
        ];
    }

    private static function tool(): FunctionTool
    {
        return new FunctionTool('work', 'Perform work.', ['type' => 'object'], static fn (): string => 'executed');
    }
}
