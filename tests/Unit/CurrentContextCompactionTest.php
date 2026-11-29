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
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\SummaryBlock;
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

        self::assertSame([], $model->summaries);
        self::assertCount(1, $model->requests);
        self::assertSame($messages[0], $context->messages[0]);
        self::assertSame($messages[2], $context->messages[2]);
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
