<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\BackgroundTasks\BackgroundTasksConfig;
use Strands\ContextManager\ContextManager;
use Strands\ContextManager\Offload;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\TruncateConfig;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolReferenceBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\ContextCompactionModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolSpec;

final class CurrentDeferredContextTest extends TestCase
{
    public function testNativeToolLoadingStaysInTheForegroundAndKeepsTheFullSpec(): void
    {
        $model = new AgenticScriptedModel([
            Events::toolUse('load_tools', 'load', '{"names":["lookup","lookup"]}'),
            Events::text('ready'),
        ]);
        $model->updateConfig(['modelInfo' => ['capabilities' => ['deferredToolLoading' => 'native']]]);
        $lookup = self::lookup(static fn (): string => 'found');
        $agent = new Agent(new AgentConfig(
            $model,
            tools: [$lookup, FunctionTool::fromCallable(static fn (): string => 'ok', 'ping')],
            contextManager: new ContextManager([Offload::defer('toolSpecs')]),
            backgroundTasks: new BackgroundTasksConfig(manageToolName: 'custom_manage', always: ['*']),
        ));
        try {
            self::assertSame('ready', $agent->invoke('load the catalogue')->text());

            self::assertSame(['lookup'], $model->options[0]->deferredTools ?? []);
            self::assertSame(['lookup', 'ping', 'retrieve_context', 'load_tools', 'custom_manage'], array_column($model->options[0]->toolSpecs ?? [], 'name'));
            $sent = array_column($model->options[0]->toolSpecs ?? [], null, 'name');
            self::assertArrayHasKey('id', $sent['lookup']->inputSchema['properties']);
            $result = self::toolResultIn($model->inputs[1], 'load');
            self::assertSame('success', $result->status);
            self::assertEquals([new ToolReferenceBlock('lookup')], $result->content);
            self::assertSame([], $agent->backgroundTaskManager()?->list());
        } finally {
            $agent->shutdown();
        }
    }

    public function testUnloadedToolReturnsItsSchemaAndOnlyTheRetryExecutes(): void
    {
        $calls = 0;
        $lookup = self::lookup(static function (array $input) use (&$calls): string {
            $calls++;
            return 'found ' . $input['id'];
        });
        $model = new AgenticScriptedModel([
            Events::toolUse('lookup', 'too-early', '{}'),
            Events::toolUse('lookup', 'retry', '{"id":"a1"}'),
            Events::text('done'),
        ]);
        $manager = new ContextManager([
            Offload::truncate(OffloadTarget::ToolResultErrors, new TruncateConfig(1))->when(threshold: 2),
            Offload::defer(['lookup']),
        ], stash: false);
        $agent = new Agent(new AgentConfig($model, tools: [$lookup], contextManager: $manager));

        self::assertSame('done', $agent->invoke('find the record')->text());

        self::assertSame(1, $calls);
        $sent = array_column($model->options[0]->toolSpecs ?? [], null, 'name');
        self::assertSame(['type' => 'object'], $sent['lookup']->inputSchema);
        self::assertStringContainsString('Call load_tools', $sent['lookup']->description);
        $premature = self::toolResultIn($agent->messages(), 'too-early');
        self::assertSame('error', $premature->status);
        self::assertInstanceOf(ToolReferenceBlock::class, $premature->content[1]);
        self::assertStringContainsString('lookup parameters:', self::toolResultIn($model->inputs[1], 'too-early')->content[1]->toArray()['text']);
        self::assertSame('success', self::toolResultIn($agent->messages(), 'retry')->status);
    }

    public function testConditionsAndInvocationToolOverridesApplyPerModelCall(): void
    {
        $lookup = self::lookup(static fn (): string => 'found');
        $model = new AgenticScriptedModel([Events::text('done')], contextWindowLimit: 1_000);
        $strategy = Offload::defer(['!keep'])->when(toolCount: 99, schemaTokens: '1%');
        $keep = new FunctionTool('keep', 'Preserve.', $lookup->spec()->inputSchema, static fn (): string => 'ok');
        $agent = new Agent(new AgentConfig($model, tools: [$lookup, $keep], contextManager: new ContextManager([$strategy])));

        $agent->invoke('normal');
        self::assertSame(['lookup'], $model->options[0]->deferredTools ?? []);
        $agent->invoke('explicit tools', new InvokeOptions(tools: [$lookup]));
        self::assertSame([], $model->options[1]->deferredTools ?? []);
        self::assertSame(['lookup'], array_column($model->options[1]->toolSpecs ?? [], 'name'));
        $model->updateConfig(['modelInfo' => ['capabilities' => ['deferredToolLoading' => 'unsupported']]]);
        $agent->invoke('unsupported');
        self::assertSame([], $model->options[2]->deferredTools ?? []);
        self::assertSame(['lookup', 'keep', 'retrieve_context'], array_column($model->options[2]->toolSpecs ?? [], 'name'));
    }

    public function testCompactionReplaysTheToolsAndDeferredNamesFromTheLastCall(): void
    {
        $model = new ContextCompactionModel(new SummaryBlock('native', 'anthropic', 'signature'));
        $model->updateConfig(['modelInfo' => ['capabilities' => ['serverSideSummary' => true, 'deferredToolLoading' => 'native']]]);
        $agent = new Agent(new AgentConfig(
            $model,
            tools: [self::lookup(static fn (): string => 'found')],
            contextManager: new ContextManager([
                Offload::defer(),
                Offload::summarize(OffloadTarget::Any)->when(utilization: 0.0),
            ]),
        ));
        $agent->invoke('opening');
        $agent->invoke('continuation');

        self::assertCount(1, $model->summaries);
        [, $options] = $model->summaries[0];
        self::assertSame(['lookup'], $options->deferredTools ?? []);
        self::assertSame(['lookup', 'retrieve_context', 'load_tools'], array_column($options->toolSpecs ?? [], 'name'));
    }

    public function testProjectedInputCountsStructuredSystemPromptAndStubs(): void
    {
        $lookup = self::lookup(static fn (): string => 'found', str_repeat('description ', 80));
        $model = new AgenticScriptedModel([Events::text('done')]);
        $user = Message::user('prompt');
        $system = [new TextBlock(str_repeat('rule ', 20))];
        $agent = new Agent(new AgentConfig(
            $model,
            tools: [$lookup],
            systemPrompt: $system,
            contextManager: new ContextManager([Offload::defer()]),
        ));
        $projected = null;
        $agent->addHook(BeforeModelCallEvent::class, static function (object $event) use (&$projected): void {
            self::assertInstanceOf(BeforeModelCallEvent::class, $event);
            $projected = $event->projectedInputTokens;
        });

        $agent->invoke('prompt');

        $actual = $model->options[0]->toolSpecs ?? [];
        self::assertSame($model->countTokens([$user], new StreamOptions(systemPrompt: $system, toolSpecs: $actual)), $projected);
        self::assertGreaterThan($model->countTokens([$user], new StreamOptions(toolSpecs: $actual)), $projected);
        self::assertLessThan($model->countTokens([$user], new StreamOptions(
            systemPrompt: $system,
            toolSpecs: $agent->toolRegistry()->specs(),
        )), $projected);
        self::assertSame(['lookup', 'retrieve_context', 'load_tools'], array_map(static fn (ToolSpec $spec): string => $spec->name, $actual));
    }

    /** @param callable(array<string, mixed>): string $callback */
    private static function lookup(callable $callback, string $description = 'Record identifier.'): FunctionTool
    {
        return new FunctionTool('lookup', 'Find a record.', [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'string', 'description' => $description]],
            'required' => ['id'],
        ], $callback);
    }

    /** @param list<Message> $messages */
    private static function toolResultIn(array $messages, string $id): ToolResultBlock
    {
        foreach ($messages as $message) {
            if ($message->role !== Role::User) {
                continue;
            }
            foreach ($message->content as $item) {
                if ($item instanceof ToolResultBlock && $item->toolUseId === $id) {
                    return $item;
                }
            }
        }
        self::fail('Missing tool result for ' . $id);
    }
}
