<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Conversation\MessagePinning;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Conversation\SummarizingConversationManager;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;

final class UpstreamConversationPinningTest extends TestCase
{
    public function testSlidingWindowKeepsThePinnedPrefixAndItsToolPartner(): void
    {
        $manager = new SlidingWindowConversationManager(windowSize: 2, pinFirst: 1);
        $toolUse = Message::assistant(new ToolUseBlock("lookup", "tool-1", []));
        $toolResult = Message::user(new ToolResultBlock(
            toolUseId: "tool-1",
            status: "success",
            content: [new TextBlock("lookup result")],
        ));
        $prepared = $manager->prepareMessages([
            Message::user("keep me"),
            $toolUse,
            $toolResult,
            Message::assistant("done"),
            Message::user("latest"),
        ]);

        self::assertSame("keep me", $prepared[0]->text());
        self::assertTrue(MessagePinning::hasPinnedFlag($prepared[0]));
        self::assertSame("done", $prepared[count($prepared) - 2]->text());
        self::assertSame("latest", $prepared[count($prepared) - 1]->text());

        $pinnedResult = MessagePinning::pin([$toolUse, $toolResult], 1);
        $partnerWindow = new SlidingWindowConversationManager(2);
        $reduced = $partnerWindow->reduceContext([
            Message::user("old"),
            $pinnedResult[0],
            $pinnedResult[1],
            Message::assistant("middle"),
            Message::user("latest"),
        ]);

        self::assertSame("tool-1", $reduced[0]->toolUses()[0]->toolUseId);
        self::assertTrue(MessagePinning::isPinned($reduced, 0));
        $resultBlock = $reduced[1]->content[0] ?? null;
        self::assertInstanceOf(ToolResultBlock::class, $resultBlock);
        self::assertSame("lookup result", $resultBlock->content[0]->text ?? null);
        self::assertSame("middle", $reduced[2]->text());
        self::assertSame("latest", $reduced[3]->text());
    }

    public function testPinnedToolResultsAreNotTruncatedAndAFullPinStopsReduction(): void
    {
        $longResult = str_repeat("a", 500);
        $pinned = MessagePinning::pin([
            Message::user(new ToolResultBlock(
                toolUseId: "tool-1",
                status: "success",
                content: [new TextBlock($longResult)],
            )),
            Message::user(new ToolResultBlock(
                toolUseId: "tool-2",
                status: "success",
                content: [new TextBlock($longResult)],
            )),
        ], 0);
        $manager = new SlidingWindowConversationManager(2);
        $reduced = $manager->reduceContext(
            $pinned,
            new \RuntimeException("context overflow"),
        );

        $first = $reduced[0]->content[0] ?? null;
        $second = $reduced[1]->content[0] ?? null;
        self::assertInstanceOf(ToolResultBlock::class, $first);
        self::assertInstanceOf(ToolResultBlock::class, $second);
        self::assertSame($longResult, $first->content[0]->text ?? null);
        $truncated = $second->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $truncated);
        self::assertStringContainsString("[truncated:", $truncated->text);

        $blocked = new SlidingWindowConversationManager(windowSize: 1, pinFirst: 3);
        $messages = [
            Message::user("one"),
            Message::user("two"),
            Message::user("three"),
        ];
        try {
            $blocked->reduceContext($messages, new \RuntimeException("overflow"));
            self::fail("A fully pinned window should stop reduction.");
        } catch (\RuntimeException $exception) {
            self::assertSame("Unable to trim conversation context.", $exception->getMessage());
        }
        try {
            $blocked->reduceContext($messages, new \RuntimeException("overflow"));
            self::fail("A second reduction should still stop.");
        } catch (\RuntimeException $exception) {
            self::assertSame("Unable to trim conversation context.", $exception->getMessage());
        }
        self::assertSame(0, $blocked->removedMessageCount());
    }

    public function testSummarizingKeepsPinnedMessagesOutOfTheSummary(): void
    {
        $manager = new SummarizingConversationManager(windowSize: 2, pinFirst: 1);
        $prepared = $manager->prepareMessages([
            Message::user("keep me"),
            Message::assistant("summarize me"),
            Message::user("three"),
            Message::assistant("four"),
        ]);

        self::assertSame("keep me", $prepared[0]->text());
        self::assertTrue(MessagePinning::hasPinnedFlag($prepared[0]));
        self::assertStringContainsString("summarize me", $prepared[1]->text());
        self::assertStringNotContainsString("keep me", $prepared[1]->text());
        self::assertSame("three", $prepared[2]->text());
        self::assertSame("four", $prepared[3]->text());

        $blocked = new SummarizingConversationManager(windowSize: 2, pinFirst: 4);
        try {
            $blocked->reduceContext([
                Message::user("one"),
                Message::assistant("two"),
                Message::user("three"),
                Message::assistant("four"),
            ], new \RuntimeException("overflow"));
            self::fail("Summarizing a fully pinned range should stop.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                "Unable to summarize conversation context.",
                $exception->getMessage(),
            );
            $previous = $exception->getPrevious();
            self::assertInstanceOf(\RuntimeException::class, $previous);
            self::assertStringContainsString(
                "all messages in the summarize range are pinned",
                $previous->getMessage(),
            );
        }
    }

    public function testPinStateDoesNotRepinAReplacementPrefix(): void
    {
        $manager = new SlidingWindowConversationManager(windowSize: 4, pinFirst: 1);
        $manager->prepareMessages([
            Message::user("original"),
            Message::assistant("later"),
        ]);
        $restored = new SlidingWindowConversationManager(windowSize: 4, pinFirst: 1);
        $restored->importState($manager->exportState());
        $prepared = $restored->prepareMessages([
            Message::user("replacement"),
            Message::user("original"),
        ]);

        self::assertFalse(MessagePinning::hasPinnedFlag($prepared[0]));
        self::assertTrue(MessagePinning::hasPinnedFlag($prepared[1]));

        $unpinned = MessagePinning::unpin($prepared, 1);
        self::assertFalse(MessagePinning::hasPinnedFlag($unpinned[1]));
        self::assertNull($unpinned[1]->metadata);
    }
}
