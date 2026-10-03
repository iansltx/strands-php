<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Models\ModelRedactionEvent;
use Strands\Session\SaveLatestStrategy;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\InMemoryStorage;
use Strands\Support\Identifier;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Types\SnapshotException;

final class UpstreamSnapshotSessionTest extends TestCase
{
    public function testAutomaticRestoreAndImmutableTimeTravelUsePortableModelState(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('session', $storage);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('first'), Events::text('second')]), sessionManager: $manager, modelState: ['response_id' => 'response-123']));
        $agent->invoke('one');
        $first = $manager->saveSnapshot($agent);
        $agent->invoke('two');
        $second = $manager->saveSnapshot($agent);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertTrue(Identifier::isUuid7($first));
        self::assertLessThan($second, $first);
        self::assertSame([$first, $second], $manager->listSnapshotIds($agent));
        self::assertSame([$second], $manager->listSnapshotIds($agent, startAfter: $first));
        self::assertSame([$first], $manager->listSnapshotIds($agent, limit: 1));
        self::assertTrue($manager->restoreSnapshot($agent, $first));
        self::assertCount(2, $agent->messages());
        $restored = new Agent(new AgentConfig(new ScriptedModel([]), sessionManager: new SnapshotSessionManager('session', $storage)));
        self::assertCount(4, $restored->messages());
        self::assertSame('response-123', $restored->takeSnapshot()->modelState['response_id'] ?? null);
        self::assertSame('second', $restored->messages()[3]->text());
        self::assertSame('session', $restored->sessionId());
        self::assertSame($agent->messages()[0]->trackingId, $restored->messages()[0]->trackingId);
    }

    public function testTriggerStrategyAndFailedTriggerStillProtectLatestTurn(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('session', $storage, SaveLatestStrategy::Trigger, static function (Agent $agent): bool {
            if ($agent->appState->get('mode') === 'fail') {
                throw new \RuntimeException('trigger failed');
            }
            return $agent->appState->get('mode') === 'on';
        });
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('first'), Events::text('second'), Events::text('third')]), sessionManager: $manager));
        $agent->invoke('one');
        self::assertSame([], $storage->list());
        $agent->appState->set('mode', 'fail');
        $agent->invoke('two');
        self::assertCount(1, $storage->list());
        $agent->appState->set('mode', 'on');
        $agent->invoke('three');
        self::assertCount(2, $storage->list());
        self::assertCount(1, $manager->listSnapshotIds($agent));
    }

    public function testEveryStoredCopyOfTrackedRedactedMessageIsRewritten(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('session', $storage, SaveLatestStrategy::Trigger);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), messages: [new Message(Role::User, [new TextBlock('private-original')], [], 'tracked')], sessionManager: $manager));
        $manager->saveSnapshot($agent);
        $manager->saveSnapshot($agent);
        $replacement = new Message(Role::User, [new TextBlock('redacted')], [], 'tracked');
        $agent->setMessages([$replacement]);
        $manager->onRedaction($agent, $replacement);
        self::assertCount(3, $storage->list());
        foreach ($storage->list() as $key) {
            self::assertStringNotContainsString('private-original', $storage->read($key) ?? '');
            self::assertStringContainsString('redacted', $storage->read($key) ?? '');
        }
        $manager->deleteSession();
        self::assertSame([], $storage->list());
    }

    public function testMalformedHistoryKeysAreFilteredAndBadCursorIsRejected(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('session', $storage);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), sessionManager: $manager));
        $storage->write('session/session/scopes/agent/agent/snapshots/immutable_history/snapshot_invalid.json', '{}');
        self::assertSame([], $manager->listSnapshotIds($agent));
        $this->expectException(\InvalidArgumentException::class);
        $manager->listSnapshotIds($agent, startAfter: '../outside');
    }

    public function testGuardrailRedactionRewritesPreviouslySavedUserMessage(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('session', $storage, SaveLatestStrategy::Message);
        $agent = new Agent(new AgentConfig(new ScriptedModel([
            [...Events::text('blocked'), new ModelRedactionEvent(inputRedaction: ['replaceContent' => 'redacted'])],
        ]), sessionManager: $manager));
        $agent->addHook(\Strands\Hooks\MessageAddedEvent::class, static function (object $event) use ($agent, $manager): void {
            if ($event instanceof \Strands\Hooks\MessageAddedEvent && $event->message->role === Role::User) {
                $manager->saveSnapshot($agent);
            }
        });

        $agent->invoke('private-original');

        self::assertSame('redacted', $agent->messages()[0]->text());
        self::assertCount(2, $storage->list());
        foreach ($storage->list() as $key) {
            self::assertStringNotContainsString('private-original', $storage->read($key) ?? '');
            self::assertStringContainsString('redacted', $storage->read($key) ?? '');
        }
    }

    public function testWhitespaceOnlySessionIdentifierIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SnapshotSessionManager('   ');
    }

    public function testDefaultStorageUsesInjectedAgentBackendAndHonorsAutoSaveFlag(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('session');
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')]), storage: $storage, sessionManager: $manager, autoSaveSession: false));
        $agent->invoke('one');
        self::assertSame([], $storage->list());
        $id = $agent->saveSession();
        self::assertTrue(Identifier::isUuid7($id));
        self::assertSame([$id], $manager->list('session'));
    }

    public function testMalformedLatestSnapshotSurfacesRatherThanSilentlyStartingFresh(): void
    {
        $storage = new InMemoryStorage();
        $storage->write('session/session/scopes/agent/agent/snapshots/snapshot_latest.json', Json::encode(['data' => [], 'schemaVersion' => 'future']));
        $this->expectException(SnapshotException::class);
        new Agent(new AgentConfig(new ScriptedModel([]), sessionManager: new SnapshotSessionManager('session', $storage)));
    }

    public function testUuid7IdentifiersAreMonotonicAndRejectTrailingNewlines(): void
    {
        $ids = [];
        for ($index = 0; $index < 200; $index++) {
            $ids[] = Identifier::uuid7();
        }
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        self::assertSame($ids, $sorted);
        self::assertCount(200, array_unique($ids));
        self::assertFalse(Identifier::isUuid7($ids[0] . "\n"));
    }
}
