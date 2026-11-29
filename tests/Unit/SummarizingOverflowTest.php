<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\CancellationToken;
use Strands\Agent\InvokeOptions;
use Strands\Conversation\MessagePinning;
use Strands\Conversation\SummarizingConversationManager;
use Strands\Exceptions\ContextWindowOverflowException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class SummarizingOverflowTest extends TestCase
{
    public function testFallbackTruncatesTheLargestUnpinnedUnicodeBlocksOnce(): void
    {
        $manager = new SummarizingConversationManager(pinFirst: 1);
        $messages = [
            new Message(Role::User, [new TextBlock(str_repeat('p', 9001))], trackingId: 'pinned'),
            Message::assistant(new ToolUseBlock('tool-id', 'read', [])),
            Message::user(new ToolResultBlock('tool-id', 'success', [new TextBlock(str_repeat('é', 6001))])),
            Message::user([new TextBlock(str_repeat('s', 2701)), new TextBlock(str_repeat('🙂', 2001)), new TextBlock(str_repeat('m', 2000))]),
        ];
        $overflow = new ContextWindowOverflowException('prompt too long');

        $first = $manager->reduceContext($messages, $overflow);
        self::assertTrue(MessagePinning::hasPinnedFlag($first[0]));
        self::assertSame('pinned', $first[0]->trackingId);
        self::assertSame($messages[0]->text(), $first[0]->text());
        self::assertSame($messages[1], $first[1]);
        $toolResult = $first[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        self::assertSame('tool-id', $toolResult->toolUseId);
        self::assertInstanceOf(TextBlock::class, $toolResult->content[0]);
        self::assertSame(str_repeat('é', 1500) . "...\n\n... [truncated: 3001 chars removed] ...\n\n..." . str_repeat('é', 1500), $toolResult->content[0]->text);
        self::assertSame($messages[3], $first[3]);

        $second = $manager->reduceContext($first, $overflow);
        self::assertSame($first[2], $second[2]);
        self::assertInstanceOf(TextBlock::class, $second[3]->content[0]);
        self::assertStringContainsString('[truncated: 1351 chars removed]', $second[3]->content[0]->text);
        self::assertInstanceOf(TextBlock::class, $second[3]->content[1]);
        self::assertStringContainsString('[truncated: 1001 chars removed]', $second[3]->content[1]->text);
        self::assertSame($messages[3]->content[2], $second[3]->content[2]);
        self::assertSame(0, $manager->removedMessageCount());

        $this->expectException(ContextWindowOverflowException::class);
        $manager->reduceContext($second, $overflow);
    }

    public function testAgentRetriesOncePerChangedRangeAndStartsTheNextOverflowEpisodeWithOneBlock(): void
    {
        $attempts = 0;
        $summaries = 0;
        $truncated = [];
        $model = self::model(static function (array $messages) use (&$attempts, &$truncated): array {
            $latest = $messages[count($messages) - 1] ?? throw new \LogicException('Test requires one message.');
            $truncated[] = substr_count($latest->text(), '[truncated:');
            if (in_array(++$attempts, [1, 2, 4], true)) {
                throw new ContextWindowOverflowException('main context too large');
            }

            return Events::text('done');
        });
        $summary = self::model(static function () use (&$summaries): never {
            $summaries++;
            throw new ContextWindowOverflowException('summary context too large');
        });
        $manager = new SummarizingConversationManager();
        $agent = new Agent(new AgentConfig(
            $model,
            messages: [Message::user('old'), Message::assistant('earlier')],
            conversationManager: $manager,
            auxModel: $summary,
        ));
        $input = [new TextBlock(str_repeat('a', 3001)), new TextBlock(str_repeat('b', 4001)), new TextBlock(str_repeat('c', 5001))];

        self::assertSame('done', $agent->invoke($input)->text());
        self::assertSame([0, 1, 3], $truncated);
        self::assertSame(1, $summaries);
        self::assertSame(0, $manager->removedMessageCount());

        self::assertSame('done', $agent->invoke($input)->text());
        self::assertSame([0, 1, 3, 0, 1], $truncated);
        self::assertSame(2, $summaries);
    }

    public function testSuccessfulAuxiliarySummaryContributesUsageAndRetainsOtherErrors(): void
    {
        $attempts = 0;
        $model = self::model(static function (array $messages) use (&$attempts): array {
            if (++$attempts === 1) {
                throw new ContextWindowOverflowException('main context too large');
            }
            self::assertStringContainsString('earlier summary', $messages[0]->text());

            return Events::text('done');
        });
        $manager = new SummarizingConversationManager();
        $agent = new Agent(new AgentConfig(
            $model,
            messages: [Message::user('This is old history.')],
            conversationManager: $manager,
            auxModel: new ScriptedModel([Events::text('earlier summary')]),
        ));

        $result = $agent->invoke('new input');
        self::assertSame('done', $result->text());
        self::assertSame(10, $result->invocationContext?->usage()->totalTokens());
        self::assertSame(1, $manager->removedMessageCount());

        $error = new ModelThrottledError('summary throttled');
        $blocked = new SummarizingConversationManager(summarizationModel: self::model(static fn (): never => throw $error));
        try {
            $blocked->reduceContext([Message::user('older'), Message::assistant(str_repeat('x', 6000))], new ContextWindowOverflowException('overflow'));
            self::fail('Expected the summarizer error to propagate.');
        } catch (ModelThrottledError $caught) {
            self::assertSame($error, $caught);
            self::assertSame(0, $blocked->removedMessageCount());
        }
    }

    public function testCancellationDuringAuxiliarySummarizationEndsTheAgentTurn(): void
    {
        $token = new CancellationToken();
        $model = self::model(static fn (): never => throw new ContextWindowOverflowException('main context too large'));
        $summary = self::model(static function () use ($token): array {
            $token->cancel();

            return Events::text('unused');
        });
        $agent = new Agent(new AgentConfig(
            $model,
            messages: [Message::user('old message')],
            conversationManager: new SummarizingConversationManager(),
            auxModel: $summary,
        ));

        $result = $agent->invoke('new message', new InvokeOptions(cancellationSignal: $token));

        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertFalse($agent->isInvoking());
    }

    /** @param \Closure(list<Message>): list<ModelStreamEvent> $respond */
    private static function model(\Closure $respond): Model
    {
        return new class ($respond) extends Model {
            /** @param \Closure(list<Message>): list<ModelStreamEvent> $respond */
            public function __construct(private readonly \Closure $respond)
            {
                parent::__construct();
            }

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                yield from ($this->respond)($messages);
            }
        };
    }
}
