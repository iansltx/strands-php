<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Exceptions\MaxTokensException;
use Strands\Messages\CitationsBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelContentBlockStartEvent;
use Strands\Models\ModelContentBlockStopEvent;
use Strands\Models\ModelMessageStartEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\ModelRedactionEvent;
use Strands\Models\StreamOptions;
use Strands\Models\Usage;
use Strands\Tools\ToolSpec;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class ModelAggregationTest extends TestCase
{
    public function testAggregatesTextAndMetadata(): void
    {
        $model = new ScriptedModel([Events::text('hello')]);
        $stream = $model->streamAggregated([Message::user('hi')]);
        $yielded = iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertNotEmpty($yielded);
        self::assertSame('hello', $result->message->text());
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame(5, $result->metadata?->usage?->totalTokens());
        self::assertSame(1, $model->calls);
    }

    public function testAggregatesToolUseJson(): void
    {
        $model = new ScriptedModel([Events::toolUse('calc', 't1', '{"a":2,"b":3}')]);
        $stream = $model->streamAggregated([Message::user('add')]);
        iterator_to_array($stream, false);
        $result = $stream->getReturn();
        $toolUse = $result->message->toolUses()[0];

        self::assertSame(StopReason::ToolUse, $result->stopReason);
        self::assertSame('calc', $toolUse->name);
        self::assertSame(['a' => 2, 'b' => 3], $toolUse->input);
    }

    public function testMessageStopCompletesAnAssistantTurnWithoutAStartEvent(): void
    {
        $empty = new ScriptedModel([[new ModelMessageStopEvent(StopReason::EndTurn), new ModelMetadataEvent(new Usage(7, 1))]]);
        $stream = $empty->streamAggregated([Message::user('hi')]);
        iterator_to_array($stream, false);
        self::assertSame(Role::Assistant, $stream->getReturn()->message->role);
        self::assertSame([], $stream->getReturn()->message->content);
        self::assertSame(8, $stream->getReturn()->metadata?->usage?->totalTokens());

        $tool = new ScriptedModel([[...array_slice(Events::text('Checking'), 1, 3), ...array_slice(Events::toolUse('lookup', 't1', '{"key":1}'), 1)]]);
        $stream = $tool->streamAggregated([Message::user('hi')]);
        iterator_to_array($stream, false);
        self::assertSame(Role::Assistant, $stream->getReturn()->message->role);
        self::assertSame('Checking', $stream->getReturn()->message->text());
        self::assertSame(StopReason::ToolUse, $stream->getReturn()->stopReason);
        self::assertSame(['key' => 1], $stream->getReturn()->message->toolUses()[0]->input);
    }

    public function testOutputRedactionReplacesMessage(): void
    {
        $events = Events::text('unsafe');
        $events[] = new ModelRedactionEvent(outputRedaction: ['replaceContent' => '[redacted]']);
        $model = new ScriptedModel([$events]);
        $stream = $model->streamAggregated([Message::user('hi')]);
        iterator_to_array($stream, false);

        self::assertSame('[redacted]', $stream->getReturn()->message->text());
    }

    public function testMaxTokensThrowsWithPartialMessage(): void
    {
        $model = new ScriptedModel([Events::text('partial', StopReason::MaxTokens)]);
        $stream = $model->streamAggregated([Message::user('hi')]);

        $this->expectException(MaxTokensException::class);
        iterator_to_array($stream, false);
    }

    public function testAggregatesCitationsOntoTheGeneratedText(): void
    {
        $model = new ScriptedModel([[
            new ModelMessageStartEvent(Role::Assistant),
            new ModelContentBlockStartEvent(),
            new ModelContentBlockDeltaEvent(["type" => "textDelta", "text" => "cited"]),
            new ModelContentBlockDeltaEvent([
                "type" => "citationsDelta",
                "citations" => [[
                    "title" => "Notes",
                    "location" => [
                        "documentChar" => [
                            "documentIndex" => 0,
                            "start" => 1,
                            "end" => 4,
                        ],
                    ],
                ]],
                "content" => [["text" => "grounded"]],
            ]),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::EndTurn),
        ]]);
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        $block = $stream->getReturn()->message->content[0];

        self::assertInstanceOf(CitationsBlock::class, $block);
        self::assertSame("grounded", $stream->getReturn()->message->text());
        self::assertSame([["text" => "grounded"]], $block->content);
        self::assertSame("Notes", $block->citations[0]["title"]);
    }

    public function testCitationsWithoutTheirOwnTextUseTheStreamedText(): void
    {
        $model = new ScriptedModel([[
            new ModelMessageStartEvent(Role::Assistant),
            new ModelContentBlockStartEvent(),
            new ModelContentBlockDeltaEvent(["type" => "textDelta", "text" => "cited"]),
            new ModelContentBlockDeltaEvent([
                "type" => "citationsDelta",
                "citations" => [["title" => "Notes"]],
                "content" => [],
            ]),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::EndTurn),
        ]]);
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        $block = $stream->getReturn()->message->content[0];

        self::assertInstanceOf(CitationsBlock::class, $block);
        self::assertSame([["text" => "cited"]], $block->content);
        self::assertSame("cited", $stream->getReturn()->message->text());
    }

    public function testCountTokensIncludesCitationText(): void
    {
        $model = new ScriptedModel([Events::text("ok")]);
        $count = $model->countTokens([
            Message::assistant(new CitationsBlock(
                [["title" => "Notes"]],
                [["text" => "12345678"]],
            )),
        ]);

        self::assertSame(2, $count);
    }

    public function testCountTokensUsesPromptMessagesAndTools(): void
    {
        $model = new ScriptedModel([Events::text('ok')]);
        $count = $model->countTokens(
            [Message::user([new TextBlock('12345678')])],
            new StreamOptions(systemPrompt: '1234', toolSpecs: [new ToolSpec('x', 'desc')]),
        );

        self::assertGreaterThan(3, $count);
    }

    public function testInvalidToolUseJsonIsModelException(): void
    {
        $model = new ScriptedModel([[
            new ModelMessageStartEvent(\Strands\Messages\Role::Assistant),
            new ModelContentBlockStartEvent(['type' => 'toolUseStart', 'name' => 'calc', 'toolUseId' => 't1']),
            new ModelContentBlockDeltaEvent(['type' => 'toolUseInputDelta', 'input' => '{bad']),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::ToolUse),
        ]]);
        $stream = $model->streamAggregated([Message::user('hi')]);

        $this->expectException(\Strands\Exceptions\ModelException::class);
        iterator_to_array($stream, false);
    }
}
