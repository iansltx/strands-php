<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Exceptions\MaxTokensException;
use Strands\Exceptions\ModelException;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelContentBlockStartEvent;
use Strands\Models\ModelContentBlockStopEvent;
use Strands\Models\ModelMessageStartEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Tests\Fixtures\ScriptedModel;

final class CurrentAggregationTest extends TestCase
{
    /** @return iterable<string, array{bool, string, ?string, ?string, ?string, bool}> */
    public static function independentContent(): iterable
    {
        yield 'tool and text' => [true, 'Visible', null, null, null, false];
        yield 'tool and signed reasoning' => [true, '', 'Thinking', 'sig', null, false];
        yield 'tool text and reasoning' => [true, 'Visible', 'Thinking', 'sig', null, false];
        yield 'tool and signature only' => [true, '', null, 'sig', null, false];
        yield 'tool and redacted reasoning' => [true, '', null, null, 'opaque', false];
        yield 'tool and cited text' => [true, 'Visible', null, null, null, true];
        yield 'all branches' => [true, 'Visible', 'Thinking', 'sig', 'opaque', true];
        yield 'text and reasoning without a tool' => [false, 'Visible', 'Thinking', 'sig', null, false];
        yield 'tool only has no phantom text' => [true, '', null, null, null, false];
        yield 'empty stop has no phantom text' => [false, '', null, null, null, false];
        yield 'citations without streamed text' => [true, '', null, null, null, true];
    }

    #[DataProvider('independentContent')]
    public function testOneStopIndependentlyRetainsAllAccumulatedContent(
        bool $tool,
        string $text,
        ?string $reasoning,
        ?string $signature,
        ?string $redacted,
        bool $cited,
    ): void {
        $events = [
            new ModelMessageStartEvent(Role::Assistant),
            $tool ? $this->toolStart() : new ModelContentBlockStartEvent(),
        ];
        $expected = [];
        if ($tool) {
            $events[] = new ModelContentBlockDeltaEvent(['type' => 'toolUseInputDelta', 'input' => '{"q":']);
            $events[] = new ModelContentBlockDeltaEvent(['type' => 'toolUseInputDelta', 'input' => '"value"}']);
            $expected[] = new ToolUseBlock('lookup', 'call-1', ['q' => 'value'], 'tool-signature');
        }
        if ($text !== '') {
            $events[] = new ModelContentBlockDeltaEvent(['type' => 'textDelta', 'text' => $text]);
        }
        if ($cited) {
            $events[] = new ModelContentBlockDeltaEvent(['type' => 'citationsDelta', 'citations' => [['title' => 'Source']], 'content' => []]);
            $expected[] = new CitationsBlock([['title' => 'Source']], $text === '' ? [] : [['text' => $text]]);
        } elseif ($text !== '') {
            $expected[] = new TextBlock($text);
        }
        if ($reasoning !== null || $signature !== null) {
            $events[] = new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'text' => $reasoning, 'signature' => $signature]);
            $expected[] = new ReasoningBlock($reasoning, $signature);
        }
        if ($redacted !== null) {
            $events[] = new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'redactedContent' => $redacted]);
            $expected[] = new ReasoningBlock(redactedContent: $redacted);
        }
        $events[] = new ModelContentBlockStopEvent();
        $events[] = new ModelMessageStopEvent($tool ? StopReason::ToolUse : StopReason::EndTurn);
        $stream = (new ScriptedModel([$events]))->streamAggregated([]);
        $yielded = iterator_to_array($stream, false);
        $actual = $stream->getReturn()->message->content;
        self::assertEquals($expected, $actual);
        self::assertSame($actual, array_values(array_filter($yielded, static fn(object $event): bool => $event instanceof ContentBlock)));
        self::assertSame($events, array_values(array_filter($yielded, static fn(object $event): bool => $event instanceof ModelStreamEvent)));
    }

    public function testCitationsKeepTheirExplicitContentAlongsideTheToolAndReasoning(): void
    {
        $stream = (new ScriptedModel([[
            new ModelMessageStartEvent(Role::Assistant),
            $this->toolStart(),
            new ModelContentBlockDeltaEvent(['type' => 'textDelta', 'text' => 'Generated']),
            new ModelContentBlockDeltaEvent(['type' => 'toolUseInputDelta', 'input' => '{}']),
            new ModelContentBlockDeltaEvent(['type' => 'citationsDelta', 'citations' => [['title' => 'Source']], 'content' => [['text' => 'Grounded']]]),
            new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'text' => 'Thinking', 'signature' => 'sig']),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::ToolUse),
        ]]))->streamAggregated([]);
        iterator_to_array($stream, false);
        self::assertEquals([
            new ToolUseBlock('lookup', 'call-1', [], 'tool-signature'),
            new CitationsBlock([['title' => 'Source']], [['text' => 'Grounded']]),
            new ReasoningBlock('Thinking', 'sig'),
        ], $stream->getReturn()->message->content);
    }

    public function testStoppedContentAndSignaturesDoNotLeakOrReplayOnAnotherStop(): void
    {
        $stream = (new ScriptedModel([[
            new ModelMessageStartEvent(Role::Assistant),
            $this->toolStart(),
            new ModelContentBlockDeltaEvent(['type' => 'textDelta', 'text' => 'First']),
            new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'text' => 'Thought', 'signature' => 'sig']),
            new ModelContentBlockStopEvent(),
            new ModelContentBlockStopEvent(),
            new ModelContentBlockStartEvent(),
            new ModelContentBlockDeltaEvent(['type' => 'textDelta', 'text' => 'Second']),
            new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'text' => 'Unsigned']),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::ToolUse),
        ]]))->streamAggregated([]);
        iterator_to_array($stream, false);
        self::assertEquals([
            new ToolUseBlock('lookup', 'call-1', [], 'tool-signature'),
            new TextBlock('First'),
            new ReasoningBlock('Thought', 'sig'),
            new TextBlock('Second'),
            new ReasoningBlock('Unsigned'),
        ], $stream->getReturn()->message->content);
    }

    public function testTruncatedToolInputStillPreservesIndependentContentInTheMaxTokensMessage(): void
    {
        $stream = (new ScriptedModel([[
            new ModelMessageStartEvent(Role::Assistant),
            $this->toolStart(),
            new ModelContentBlockDeltaEvent(['type' => 'textDelta', 'text' => 'Partial answer']),
            new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'text' => 'Partial thought']),
            new ModelContentBlockDeltaEvent(['type' => 'toolUseInputDelta', 'input' => '{"q":']),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::MaxTokens),
        ]]))->streamAggregated([]);
        try {
            iterator_to_array($stream, false);
            self::fail('A token cutoff must still raise MaxTokensException.');
        } catch (MaxTokensException $error) {
            self::assertEquals([
                new TextBlock('Partial answer'), new ReasoningBlock('Partial thought'),
            ], $error->modelMessage->content);
        }
    }

    public function testMalformedToolInputOnANormalStopStillRaisesInsteadOfHidingTheError(): void
    {
        $stream = (new ScriptedModel([[
            new ModelMessageStartEvent(Role::Assistant),
            $this->toolStart(),
            new ModelContentBlockDeltaEvent(['type' => 'textDelta', 'text' => 'Visible']),
            new ModelContentBlockDeltaEvent(['type' => 'toolUseInputDelta', 'input' => '{"q":']),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::ToolUse),
        ]]))->streamAggregated([]);
        $this->expectException(ModelException::class);
        $this->expectExceptionMessage('Unable to parse tool use JSON');
        iterator_to_array($stream, false);
    }

    private function toolStart(): ModelContentBlockStartEvent
    {
        return new ModelContentBlockStartEvent([
            'type' => 'toolUseStart', 'name' => 'lookup', 'toolUseId' => 'call-1', 'reasoningSignature' => 'tool-signature',
        ]);
    }
}
