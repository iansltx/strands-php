<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\Snapshot;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\MultiAgentSnapshot;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\Swarm;
use Strands\Session\MultiAgentSaveLatestStrategy;
use Strands\Session\SnapshotSessionManager;
use Strands\Session\SessionCodec;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\LocalFileStorage;
use Strands\Support\Identifier;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\MultiAgent\RecordingScriptedModel;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Types\SnapshotException;

/**
 * Snapshot session lifecycle for Graph and Swarm.
 *
 * Mirrors upstream `5d5ffd2b` ("feat(session-py): support snapshot session management for
 * Graph and Swarm") and its test battery in `tests/strands/session/test_snapshot_session_manager.py`.
 */
final class UpstreamMultiAgentSnapshotSessionTest extends TestCase
{
    private ?string $durableDir = null;

    protected function tearDown(): void
    {
        if ($this->durableDir !== null) {
            $this->removeDirectory($this->durableDir);
            $this->durableDir = null;
        }
    }

    public function testGraphSnapshotIsPersistedAfterRun(): void
    {
        $storage = new InMemoryStorage();
        $graph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig(new ScriptedModel([Events::text('done')]))))
            ->id('g1')
            ->sessionManager(new SnapshotSessionManager('mm', $storage))
            ->build();

        $graph->run('go');

        $key = 'session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json';
        $raw = $storage->read($key);
        self::assertNotNull($raw);
        $snapshot = Snapshot::fromArray(SessionCodec::decode(Json::decodeObject($raw)));
        self::assertSame('multiAgent', $snapshot->scope);
        self::assertSame('g1', $snapshot->data()['orchestratorId']);
        self::assertSame('graph', $snapshot->data()['state']['type']);
    }

    public function testSwarmSnapshotIsPersistedAfterRun(): void
    {
        $storage = new InMemoryStorage();
        $swarm = new Swarm(
            [new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])))],
            sessionManager: new SnapshotSessionManager('mm', $storage),
            swarmId: 'sw1',
        );

        $swarm->run('go');

        $key = 'session/mm/scopes/multiAgent/sw1/snapshots/snapshot_latest.json';
        $raw = $storage->read($key);
        self::assertNotNull($raw);
        $snapshot = Snapshot::fromArray(SessionCodec::decode(Json::decodeObject($raw)));
        self::assertSame('multiAgent', $snapshot->scope);
        self::assertSame('swarm', $snapshot->data()['state']['type']);
    }

    public function testNodeStrategySavesAfterEachNode(): void
    {
        $storage = new InMemoryStorage();
        $key = 'session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json';
        $observations = [];
        $graph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig(new ScriptedModel([Events::text('a')]))))
            ->addNode('n2', new Agent(new AgentConfig(new ScriptedModel([Events::text('b')]))))
            ->addEdge('n1', 'n2')
            ->id('g1')
            ->sessionManager(new SnapshotSessionManager('mm', $storage))
            ->build();
        $graph->addHook(
            'multiAgentNodeStop',
            static function () use (&$observations, $storage, $key): void {
                $observations[] = $storage->read($key) !== null;
            },
        );

        $graph->run('go');

        // The node strategy has already saved after the first node by the time the
        // second node completes, so both observations see a persisted latest snapshot.
        self::assertSame([true, true], $observations);
        self::assertNotNull($storage->read($key));
    }

    public function testInvocationStrategyDoesNotRegisterNodeHook(): void
    {
        $manager = new SnapshotSessionManager(
            'mm',
            new InMemoryStorage(),
            multiAgentSaveLatestOn: MultiAgentSaveLatestStrategy::Invocation,
        );

        self::assertArrayNotHasKey('multiAgentNodeStop', $manager->hooks());
        self::assertArrayHasKey('multiAgentBeforeInvocation', $manager->hooks());
        self::assertArrayHasKey('multiAgentAfterInvocation', $manager->hooks());
    }

    public function testNodeStrategyRegistersNodeHook(): void
    {
        $manager = new SnapshotSessionManager('mm', new InMemoryStorage());

        self::assertArrayHasKey('multiAgentNodeStop', $manager->hooks());
    }

    public function testInvocationStrategyDefersSaveUntilInvocationEnd(): void
    {
        $storage = new InMemoryStorage();
        $key = 'session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json';
        $observations = [];
        $graph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig(new ScriptedModel([Events::text('a')]))))
            ->addNode('n2', new Agent(new AgentConfig(new ScriptedModel([Events::text('b')]))))
            ->addEdge('n1', 'n2')
            ->id('g1')
            ->sessionManager(new SnapshotSessionManager(
                'mm',
                $storage,
                multiAgentSaveLatestOn: MultiAgentSaveLatestStrategy::Invocation,
            ))
            ->build();
        $graph->addHook(
            'multiAgentNodeStop',
            static function () use (&$observations, $storage, $key): void {
                $observations[] = $storage->read($key) !== null;
            },
        );

        $graph->run('go');

        // Under "invocation" the per-node save hook is not registered, so no snapshot
        // exists until the after-invocation hook fires at the end of the run.
        self::assertSame([false, false], $observations);
        self::assertNotNull($storage->read($key));
    }

    public function testInterruptedGraphRestoresBeforeApplyingResponse(): void
    {
        $storage = new InMemoryStorage();
        $interruptedMember = new RecordingScriptedModel([
            Events::text('approval required', StopReason::Interrupt),
        ]);
        $first = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig($interruptedMember)))
            ->id('g1')
            ->sessionManager(new SnapshotSessionManager('mm', $storage))
            ->build();

        $interruptedResult = $first->run('go');
        self::assertSame(MultiAgentStatus::Interrupted, $interruptedResult->status());
        self::assertNotNull(
            $storage->read('session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json'),
        );

        $resumedMember = new RecordingScriptedModel([Events::text('done')]);
        $resumed = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig($resumedMember)))
            ->id('g1')
            ->sessionManager(new SnapshotSessionManager('mm', $storage))
            ->build();

        $result = $resumed->run('approved');

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        // The persisted interrupt state was restored before the response was applied, so
        // the resumed node was invoked with the response itself.
        self::assertCount(1, $resumedMember->invocations);
        self::assertSame('approved', $this->lastUserText($resumedMember->invocations[0]));
    }

    public function testInterruptedSwarmRestoresBeforeApplyingResponse(): void
    {
        $storage = new InMemoryStorage();
        $interruptedMember = new RecordingScriptedModel([
            Events::text('approval required', StopReason::Interrupt),
        ]);
        $first = new Swarm(
            [new Agent(new AgentConfig($interruptedMember))],
            sessionManager: new SnapshotSessionManager('mm-swarm', $storage),
            swarmId: 'sw1',
        );

        $interruptedResult = $first->run('go');
        self::assertSame(MultiAgentStatus::Interrupted, $interruptedResult->status());
        self::assertNotNull(
            $storage->read('session/mm-swarm/scopes/multiAgent/sw1/snapshots/snapshot_latest.json'),
        );

        $resumedMember = new RecordingScriptedModel([Events::text('done')]);
        $resumed = new Swarm(
            [new Agent(new AgentConfig($resumedMember))],
            sessionManager: new SnapshotSessionManager('mm-swarm', $storage),
            swarmId: 'sw1',
        );

        $result = $resumed->run('approved');

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertCount(1, $resumedMember->invocations);
        self::assertSame('approved', $this->lastUserText($resumedMember->invocations[0]));
    }

    public function testLoadSnapshotRestoresMidRunState(): void
    {
        $firstMember = new RecordingScriptedModel([Events::text('a')]);
        $secondMember = new RecordingScriptedModel([Events::text('b')]);
        $graph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig($firstMember)))
            ->addNode('n2', new Agent(new AgentConfig($secondMember)))
            ->addEdge('n1', 'n2')
            ->id('g1')
            ->build();

        $midRunState = [
            'type' => 'graph',
            'id' => 'g1',
            'status' => 'executing',
            'completedNodeIds' => ['n1'],
            'failedNodeIds' => [],
            'interruptedNodeIds' => [],
            'nodeResults' => [],
            'nextNodesToExecute' => ['n2'],
            'path' => ['n1'],
            'shared' => [],
            'accumulatedUsage' => ['inputTokens' => 1, 'outputTokens' => 1, 'totalTokens' => 2],
            'accumulatedMetrics' => ['latencyMs' => 5],
            'executionCount' => 1,
            'executionTime' => 5,
        ];

        MultiAgentSnapshot::loadSnapshot(
            $graph,
            Snapshot::multiAgent('g1', $midRunState),
        );

        // The restored mid-run state is visible through re-serialization: n1 is completed
        // and cumulative accounting survives the round trip.
        $state = $graph->serializeState();
        self::assertSame(['n1'], $state['completedNodeIds']);
        self::assertSame(1, $state['executionCount']);
        self::assertSame(5, $state['executionTime']);

        // ...and the restored frontier actually resumes: n2 runs, n1 does not.
        $result = $graph->run('ignored');
        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame([], $firstMember->invocations);
        self::assertCount(1, $secondMember->invocations);
    }

    public function testLoadSnapshotRejectsOrchestratorIdMismatch(): void
    {
        $source = new Swarm(
            [new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])))],
            swarmId: 'sw1',
        );
        $snapshot = MultiAgentSnapshot::takeSnapshot($source);
        $target = new Swarm(
            [new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])))],
            swarmId: 'other',
        );

        $this->expectException(SnapshotException::class);
        $this->expectExceptionMessage('Snapshot orchestrator id mismatch');
        MultiAgentSnapshot::loadSnapshot($target, $snapshot);
    }

    public function testLoadSnapshotRejectsWrongScope(): void
    {
        $agentScoped = Snapshot::fromArray([
            'scope' => 'agent',
            'schemaVersion' => '1.0',
            'createdAt' => '2024-01-01T00:00:00.000Z',
            'data' => ['orchestratorId' => 'sw1', 'state' => []],
            'appData' => [],
        ]);
        $swarm = new Swarm(
            [new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])))],
            swarmId: 'sw1',
        );

        $this->expectException(SnapshotException::class);
        $this->expectExceptionMessage("Expected snapshot scope 'multiAgent'");
        MultiAgentSnapshot::loadSnapshot($swarm, $agentScoped);
    }

    public function testLoadSnapshotRejectsMissingState(): void
    {
        $snapshot = Snapshot::fromArray([
            'scope' => 'multiAgent',
            'schemaVersion' => '1.0',
            'createdAt' => '2024-01-01T00:00:00.000Z',
            'data' => ['orchestratorId' => 'sw1'],
            'appData' => [],
        ]);
        $swarm = new Swarm(
            [new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])))],
            swarmId: 'sw1',
        );

        $this->expectException(SnapshotException::class);
        $this->expectExceptionMessage('must carry an orchestrator state');
        MultiAgentSnapshot::loadSnapshot($swarm, $snapshot);
    }

    /**
     * A completed run persists an empty resume frontier. The PHP restore path replays the
     * recorded results rather than re-running the graph from scratch — the recorded
     * divergence from upstream `deserialize_state` (resume is driven through the public
     * API because PHP's serializeState() is post-run only).
     */
    public function testCompletedGraphRestoreReplaysRecordedResultsWithoutReExecuting(): void
    {
        $storage = new InMemoryStorage();
        $sourceWriter = new RecordingScriptedModel([Events::text('draft complete')]);
        $source = GraphBuilder::create()
            ->addNode('router', new Agent(new AgentConfig(new RecordingScriptedModel([Events::text('route:writer')]))))
            ->addNode('writer', new Agent(new AgentConfig($sourceWriter)))
            ->addEdge('router', 'writer')
            ->id('g1')
            ->sessionManager(new SnapshotSessionManager('mm', $storage))
            ->build();
        $source->run('write');

        $key = 'session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json';
        $snapshot = Snapshot::fromArray(
            SessionCodec::decode(Json::decodeObject((string) $storage->read($key))),
        );
        self::assertSame([], $snapshot->data()['state']['nextNodesToExecute']);

        $restoredWriter = new RecordingScriptedModel([Events::text('should not execute')]);
        $restored = GraphBuilder::create()
            ->addNode('router', new Agent(new AgentConfig(new RecordingScriptedModel([Events::text('should not execute')]))))
            ->addNode('writer', new Agent(new AgentConfig($restoredWriter)))
            ->addEdge('router', 'writer')
            ->id('g1')
            ->sessionManager(new SnapshotSessionManager('mm', $storage))
            ->build();

        $result = $restored->run('go again');

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame('draft complete', $result->text());
        self::assertSame([], $restoredWriter->invocations);
    }

    public function testRestoreRunsOncePerOrchestrator(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('mm', $storage);
        $member = new RecordingScriptedModel([Events::text('done')]);
        $graph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig($member)))
            ->id('g1')
            ->sessionManager($manager)
            ->build();

        $graph->run('one');
        $graph->run('two');

        // The second invocation must not re-restore the completed snapshot: it would
        // replay the recorded results and skip the member. The member runs twice.
        self::assertCount(2, $member->invocations);
    }

    public function testMultiAgentRequiresStorageInConstructor(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('requires a storage backend for multi-agent orchestrators');
        new Swarm(
            [new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])))],
            sessionManager: new SnapshotSessionManager('sw1'),
            swarmId: 'sw1',
        );
    }

    /**
     * Mirrors upstream `_MULTI_AGENT_SAVE_LATEST_STRATEGIES`: the accepted runtime values
     * cannot drift from the upstream literal ("node", "invocation"). PHP rejects a
     * mistyped value natively at construction (typed enum parameter).
     */
    public function testMultiAgentSaveLatestStrategyMatchesUpstreamStrategies(): void
    {
        self::assertSame(
            ['node', 'invocation'],
            array_map(
                static fn(MultiAgentSaveLatestStrategy $strategy): string => $strategy->value,
                MultiAgentSaveLatestStrategy::cases(),
            ),
        );
    }

    public function testSharedManagerManualSaveRestoreListDeleteAcrossOrchestrators(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('mm', $storage);
        $graph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig(new ScriptedModel([Events::text('done')]))))
            ->id('g1')
            ->sessionManager($manager)
            ->build();
        $graph->run('go');

        // A multiAgent-scope snapshot routes by its embedded orchestrator id, so the
        // shared-manager manual APIs work without a single-registered-agent assumption.
        self::assertSame(
            '__latest__',
            $manager->save('mm', MultiAgentSnapshot::takeSnapshot($graph)),
        );

        $latest = $manager->loadLatest('mm');
        self::assertNotNull($latest);
        self::assertSame('multiAgent', $latest->scope);
        self::assertSame('g1', $latest->data()['orchestratorId']);
        self::assertSame('graph', $manager->load('mm', '__latest__')->data()['state']['type']);

        // Orchestrators are latest-only: no immutable history to list or load.
        self::assertSame([], $manager->list('mm'));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('latest-only');
        $manager->load('mm', 'not-a-latest-id');
    }

    public function testSharedManagerAcrossMultipleOrchestratorsRequiresExplicitScope(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('mm', $storage);
        $graph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig(new ScriptedModel([Events::text('graph done')]))))
            ->id('g1')
            ->sessionManager($manager)
            ->build();
        $swarm = new Swarm(
            [new Agent(new AgentConfig(new ScriptedModel([Events::text('swarm done')])))],
            sessionManager: $manager,
            swarmId: 'sw1',
        );
        $graph->run('go');
        $swarm->run('go');

        // Both orchestrators persist under their own scope keys through the same manager.
        self::assertNotNull(
            $storage->read('session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json'),
        );
        self::assertNotNull(
            $storage->read('session/mm/scopes/multiAgent/sw1/snapshots/snapshot_latest.json'),
        );

        // The ambiguous manual APIs refuse to guess; the orchestrator-scoped methods work.
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('shared by multiple orchestrators');
        $manager->loadLatest('mm');
    }

    public function testSharedManagerManualRestoreAndDeleteAcrossScopes(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('mm', $storage);
        $graph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig(new ScriptedModel([Events::text('done')]))))
            ->id('g1')
            ->sessionManager($manager)
            ->build();
        $graph->run('go');

        $freshGraph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig(new ScriptedModel([Events::text('unused')]))))
            ->id('g1')
            ->build();
        self::assertTrue($manager->restoreMultiAgentSnapshot($freshGraph));
        self::assertSame('g1', $freshGraph->serializeState()['id']);
        self::assertSame([], $freshGraph->serializeState()['nextNodesToExecute']);

        $manager->delete('mm');
        self::assertSame([], $storage->list());
    }

    public function testManagerSharedAcrossAgentsAndOrchestratorsKeepsAgentScopeIntact(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('mm', $storage);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('first'), Events::text('second')]),
            sessionManager: $manager,
        ));
        $agent->invoke('one');
        $graph = GraphBuilder::create()
            ->addNode('n1', new Agent(new AgentConfig(new ScriptedModel([Events::text('done')]))))
            ->id('g1')
            ->sessionManager($manager)
            ->build();
        $graph->run('go');

        // Registered agents keep precedence for the agent-scope manual APIs.
        $latest = $manager->loadLatest('mm');
        self::assertNotNull($latest);
        self::assertSame('agent', $latest->scope);
        self::assertSame('first', $latest->messages[count($latest->messages) - 1]->text());

        // The orchestrator persists under its own scope key in the same session.
        self::assertNotNull(
            $storage->read('session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json'),
        );
        self::assertNotNull(
            $storage->read('session/mm/scopes/agent/agent/snapshots/snapshot_latest.json'),
        );
    }

    public function testEphemeralMemberStashPersistsInlineAndRestoresAcrossRestart(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('mm', $storage);
        $member = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            storage: new InMemoryStorage(),
            contextManager: 'auto',
        ));
        $graph = GraphBuilder::create()
            ->addNode('researcher', $member)
            ->id('g1')
            ->sessionManager($manager)
            ->build();

        $graph->run('remember me');

        $stash = $member->contextManager()?->stash();
        self::assertNotNull($stash);
        $entries = $stash->takeSnapshot();
        self::assertNotSame([], $entries);

        // The inline split mirrors the agent-side persistence: ephemeral member stashes
        // are embedded per member id in the orchestrator snapshot's app data.
        $key = 'session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json';
        $decoded = SessionCodec::decode(Json::decodeObject((string) $storage->read($key)));
        $stashData = $decoded['appData']['stash'] ?? null;
        self::assertIsArray($stashData);
        self::assertSame('inline', $stashData['location'] ?? null);
        self::assertSame(['researcher' => $entries], $stashData['entries'] ?? null);

        // A restart with fresh member instances restores the stash entries inline.
        $restoredMember = new Agent(new AgentConfig(
            new ScriptedModel([]),
            storage: new InMemoryStorage(),
            contextManager: 'auto',
        ));
        $restoredGraph = GraphBuilder::create()
            ->addNode('researcher', $restoredMember)
            ->id('g1')
            ->build();
        $restoredManager = new SnapshotSessionManager('mm', $storage);

        self::assertTrue($restoredManager->restoreMultiAgentSnapshot($restoredGraph));
        $restoredStash = $restoredMember->contextManager()?->stash();
        self::assertNotNull($restoredStash);
        self::assertSame($entries, $restoredStash->takeSnapshot());
    }

    public function testDurableMemberStashWritesExternalMarkerOnly(): void
    {
        $dir = sys_get_temp_dir() . '/strands-ma-snapshot-' . bin2hex(random_bytes(4));
        $this->durableDir = $dir;
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('mm', $storage);
        $member = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            storage: new LocalFileStorage($dir),
            contextManager: 'auto',
        ));
        $graph = GraphBuilder::create()
            ->addNode('researcher', $member)
            ->id('g1')
            ->sessionManager($manager)
            ->build();

        $graph->run('remember me');

        $key = 'session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json';
        $decoded = SessionCodec::decode(Json::decodeObject((string) $storage->read($key)));
        $stashData = $decoded['appData']['stash'] ?? null;
        self::assertIsArray($stashData);
        self::assertSame('external', $stashData['location'] ?? null);
        self::assertSame('LocalFileStorage', $stashData['storage_type'] ?? null);
        self::assertArrayNotHasKey('entries', $stashData);
    }

    public function testBinaryMemberStashEntriesRoundTripThroughMultiAgentSnapshot(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('mm', $storage);
        $binary = "\xB1n\x00ary \xFF\xFE data";
        $member = new Agent(new AgentConfig(
            new ScriptedModel([]),
            storage: new InMemoryStorage(),
            contextManager: 'auto',
        ));
        $stash = $member->contextManager()?->stash();
        self::assertNotNull($stash);
        $stash->store(
            'bin',
            0,
            Json::encode(SessionCodec::encode(['blob' => $binary])),
        );
        $graph = GraphBuilder::create()
            ->addNode('researcher', $member)
            ->id('g1')
            ->build();

        $manager->saveMultiAgentSnapshot($graph);

        // The persisted snapshot is valid JSON: binary stash content is base64 encoded
        // on the wire and decodes byte-identical, so a codec round trip is a fixpoint.
        $key = 'session/mm/scopes/multiAgent/g1/snapshots/snapshot_latest.json';
        $raw = (string) $storage->read($key);
        $decoded = SessionCodec::decode(Json::decodeObject($raw));
        self::assertSame(
            $raw,
            Json::encode(SessionCodec::encode($decoded)),
        );

        $restoredMember = new Agent(new AgentConfig(
            new ScriptedModel([]),
            storage: new InMemoryStorage(),
            contextManager: 'auto',
        ));
        $restoredGraph = GraphBuilder::create()
            ->addNode('researcher', $restoredMember)
            ->id('g1')
            ->build();
        $restoredManager = new SnapshotSessionManager('mm', $storage);
        self::assertTrue($restoredManager->restoreMultiAgentSnapshot($restoredGraph));

        $restoredStash = $restoredMember->contextManager()?->stash();
        self::assertNotNull($restoredStash);
        $entries = $restoredStash->takeSnapshot();
        self::assertSame(['blob' => $binary], $entries['bin_0'] ?? null);
    }

    public function testToolPairsAtEveryIndexSurviveSnapshotRoundTrip(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('session', $storage);
        $messages = [
            Message::user('start'),
            new Message(Role::Assistant, [new ToolUseBlock('toolA', 'use-A', ['x' => 1])]),
            new Message(Role::User, [new ToolResultBlock('use-A', 'success', [new TextBlock('result A')])]),
            new Message(Role::Assistant, [new ToolUseBlock('toolB', 'use-B', ['y' => 2])]),
            new Message(Role::User, [new ToolResultBlock('use-B', 'success', [new TextBlock('result B')])]),
            Message::assistant('done'),
        ];
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), messages: $messages));
        $manager->saveSnapshot($agent, true);

        $fresh = new Agent(new AgentConfig(new ScriptedModel([])));
        self::assertTrue($manager->restoreSnapshot($fresh));

        self::assertCount(6, $fresh->messages());
        $toolUses = [];
        $toolResults = [];
        foreach ($fresh->messages() as $index => $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolUseBlock) {
                    $toolUses[$index] = $block->toolUseId;
                }
                if ($block instanceof ToolResultBlock) {
                    $toolResults[$index] = $block->toolUseId;
                }
            }
        }

        // Every toolUse keeps its toolResult partner at the paired index, so no pair
        // is orphaned by the save/restore cycle.
        self::assertSame([1 => 'use-A', 3 => 'use-B'], $toolUses);
        self::assertSame([2 => 'use-A', 4 => 'use-B'], $toolResults);
    }

    public function testRedactionRewritesLegacyPersistedCopies(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('session', $storage);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), messages: [
            new Message(Role::User, [new TextBlock('private-original')], [], 'tracked'),
        ]));
        $historyId = $manager->saveSnapshot($agent);
        self::assertNotNull($historyId);

        // Simulate a copy persisted by an older storage shape: snake_case envelope keys
        // and no conversation_manager_class riding inside data.
        $historyKey = 'session/session/scopes/agent/agent/snapshots/immutable_history/snapshot_' . $historyId . '.json';
        $payload = Json::decodeObject((string) $storage->read($historyKey));
        $legacy = $this->legacyShape($payload);
        $legacyId = $this->freshSnapshotId();
        $storage->write(
            'session/session/scopes/agent/agent/snapshots/immutable_history/snapshot_' . $legacyId . '.json',
            Json::encode($legacy),
        );

        $replacement = new Message(Role::User, [new TextBlock('redacted')], [], 'tracked');
        $agent->setMessages([$replacement]);
        $manager->onRedaction($agent, $replacement);

        foreach ([$historyId, $legacyId] as $id) {
            $stored = (string) $storage->read(
                'session/session/scopes/agent/agent/snapshots/immutable_history/snapshot_' . $id . '.json',
            );
            self::assertStringNotContainsString('private-original', $stored);
            self::assertStringContainsString('redacted', $stored);
        }
    }

    /**
     * @param list<Message> $messages
     */
    private function lastUserText(array $messages): string
    {
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            $message = $messages[$index];
            if ($message->role === Role::User) {
                return $message->text();
            }
        }

        return '';
    }

    /**
     * Re-shape a decoded snapshot payload into the legacy snake_case envelope.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function legacyShape(array $payload): array
    {
        $data = $payload['data'];
        if (is_array($data)) {
            unset($data['conversation_manager_class']);
        }

        return [
            'scope' => $payload['scope'],
            'schema_version' => $payload['schemaVersion'],
            'created_at' => $payload['createdAt'],
            'data' => $data,
            'app_data' => $payload['appData'],
        ];
    }

    private function freshSnapshotId(): string
    {
        return Identifier::uuid7();
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($directory);
    }
}
