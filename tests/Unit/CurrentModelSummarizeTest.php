<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\CancellationToken;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Messages\SummaryBlock;
use Strands\Models\SummarizeOptions;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\ToolSpec;

final class CurrentModelSummarizeTest extends TestCase
{
    public function testBaseSummarizerReplaysTheRequestAndReturnsPartialTextAtTheOutputLimit(): void
    {
        $model = new AgenticScriptedModel([Events::text(' Cut-off handoff. ', StopReason::MaxTokens)]);
        $messages = [Message::assistant('Early reply.'), Message::user('Latest request.')];
        $spec = new ToolSpec('lookup', 'Look up an item.', ['type' => 'object']);
        $result = $model->summarize($messages, new SummarizeOptions(
            systemPrompt: 'Original system prompt.',
            toolSpecs: [$spec],
            instructions: 'Preserve the identifier.',
        ));

        self::assertSame('Cut-off handoff.', $result->content[0]->text);
        self::assertNull($result->content[0]->provider);
        self::assertSame(5, $result->usage?->totalTokens());
        self::assertSame('Latest request.', $messages[1]->text());
        self::assertSame($messages[0], $model->inputs[0][0]);
        self::assertCount(2, $model->inputs[0]);
        self::assertStringStartsWith('Latest request.', $model->inputs[0][1]->text());
        self::assertStringContainsString('Preserve the identifier.', $model->inputs[0][1]->text());
        $options = $model->options[0];
        self::assertInstanceOf(StreamOptions::class, $options);
        self::assertSame('Original system prompt.', $options->systemPrompt);
        self::assertSame([$spec], $options->toolSpecs);
    }

    public function testCancelledAndIncompleteCallsReturnNoSummary(): void
    {
        $model = new AgenticScriptedModel([Events::text('blocked', StopReason::ContentFiltered)]);
        $cancellation = new CancellationToken();
        $cancellation->cancel();
        self::assertSame([], $model->summarize([Message::user('input')], new SummarizeOptions(cancellationSignal: $cancellation))->content);
        self::assertSame(0, $model->calls);

        $result = $model->summarize([Message::user('input')]);
        self::assertSame([], $result->content);
        self::assertSame(5, $result->usage?->totalTokens());
        self::assertSame(1, $model->calls);
    }

    public function testSignedSummaryRoundTripsAndOtherModelsReceiveItsText(): void
    {
        $summary = new SummaryBlock('Earlier context.', 'anthropic', 'signed');
        self::assertEquals($summary, ContentBlockFactory::fromArray($summary->toArray()));
        $history = Message::assistant($summary);
        self::assertSame('Earlier context.', Message::fromArray($history->toArray())->text());

        $model = new AgenticScriptedModel([Events::text('new summary')]);
        $model->summarize([$history]);
        self::assertSame(['text' => 'Earlier context.'], $model->inputs[0][0]->content[0]->toArray());
        self::assertSame($summary, $history->content[0]);
    }
}
