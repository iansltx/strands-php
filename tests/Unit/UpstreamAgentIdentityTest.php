<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Hooks\MessageAddedEvent;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Session\FileSessionManager;
use Strands\Session\RepositorySessionManager;
use Strands\Storage\InMemoryStorage;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class UpstreamAgentIdentityTest extends TestCase
{
    public function testStorageDefaultsAreIsolatedAndExplicitStorageRetainsIdentity(): void
    {
        $first = new Agent(new AgentConfig(new ScriptedModel([])));
        $second = new Agent(new AgentConfig(new ScriptedModel([])));
        $first->storage()->write('item', 'first');
        self::assertNull($second->storage()->read('item'));
        self::assertTrue($first->storage()->isEphemeral());
        $storage = new InMemoryStorage();
        $third = new Agent(new AgentConfig(new ScriptedModel([]), storage: $storage));
        self::assertSame($storage, $third->storage());
    }

    public function testMessagesReceiveDurableIdsAcrossHooksResultsAndSnapshots(): void
    {
        $seed = new Message(Role::User, [new TextBlock('seed')], trackingId: 'existing');
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')]), messages: [$seed]));
        $seenIds = [];
        $agent->addHook(MessageAddedEvent::class, static function (object $event) use (&$seenIds): void {
            self::assertInstanceOf(MessageAddedEvent::class, $event);
            self::assertNotNull($event->message->trackingId);
            $seenIds[] = $event->message->trackingId;
        });
        $result = $agent->invoke('work');
        self::assertSame('existing', $result->messages[0]->trackingId);
        self::assertCount(2, array_unique($seenIds));
        self::assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', $seenIds[0]);
        self::assertSame($seenIds[1], $result->lastMessage->trackingId);
        $snapshot = $agent->takeSnapshot();
        $agent->setMessages([]);
        $agent->loadSnapshot($snapshot);
        self::assertSame($result->messages, $agent->messages());
    }

    public function testSessionIdentityUsesExplicitManagedAndFallbackPrecedence(): void
    {
        $repository = new FileSessionManager(sys_get_temp_dir() . '/strands-id-' . bin2hex(random_bytes(5)));
        $managed = new RepositorySessionManager('managed-session', $repository);
        $model = new ScriptedModel([]);
        self::assertNull((new Agent(new AgentConfig($model)))->sessionId());
        self::assertSame('managed-session', (new Agent(new AgentConfig(
            $model,
            id: 'agent-id',
            sessionManager: $managed,
            autoLoadSession: false,
            autoSaveSession: false,
        )))->sessionId());
        self::assertSame('agent-id', (new Agent(new AgentConfig(
            $model,
            id: 'agent-id',
            sessionManager: $repository,
            autoLoadSession: false,
            autoSaveSession: false,
        )))->sessionId());
        $agent = new Agent(new AgentConfig(
            $model,
            id: 'agent-id',
            sessionManager: $repository,
            autoLoadSession: false,
            autoSaveSession: false,
            sessionId: 'explicit-session',
        ));
        self::assertSame('explicit-session', $agent->sessionId());
        $agent->saveSession('snapshot');
        self::assertSame(['snapshot'], $repository->list('explicit-session'));
        self::assertSame([], $repository->list('agent-id'));
        $repository->delete('explicit-session');
        $repository->delete('managed-session');
    }

    public function testSessionIdIsPassedToModelForPromptCacheKey(): void
    {
        $model = new class extends Model {
            public ?StreamOptions $options = null;

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $this->options = $options;
                yield from Events::text('done');
            }
        };
        $agent = new Agent(new AgentConfig($model, sessionId: 'stable-key'));
        $agent->invoke('work');
        self::assertSame('stable-key', $model->options?->sessionId);
    }
}
