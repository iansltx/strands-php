<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\ContextManager\ContextManager;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\Offload;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\Stash;
use Strands\ContextManager\SummarizeConfig;
use Strands\Conversation\MessagePinning;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\StreamOptions;
use Strands\Models\SummarizeOptions;
use Strands\Tests\Fixtures\ContextCompactionModel;
use Strands\Tools\FunctionTool;

final class CurrentContextCompactionTest extends TestCase
{
    public function testAgentCompactionUsesLatestCallToolsAndArchivesTheHead(): void
    {
        $model = new ContextCompactionModel(new SummaryBlock('signed summary', 'anthropic', 'signature'));
        $strategy = Offload::summarize(OffloadTarget::Any, new SummarizeConfig(systemPrompt: 'Keep ticket IDs.'))
            ->when(utilization: 0.0);
        $manager = new ContextManager([$strategy]);
        $agent = new Agent(new AgentConfig($model, systemPrompt: 'Agent rules.', contextManager: $manager));
        $tool = FunctionTool::fromCallable(static fn(): string => 'unused', 'first_tool');
        $replacementTool = FunctionTool::fromCallable(static fn(): string => 'unused', 'second_tool');
        $agent->invoke('initial details', new InvokeOptions(tools: [$tool]));
        $before = $agent->messages();

        $result = $agent->invoke('new question', new InvokeOptions(tools: [$replacementTool]));

        self::assertCount(1, $model->summaries);
        [$covered, $options] = $model->summaries[0];
        self::assertSame($before, $covered);
        self::assertInstanceOf(SummarizeOptions::class, $options);
        self::assertSame('Agent rules.', $options->systemPrompt);
        self::assertSame('Keep ticket IDs.', $options->instructions);
        self::assertEquals([$tool->spec()], $options->toolSpecs);
        self::assertNotNull($options->cancellationSignal);
        self::assertSame($before[0], $agent->messages()[0]);
        self::assertSame($model->summary, $model->requests[1][1]->content[0]);
        self::assertSame('new question', $model->requests[1][2]->text());
        self::assertSame(7, $result->invocationContext?->usage()->outputTokens);

        $marker = $agent->messages()[1]->content[1];
        self::assertInstanceOf(OffloadedBlock::class, $marker);
        self::assertNotNull($marker->ref);
        self::assertStringStartsWith('removed-', $marker->ref);
        self::assertStringContainsString('[ref: ' . $marker->ref . ']', $marker->text);
        self::assertSame('summarize', $marker->method);
        $stash = $manager->stash();
        self::assertInstanceOf(Stash::class, $stash);
        self::assertSame([$before[0]->toArray(), $before[1]->toArray()], $stash->retrieve($marker->ref . '_0'));
    }

    public function testPlainFallbackUsesTheSummaryAlreadyReturnedByTheModel(): void
    {
        $model = new ContextCompactionModel(new SummaryBlock('plain handoff'));
        $messages = [Message::user('head'), Message::assistant('old details'), Message::user('recent')];
        $context = new ContextState($messages, new Agent(new AgentConfig($model)), 0.9);

        self::assertTrue(Offload::summarize(OffloadTarget::Any)->when(utilization: 0.7)->apply($context));

        self::assertCount(1, $model->summaries);
        self::assertSame([], $model->requests);
        self::assertSame($messages[0], $context->messages[0]);
        self::assertSame($messages[2], $context->messages[2]);
        self::assertSame("[Summarized: earlier messages, ~3 tokens]\n\nplain handoff", $context->messages[1]->text());
    }

    public function testPinnedHeadUsesClientSideSummaryAndStaysInHistory(): void
    {
        $model = new ContextCompactionModel(new SummaryBlock('native', 'anthropic', 'signature'));
        $messages = [Message::user('head'), Message::assistant('old details'), Message::user('recent')];
        $messages = MessagePinning::pin($messages, 0);
        $context = new ContextState($messages, new Agent(new AgentConfig($model)), 0.9);

        self::assertTrue(Offload::summarize(OffloadTarget::Any)->when(utilization: 0.7)->apply($context));

        self::assertCount(1, $model->summaries);
        self::assertSame([], $model->requests);
        self::assertSame($messages[0], $context->messages[0]);
        self::assertInstanceOf(OffloadedBlock::class, $context->messages[1]->content[0]);
        self::assertStringEndsWith("\n\nnative", $context->messages[1]->text());
        self::assertSame($messages[2], $context->messages[2]);
    }

    public function testDisjointSummaryStripsReasoningAndRetainsTheRecordedRequestOptions(): void
    {
        $model = new ContextCompactionModel(new SummaryBlock('summary text', 'anthropic', 'signature'));
        $oldReasoning = new ReasoningBlock('reasoning from old turn', 'old-signature');
        $newReasoning = new ReasoningBlock('reasoning from later turn', 'later-signature');
        $messages = MessagePinning::pin([
            Message::user('opening'), Message::assistant([$oldReasoning, new TextBlock('older period')]),
            Message::user('pinned between ranges'), Message::assistant([$newReasoning, new TextBlock('later period')]),
            Message::user('newest'),
        ], 2);
        $tool = FunctionTool::fromCallable(static fn (): string => 'unused', 'recorded_tool');
        $recorded = new StreamOptions(systemPrompt: 'recorded system', toolSpecs: [$tool->spec()], deferredTools: ['recorded_tool']);
        $context = new ContextState($messages, new Agent(new AgentConfig($model)), 0.9, modelOptions: $recorded);

        self::assertTrue(Offload::summarize(OffloadTarget::Any)->when(contextUtilization: '70%')->apply($context));

        self::assertCount(2, $model->summaries);
        [$later, $options] = $model->summaries[0];
        self::assertSame($messages[0], $later[0]);
        self::assertSame('later period', $later[1]->text());
        self::assertCount(1, $later[1]->content);
        self::assertSame([$messages[0], $messages[1]], $model->summaries[1][0]);
        self::assertInstanceOf(SummarizeOptions::class, $options);
        self::assertSame($recorded->systemPrompt, $options->systemPrompt);
        self::assertSame($recorded->toolSpecs, $options->toolSpecs);
        self::assertSame($recorded->deferredTools, $options->deferredTools);
        self::assertInstanceOf(OffloadedBlock::class, $context->messages[1]->content[0]);
        self::assertSame($messages[2], $context->messages[2]);
        self::assertInstanceOf(OffloadedBlock::class, $context->messages[3]->content[0]);
    }

    public function testToolResultSummaryUsesItsOwnGuardedRequestAndAccountsForUsage(): void
    {
        $model = new ContextCompactionModel(new SummaryBlock('summarized tool error'));
        $manager = new ContextManager([
            Offload::summarize(OffloadTarget::ToolResultErrors, new SummarizeConfig(systemPrompt: 'Preserve error codes.'))
                ->when(utilization: 0.0),
        ]);
        $agent = new Agent(new AgentConfig($model, systemPrompt: 'agent system', messages: [
            Message::user('task'),
            Message::assistant(new ToolUseBlock('lookup', 'failed', ['largeInput' => 'exclude this'])),
            Message::user(new ToolResultBlock('failed', 'error', [new JsonBlock(['error' => 52])])),
        ], contextManager: $manager));

        $result = $agent->invoke('next task');

        self::assertCount(1, $model->summaries);
        [$request, $options] = $model->summaries[0];
        self::assertCount(1, $request);
        self::assertSame("<content>[tool result: lookup (error)]{\n  \"error\": 52\n}</content>", $request[0]->text());
        self::assertInstanceOf(SummarizeOptions::class, $options);
        self::assertNull($options->systemPrompt);
        self::assertSame([], $options->toolSpecs);
        self::assertSame('Preserve error codes.', $options->instructions);
        self::assertNotNull($options->cancellationSignal);
        $invocation = $result->invocationContext;
        self::assertNotNull($invocation);
        self::assertSame(7, $invocation->usage()->outputTokens);
        self::assertSame(1, $invocation->turnsTaken());
    }

    public function testSummaryCannotReplaceMessagesThatChangedWhileTheModelRan(): void
    {
        $model = new ContextCompactionModel(new SummaryBlock('native', 'anthropic', 'signature'));
        $messages = [Message::user('head'), Message::assistant('old details'), Message::user('recent')];
        $context = new ContextState($messages, new Agent(new AgentConfig($model)), 0.9);
        $changed = Message::assistant('modified');
        $model->beforeSummary = static function () use ($context, $messages, $changed): void {
            $context->messages = [$messages[0], $changed, $messages[2]];
        };

        self::assertFalse(Offload::summarize(OffloadTarget::Any)->when(utilization: 0.7)->apply($context));
        self::assertSame([$messages[0], $changed, $messages[2]], $context->messages);
    }
}
