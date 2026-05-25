<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Messages\Message;
use Strands\Session\FileSessionManager;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class SnapshotAndSessionTest extends TestCase
{
    public function testTakeSnapshotAndLoadSnapshotRestoreState(): void
    {
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('ok')]),
            messages: [Message::user('seed')],
            appState: ['count' => 1],
            modelState: ['response_id' => 'resp_1'],
            systemPrompt: 'Original prompt',
            conversationManager: new SlidingWindowConversationManager(2),
        ));

        $snapshot = $agent->takeSnapshot();

        $agent->setMessages([Message::assistant('changed')]);
        $agent->appState->set('count', 99);
        $agent->modelState->set('response_id', 'resp_2');
        $agent->setSystemPrompt('Changed prompt');

        $agent->loadSnapshot($snapshot);

        self::assertSame('seed', $agent->messages()[0]->text());
        self::assertSame(1, $agent->appState->get('count'));
        self::assertSame('resp_1', $agent->modelState->get('response_id'));
        self::assertSame('Original prompt', $agent->systemPrompt());
    }

    public function testFileSessionManagerRoundTripsSnapshots(): void
    {
        $directory = sys_get_temp_dir() . '/strands-sdk-' . bin2hex(random_bytes(4));
        $sessionManager = new FileSessionManager($directory);
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('ok')]),
            messages: [Message::assistant('saved')],
            appState: ['foo' => 'bar'],
            sessionManager: $sessionManager,
            id: 'snapshot-agent',
        ));

        $snapshotId = $agent->saveSession('snapshot-1');
        self::assertSame('snapshot-1', $snapshotId);
        self::assertSame(['snapshot-1'], $agent->listSnapshots());

        $agent->setMessages([Message::user('mutated')]);
        $agent->appState->set('foo', 'baz');
        $agent->loadSession('snapshot-1');

        self::assertSame('saved', $agent->messages()[0]->text());
        self::assertSame('bar', $agent->appState->get('foo'));

        $agent->deleteSession();
        self::assertSame([], $agent->listSnapshots());
    }

    public function testLoadLatestSessionReturnsFalseWhenNoSnapshotsExist(): void
    {
        $directory = sys_get_temp_dir() . '/strands-sdk-' . bin2hex(random_bytes(4));
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('ok')]),
            sessionManager: new FileSessionManager($directory),
            id: 'empty-session-agent',
        ));

        self::assertFalse($agent->loadLatestSession());
    }

    public function testAgentAsToolWithoutPreserveContextRestoresFullSnapshot(): void
    {
        $child = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('child')]),
            systemPrompt: 'Child prompt',
            name: 'Child Agent',
            appState: ['counter' => 0],
        ));
        $child->addHook(BeforeInvocationEvent::class, static function (BeforeInvocationEvent $event): void {
            $event->agent->appState->set('counter', 42);
            $event->agent->setSystemPrompt('Mutated prompt');
        });

        $tool = $child->asTool();
        $parent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')])));
        $generator = $tool->stream(new \Strands\Tools\ToolContext(
            new \Strands\Messages\ToolUseBlock('child_agent', 'tool-1', ['input' => 'hi']),
            $parent,
            new \Strands\Agent\StateStore(),
        ));
        iterator_to_array($generator, false);

        self::assertSame(0, $child->appState->get('counter'));
        self::assertSame('Child prompt', $child->systemPrompt());
        self::assertSame([], $child->messages());
    }
}
