<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Conversation\MessagePinning;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Conversation\SummarizingConversationManager;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\InMemoryStorage;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class ConversationParityTest extends TestCase
{
    public function testSlidingWindowPersistsTheReducedHistoryAfterEachInvocation(): void
    {
        $manager = new SlidingWindowConversationManager(2);
        $session = new SnapshotSessionManager('window', new InMemoryStorage());
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('reply')]),
            conversationManager: $manager,
            sessionManager: $session,
        ));
        $inputs = [];
        $agent->addHook(BeforeModelCallEvent::class, static function (BeforeModelCallEvent $event) use (&$inputs): void {
            $inputs[] = self::texts($event->messages);
        });

        $agent->invoke('first');
        $agent->invoke('second');
        $result = $agent->invoke('third');

        self::assertSame([['first'], ['first', 'reply', 'second'], ['second', 'reply', 'third']], $inputs);
        self::assertSame(['third', 'reply'], self::texts($agent->messages()));
        self::assertSame('reply', $result->text());
        self::assertSame(4, $manager->removedMessageCount());
        $saved = $session->loadLatest('window');
        self::assertNotNull($saved);
        self::assertSame(['third', 'reply'], self::texts($saved->messages));
        self::assertSame(4, $saved->conversationManagerState['removed_message_count']);
    }

    public function testSlidingWindowPerTurnFrequencyContinuesAfterSnapshotRestore(): void
    {
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('first reply')]),
            conversationManager: new SlidingWindowConversationManager(2, perTurn: 2),
        ));
        $agent->invoke('first');
        $snapshot = $agent->takeSnapshot();
        self::assertSame(1, $snapshot->conversationManagerState['model_call_count']);

        $restored = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('second reply')]),
            conversationManager: new SlidingWindowConversationManager(),
        ));
        $restored->loadSnapshot($snapshot);
        $restored->addHook(BeforeModelCallEvent::class, static function (BeforeModelCallEvent $event): void {
            self::assertSame(['second'], self::texts($event->messages));
            self::assertSame(['second'], self::texts($event->agent->messages()));
        });
        self::assertSame('second reply', $restored->invoke('second')->text());
        self::assertSame(2, $restored->takeSnapshot()->conversationManagerState['model_call_count']);
    }

    public function testZeroWindowKeepsPinnedHistoryAndTheInvocationStillReturnsItsReply(): void
    {
        $manager = new SlidingWindowConversationManager(0, pinFirst: 1);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('reply')]), conversationManager: $manager));
        self::assertSame('reply', $agent->invoke('pin this')->text());
        self::assertSame('reply', $agent->invoke('forget this')->text());
        $history = $agent->takeSnapshot()->messages;
        self::assertSame(['pin this'], self::texts($history));
        self::assertTrue(MessagePinning::isPinned($history, 0));
        self::assertSame(3, $manager->removedMessageCount());

        $unPinned = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('reply')]),
            conversationManager: new SlidingWindowConversationManager(0),
        ));
        self::assertSame('reply', $unPinned->invoke('single turn')->text());
        self::assertSame([], $unPinned->messages());
    }

    public function testSlidingWindowPreservesToolUseResultBoundary(): void
    {
        $manager = new SlidingWindowConversationManager(2);

        $prepared = $manager->prepareMessages([
            Message::user('find it'),
            Message::assistant(new ToolUseBlock('lookup', 'tool-1', [
                'query' => 'strands',
            ])),
            Message::user(new ToolResultBlock(
                toolUseId: 'tool-1',
                status: 'success',
                content: [new TextBlock('lookup result')],
            )),
            Message::assistant('done'),
        ]);

        self::assertCount(3, $prepared);
        self::assertSame(Role::Assistant, $prepared[0]->role);
        self::assertSame(Role::User, $prepared[1]->role);
        self::assertSame(Role::Assistant, $prepared[2]->role);
        self::assertCount(1, $prepared[0]->toolUses());
    }

    public function testReactiveOverflowTruncatesOldestToolResultBeforeTrimming(): void
    {
        $manager = new SlidingWindowConversationManager(2);
        $longResult = str_repeat('a', 250)
            . str_repeat('b', 300)
            . str_repeat('c', 250);

        $reduced = $manager->reduceContext(
            [
                Message::user('find it'),
                Message::assistant(new ToolUseBlock('lookup', 'tool-1')),
                Message::user(new ToolResultBlock(
                    toolUseId: 'tool-1',
                    status: 'success',
                    content: [
                        new TextBlock($longResult),
                        new ImageBlock('png', ['bytes' => 'image-bytes']),
                    ],
                )),
                Message::assistant('done'),
            ],
            new \RuntimeException('context overflow'),
        );

        self::assertCount(4, $reduced);
        $toolResult = $reduced[2]->content[0] ?? null;
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);

        $truncatedText = $toolResult->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $truncatedText);
        self::assertStringStartsWith(str_repeat('a', 200), $truncatedText->text);
        self::assertStringContainsString(
            '[truncated: 400 chars removed]',
            $truncatedText->text,
        );
        self::assertStringEndsWith(str_repeat('c', 200), $truncatedText->text);

        $imagePlaceholder = $toolResult->content[1] ?? null;
        self::assertInstanceOf(TextBlock::class, $imagePlaceholder);
        self::assertSame('[image: png, 11 bytes]', $imagePlaceholder->text);
        self::assertSame(0, $manager->removedMessageCount());
    }

    public function testProactiveCompressionThresholdCanTrimBeforeWindowLimit(): void
    {
        $manager = new SlidingWindowConversationManager(
            windowSize: 20,
            proactiveCompression: ['compression_threshold' => 0.5],
            contextWindowLimit: 10,
        );

        $prepared = $manager->prepareMessages([
            Message::user(str_repeat('a', 20)),
            Message::assistant(str_repeat('b', 20)),
            Message::user(str_repeat('c', 20)),
            Message::assistant(str_repeat('d', 20)),
        ]);

        self::assertCount(2, $prepared);
        self::assertSame(str_repeat('c', 20), $prepared[0]->text());
        self::assertSame(str_repeat('d', 20), $prepared[1]->text());
    }

    public function testSummarizingManagerCanUseModelBackedSummary(): void
    {
        $summaryModel = new ScriptedModel([
            Events::text("## Conversation Summary\n* Earlier context retained."),
        ]);
        $manager = new SummarizingConversationManager(
            windowSize: 2,
            summarizationModel: $summaryModel,
            summarizationSystemPrompt: 'Summarize deterministically.',
        );

        $prepared = $manager->prepareMessages([
            Message::user('one'),
            Message::assistant('two'),
            Message::user('three'),
            Message::assistant('four'),
        ]);

        self::assertCount(3, $prepared);
        self::assertStringContainsString(
            'Conversation summary so far:',
            $prepared[0]->text(),
        );
        self::assertStringContainsString(
            'Earlier context retained.',
            $prepared[0]->text(),
        );
        self::assertSame(
            "## Conversation Summary\n* Earlier context retained.",
            $manager->summary(),
        );
        self::assertSame(1, $summaryModel->calls);
    }

    public function testSummarizingManagerRestoresSummaryMessageFromState(): void
    {
        $manager = new SummarizingConversationManager(2);
        $manager->prepareMessages([
            Message::user('one'),
            Message::assistant('two'),
            Message::user('three'),
            Message::assistant('four'),
        ]);

        $restored = new SummarizingConversationManager(2);
        $restored->importState($manager->exportState());

        $prepared = $restored->prepareMessages([Message::user('five')]);

        self::assertCount(2, $prepared);
        self::assertStringContainsString('one', $prepared[0]->text());
        self::assertSame('five', $prepared[1]->text());
    }

    /**
     * @param list<Message> $messages
     * @return list<string>
     */
    private static function texts(array $messages): array
    {
        return array_map(static fn (Message $message): string => $message->text(), $messages);
    }
}
