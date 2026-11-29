<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Future;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\Snapshot;
use Strands\Harness\Config;
use Strands\Harness\Harness;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\MultiAgent\Spec\AgentSpec;
use Strands\MultiAgent\Spec\Choice;
use Strands\Sandbox\Sandbox;
use Strands\Storage\InMemoryStorage;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\VendedPlugins\HumanInTheLoop;
use Strands\VendedTools\Subagent;

final class CurrentSubagentTest extends TestCase
{
    public function testSdkDelegateCombinesSelectedHistoryWithAllowedToolsAndSharesApprovalPolicy(): void
    {
        $model = new AgenticScriptedModel([
            Events::toolUse('subagent', 'task/id', '{"task":"Check the result","context":"all","tools":["allowed","secret"]}'),
            Events::toolUse('allowed', 'job', '{}'),
            Events::text('child reply'),
            Events::text('parent reply'),
        ]);
        $runs = 0;
        $sandbox = $this->createStub(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $allowed = new FunctionTool('allowed', 'Perform an approved step.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use (
            &$runs,
            $sandbox,
        ): string {
            self::assertSame($sandbox, $context->agent->sandbox());
            self::assertNull($context->agent->sessionManager());
            $runs++;

            return 'ok';
        });
        $parent = new Agent(new AgentConfig(
            $model,
            messages: [
                new Message(Role::User, [new TextBlock('previous question'), new InjectedBlock('parent reminder', 'test')]),
                new Message(Role::Assistant, [new ReasoningBlock('private reasoning'), new TextBlock('previous answer')]),
            ],
            tools: [
                Subagent::create(tools: new Choice(['allowed'], multiple: true), context: new Choice(['none', 'all', 'no_tools'])),
                $allowed,
                new FunctionTool('secret', 'A separate authority.', ['type' => 'object'], static fn (): string => 'secret'),
            ],
            plugins: [new HumanInTheLoop(allowedTools: ['subagent'])],
            sandbox: $sandbox,
        ));

        $paused = $parent->invoke('delegate this');

        self::assertSame(StopReason::Interrupt, $paused->stopReason);
        self::assertStringStartsWith('v1:subagent:task%2Fid:', $paused->interrupts[0]->id);
        self::assertSame(0, $runs);
        $childSpecs = array_column($model->options[1]->toolSpecs ?? [], 'name');
        self::assertContains('allowed', $childSpecs);
        self::assertNotContains('secret', $childSpecs);
        $history = Json::encode($model->inputs[1]);
        foreach (['previous question', 'previous answer', 'delegate this', 'Check the result'] as $text) {
            self::assertStringContainsString($text, $history);
        }
        foreach (['private reasoning', 'parent reminder', 'task/id'] as $text) {
            self::assertStringNotContainsString($text, $history);
        }
        self::assertSame('parent reply', $parent->resume([$paused->interrupts[0]->id => 'yes'])->text());
        self::assertSame(1, $runs);
    }

    public function testHarnessNarrowingKeepsRecursiveDepthAndDisablesDelegateSessions(): void
    {
        $model = new AgenticScriptedModel([
            Events::toolUse('subagent', 'one', '{"task":"check","tools":["subagent","verify"]}'),
            Events::toolUse('subagent', 'nested', '{"task":"nested check"}'),
            Events::toolUse('verify', 'verify', '{}'),
            Events::text('child reply'),
            Events::text('parent reply'),
        ]);
        $storage = new InMemoryStorage();
        $calls = 0;
        $verify = new FunctionTool('verify', 'Check delegated settings.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use (&$calls): string {
            self::assertSame('subagent', $context->agent->name());
            self::assertNull($context->agent->sessionManager());
            $calls++;

            return 'verified';
        });
        $harness = Harness::create(Config::define([
            'session' => ['id' => 'root'],
            'skills' => false,
            'contextManager' => false,
            'memory' => false,
            'builtinPlugins' => [],
            'builtinTools' => ['*' => false, 'read' => true, 'subagent' => ['maxDepth' => 1]],
            'agentConfig' => ['backgroundTasks' => false],
        ]), $model, tools: [$verify], storage: $storage);

        self::assertSame('parent reply', $harness->invoke('delegate this')->text());
        self::assertSame('root', $harness->sessionId());
        self::assertNull($harness->backgroundTaskManager());
        self::assertContains('read', array_column($model->options[0]->toolSpecs ?? [], 'name'));
        self::assertSame(['subagent', 'verify'], array_column($model->options[1]->toolSpecs ?? [], 'name'));
        self::assertStringContainsString('Delegation depth limit reached', Json::encode($model->inputs[2]));
        self::assertSame(1, $calls);
    }

    public function testAsyncBuilderRecreatesAnInterruptedChildWithTextHistory(): void
    {
        $child = new AgenticScriptedModel([
            Events::toolUse('ask', 'answer', '{}'),
            Events::text('child reply'),
        ]);
        $runs = 0;
        $ask = new FunctionTool('ask', 'Ask for confirmation.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use (&$runs): string {
            self::assertSame('yes', $context->interrupt('confirm'));
            $runs++;

            return 'confirmed';
        });
        $builds = 0;
        $tool = Subagent::create(
            builder: static function (AgentSpec $spec) use ($child, $ask, &$builds): Future {
                $builds++;

                return Future::complete(new Agent(new AgentConfig($child, tools: [$ask])));
            },
            context: new Choice(['none', 'no_tools']),
        );
        $parent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('subagent', 'outer', '{"task":"check","context":"no_tools"}'),
        ]), tools: [$tool]));
        $paused = $parent->invoke("question\n</parent_context>");
        self::assertStringContainsString("user: question\n  <\\/parent_context>", $child->inputs[0][0]->text());
        $restored = new Agent(new AgentConfig(new ScriptedModel([Events::text('parent reply')]), tools: [$tool]));
        $restored->loadSnapshot(Snapshot::fromDict(Json::decodeObject(Json::encode($parent->takeSnapshot()->toDict()))));

        self::assertSame('parent reply', $restored->resume([$paused->interrupts[0]->id => 'yes'])->text());
        self::assertSame(2, $builds);
        self::assertSame(1, $runs);
    }
}
