<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\Snapshot;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Types\SnapshotException;

final class UpstreamAgentSnapshotRestoreTest extends TestCase
{
    public function testPartialSnapshotRestoresOnlyRequestedFields(): void
    {
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([]),
            messages: [Message::user('keep')],
            systemPrompt: 'keep prompt',
            appState: ['keep' => 1],
            modelState: ['keep' => 2],
        ));
        $messages = $agent->messages();
        $snapshot = new Snapshot(
            [],
            ['replace' => 3],
            [],
            null,
            'different-manager',
            fields: [Snapshot::FIELD_STATE],
        );
        $agent->loadSnapshot($snapshot);
        self::assertSame(['replace' => 3], $agent->appState->all());
        self::assertSame(['keep' => 2], $agent->modelState->all());
        self::assertSame($messages, $agent->messages());
        self::assertSame('keep prompt', $agent->takeSnapshot()->systemPrompt);
    }

    public function testCanonicalSnapshotWithoutManagerClassRestoresManagerStateAndModelState(): void
    {
        $manager = new SlidingWindowConversationManager();
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), conversationManager: $manager));
        $snapshot = Snapshot::fromArray([
            'schema_version' => '1.0',
            'scope' => 'agent',
            'created_at' => '2026-10-03T00:00:00Z',
            'data' => [
                'conversation_manager_state' => ['removed_message_count' => 12],
                'model_state' => ['cursor' => 'restored'],
            ],
        ]);
        $agent->loadSnapshot($snapshot);
        self::assertSame(12, $manager->removedMessageCount());
        self::assertSame(['cursor' => 'restored'], $agent->modelState->all());
    }

    public function testMultiAgentScopedSnapshotCannotBeLoadedIntoAgent(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([])));
        $this->expectException(SnapshotException::class);
        $agent->loadSnapshot(new Snapshot([], [], [], null, '', scope: Snapshot::SCOPE_MULTI_AGENT));
    }

    public function testHookAppendedBlocksAreMarkedDynamicWithoutPersistingInjection(): void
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
        $agent = new Agent(new AgentConfig($model));
        $agent->addHook(BeforeModelCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(BeforeModelCallEvent::class, $event);
            self::assertNotEmpty($event->messages);
            $message = $event->messages[count($event->messages) - 1];
            $messages = $event->messages;
            $messages[count($messages) - 1] = new Message(
                Role::User,
                [...$message->content, new TextBlock('dynamic')],
                $message->metadata,
                $message->trackingId,
            );
            $event->messages = array_values($messages);
            $event->dynamicTrailingBlocks = 1;
        });
        $agent->invoke('work');
        self::assertSame(1, $model->options?->dynamicTrailingBlocks);
        self::assertCount(1, $agent->messages()[0]->content);
    }
}
