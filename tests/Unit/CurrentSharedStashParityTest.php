<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\ContextManager\ContextManager;
use Strands\ContextManager\RetrievalTool;
use Strands\ContextManager\Stash;
use Strands\ContextManager\StashConfig;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\Storage;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\ToolContext;

final class CurrentSharedStashParityTest extends TestCase
{
    public function testCallerScopedViewIsTheExactRootAcrossSessionsAndAgents(): void
    {
        $storage = new InMemoryStorage();
        $view = $storage->namespace('tenants/t1')->namespace('research');
        $first = new Stash($view, 's1', 'a1', customStashNamespace: true);
        $second = new Stash($storage->namespace('tenants/t1/research'), 's2', 'a2', customStashNamespace: true);

        self::assertSame('tool-1_0', $first->store('tool-1', 0, '{"text":"from a1"}'));
        self::assertSame(['tenants/t1/research/tool-1_0'], $storage->list());
        self::assertSame(['text' => 'from a1'], $second->retrieve('tool-1_0'));
        self::assertSame(['tool-1_0'], $second->list());

        $second->store('tool-1', 0, '{"text":"preview"}', keepExisting: true);
        self::assertSame(['text' => 'from a1'], $first->retrieve('tool-1_0'));
        self::assertSame($first->takeSnapshot(), $second->takeSnapshot());
    }

    public function testDirectStashViewRequiresExplicitOptIn(): void
    {
        $storage = new InMemoryStorage();
        $stash = new Stash($storage->namespace('tenant'), 's1', 'a1');
        $stash->store('tool-1', 0, '{}');

        self::assertSame(['tenant/context/s1/scopes/agent/a1/tool-1_0'], $storage->list());
    }

    public function testCustomNamespaceFlagDoesNotSharePlainStorage(): void
    {
        $storage = new InMemoryStorage();
        $stash = new Stash($storage, 's1', 'a1', customStashNamespace: true);
        $stash->store('tool-1', 0, '{}');

        self::assertSame(['context/s1/scopes/agent/a1/tool-1_0'], $storage->list());
    }

    public function testExplicitContextManagerViewsShareEntriesThroughTheRetrievalTool(): void
    {
        $storage = new InMemoryStorage();
        $first = self::agent(new InMemoryStorage(), 's1', 'a1', $storage->namespace('team'));
        $second = self::agent(new InMemoryStorage(), 's2', 'a2', $storage->namespace('team'));
        $firstStash = $first->contextManager()?->stash();
        $secondStash = $second->contextManager()?->stash();
        self::assertNotNull($firstStash);
        self::assertNotNull($secondStash);
        self::assertFalse($first->contextManager()?->stashIsDurable());
        $firstStash->store('tool-1', 0, '{"text":"shared original"}');

        $tool = $second->toolRegistry()->get(RetrievalTool::NAME);
        self::assertNotNull($tool);
        $stream = $tool->stream(new ToolContext(
            new ToolUseBlock(RetrievalTool::NAME, 'retrieve-1', ['reference' => 'tool-1_0']),
            $second,
            new StateStore(),
        ));
        iterator_to_array($stream, false);
        $result = $stream->getReturn();
        self::assertInstanceOf(ToolResultBlock::class, $result);
        self::assertSame('success', $result->status);
        self::assertInstanceOf(TextBlock::class, $result->content[0]);
        self::assertSame('{"text":"shared original"}', $result->content[0]->text);
        self::assertSame(['team/tool-1_0'], $storage->list());
        self::assertSame($firstStash->takeSnapshot(), $secondStash->takeSnapshot());
    }

    #[DataProvider('ordinaryStorageCases')]
    public function testOrdinaryStorageRemainsScopedPerSessionAndAgent(bool $explicit, bool $namespaced): void
    {
        $root = new InMemoryStorage();
        $storage = $namespaced ? $root->namespace('tenant') : $root;
        $first = self::agent($storage, 's1', 'a1', $explicit ? $storage : null);
        $otherAgent = self::agent($storage, 's1', 'a2', $explicit ? $storage : null);
        $otherSession = self::agent($storage, 's2', 'a1', $explicit ? $storage : null);
        $firstStash = $first->contextManager()?->stash();
        $otherAgentStash = $otherAgent->contextManager()?->stash();
        $otherSessionStash = $otherSession->contextManager()?->stash();
        self::assertNotNull($firstStash);
        self::assertNotNull($otherAgentStash);
        self::assertNotNull($otherSessionStash);

        $firstStash->store('tool-1', 0, '{"text":"first"}');
        self::assertNull($otherAgentStash->retrieve('tool-1_0'));
        self::assertNull($otherSessionStash->retrieve('tool-1_0'));
        $otherAgentStash->store('tool-1', 0, '{"text":"other agent"}');
        $otherSessionStash->store('tool-1', 0, '{"text":"other session"}');
        self::assertSame(['text' => 'first'], $firstStash->retrieve('tool-1_0'));

        $prefix = $namespaced ? 'tenant/' : '';
        self::assertSame([
            $prefix . 'context/s1/scopes/agent/a1/tool-1_0',
            $prefix . 'context/s1/scopes/agent/a2/tool-1_0',
            $prefix . 'context/s2/scopes/agent/a1/tool-1_0',
        ], $root->list());
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function ordinaryStorageCases(): iterable
    {
        yield 'plain agent storage' => [false, false];
        yield 'namespaced agent storage is not a shared stash' => [false, true];
        yield 'plain explicit stash storage' => [true, false];
    }

    public function testClearSessionPreservesSharedEntriesIncludingTheLegacyLayout(): void
    {
        $storage = new InMemoryStorage();
        $view = $storage->namespace('team');
        $stash = new Stash($view, 's1', 'a1', customStashNamespace: true);
        $stash->store('tool-1', 0, '{"text":"shared"}');
        $view->write('context/s1/scopes/agent/legacy/old_0', '{"text":"legacy"}');
        $storage->write('outside/keep', '{}');
        $before = $stash->takeSnapshot();

        $stash->clearSession();

        self::assertSame($before, $stash->takeSnapshot());
        self::assertSame(['outside/keep', 'team/context/s1/scopes/agent/legacy/old_0', 'team/tool-1_0'], $storage->list());

        $stash->clear();
        self::assertSame(['outside/keep'], $storage->list(), 'An explicit caller clear still owns the whole view.');
    }

    public function testOrdinaryClearSessionRemovesAllAgentsButNotOtherSessions(): void
    {
        $storage = new InMemoryStorage();
        $view = $storage->namespace('tenant');
        $first = new Stash($view, 's1', 'a1');
        $otherAgent = new Stash($view, 's1', 'a2');
        $otherSession = new Stash($view, 's10', 'a1');
        foreach ([$first, $otherAgent, $otherSession] as $stash) {
            $stash->store('tool-1', 0, '{}');
        }

        $first->clearSession();

        self::assertSame([], $first->list());
        self::assertSame([], $otherAgent->list());
        self::assertSame(['tenant/context/s10/scopes/agent/a1/tool-1_0'], $storage->list());
    }

    #[DataProvider('sessionStorageCases')]
    public function testSessionDeletionPreservesCallerScopedStash(bool $separateStashBackend): void
    {
        $sessionStorage = new InMemoryStorage();
        $stashStorage = $separateStashBackend ? new InMemoryStorage() : $sessionStorage;
        $view = $stashStorage->namespace('team');
        $manager = new SnapshotSessionManager('s1', $sessionStorage);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            id: 'a1',
            contextManager: new ContextManager(strategies: [], stash: new StashConfig(storage: $view)),
            sessionManager: $manager,
        ));
        $agent->invoke('remember me');
        $stash = $agent->contextManager()?->stash();
        self::assertNotNull($stash);
        $stash->store('tool-1', 0, '{"text":"shared"}');
        $view->write('context/s1/scopes/agent/legacy/old_0', '{"text":"legacy"}');
        $before = $stash->takeSnapshot();
        self::assertNotSame([], $sessionStorage->list('session/s1/'));

        $manager->deleteSession();

        self::assertSame([], $sessionStorage->list('session/s1/'));
        self::assertSame($before, $stash->takeSnapshot());
        $other = new Stash($view, 's2', 'a2', customStashNamespace: true);
        self::assertSame(['text' => 'shared'], $other->retrieve('tool-1_0'));
        self::assertSame(['text' => 'legacy'], $other->retrieve('context/s1/scopes/agent/legacy/old_0'));
    }

    /** @return iterable<string, array{bool}> */
    public static function sessionStorageCases(): iterable
    {
        yield 'same backend' => [false];
        yield 'separate stash backend' => [true];
    }

    public function testSessionDeletionStillCleansOrdinaryExplicitStorageAcrossAgents(): void
    {
        $sessionStorage = new InMemoryStorage();
        $stashStorage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('s1', $sessionStorage);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            id: 'a1',
            contextManager: new ContextManager(strategies: [], stash: new StashConfig(storage: $stashStorage)),
            sessionManager: $manager,
        ));
        $agent->invoke('remember me');
        $otherAgent = new Stash($stashStorage, 's1', 'a2');
        $otherSession = new Stash($stashStorage, 's10', 'a1');
        $otherAgent->store('tool-1', 0, '{}');
        $otherSession->store('tool-1', 0, '{}');

        $manager->deleteSession();

        self::assertSame([], $sessionStorage->list());
        self::assertSame([], $otherAgent->list());
        self::assertSame(['context/s10/scopes/agent/a1/tool-1_0'], $stashStorage->list());
    }

    private static function agent(Storage $storage, string $sessionId, string $id, ?Storage $stashStorage = null): Agent
    {
        return new Agent(new AgentConfig(
            new ScriptedModel([]),
            contextManager: new ContextManager(strategies: [], stash: new StashConfig(storage: $stashStorage)),
            id: $id,
            storage: $storage,
            sessionId: $sessionId,
        ));
    }
}
