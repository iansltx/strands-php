<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\StateStore;
use Strands\Conversation\NullConversationManager;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Messages\Message;

final class ConversationAndStateTest extends TestCase
{
    public function testSlidingWindowKeepsLastMessages(): void
    {
        $manager = new SlidingWindowConversationManager(2);
        $messages = [Message::user('one'), Message::assistant('two'), Message::user('three')];

        $prepared = $manager->prepareMessages($messages);

        self::assertCount(2, $prepared);
        self::assertSame('two', $prepared[0]->text());
        self::assertSame('three', $prepared[1]->text());
    }

    public function testNullConversationManagerReturnsAllMessages(): void
    {
        $messages = [Message::user('one'), Message::assistant('two')];
        self::assertSame($messages, (new NullConversationManager())->prepareMessages($messages));
    }

    public function testStateStoreSupportsMutation(): void
    {
        $state = new StateStore(['a' => 1]);
        self::assertTrue($state->has('a'));
        self::assertSame(1, $state->get('a'));
        $state->set('b', 2);
        $state->delete('a');

        self::assertSame(['b' => 2], $state->all());
        self::assertSame(['b' => 2], $state->jsonSerialize());
    }

    public function testSlidingWindowRejectsInvalidSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SlidingWindowConversationManager(-1);
    }
}
