<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\MultiAgent\ExecutionSupport;
use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\Swarm;
use Strands\MultiAgent\SwarmHandoff;
use Strands\MultiAgent\SwarmMemberResult;
use Strands\MultiAgent\SwarmResult;
use Strands\Interrupt\Interrupt;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\MultiAgent\PersistentFakeOrchestrator;
use Strands\Tests\Fixtures\MultiAgent\RecordingPlugin;
use Strands\Tests\Fixtures\ScriptedModel;

/**
 * Parity audit of the PHP Swarm against upstream `strands/multiagent/swarm.py` at the catch-up
 * target, focused on the gaps surfaced by the follow-up commits:
 *
 * - `7741ecd2` crash/handoff resume
 * - `8b1f5372` result string formatting
 * - `3d4cf9a1` finalize-before-yield
 * - repeated handoffs and plugin lifecycle
 *
 * All tests are deterministic: scripted models only, an injected clock for the timeout paths, and
 * no network or sleeps.
 */
final class UpstreamSwarmParityTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Gap 1: crash / handoff resume (7741ecd2)
    // ---------------------------------------------------------------------

    /**
     * A handoff naming a member this swarm no longer defines must be dropped whole.
     *
     * The message is written for its target and rendered into that target's prompt, so restoring
     * it would leak another member's work into the new run. Mirrors upstream
     * `test_swarm_resume_sanitizes_removed_nodes_from_restored_state`.
     */
    public function testResumeDropsHandoffTargetingARemovedMember(): void
    {
        $first = $this->agent('first', 'first output');
        $second = $this->agent('second', 'second output');
        $swarm = new Swarm(
            ['first' => $first, 'second' => $second],
            entryMemberId: 'first',
        );
        $swarm->deserializeState($this->resumePayload(
            status: 'executing',
            currentMemberId: 'second',
            path: ['first'],
            memberResults: [
                ['memberId' => 'first', 'status' => 'completed', 'text' => 'first note'],
            ],
            handoffs: [
                [
                    'fromMemberId' => 'first',
                    'toMemberId' => 'removed_node',
                    'message' => 'to removed',
                    'metadata' => [],
                ],
            ],
            shared: [
                'first' => ['finding' => 'surviving_value'],
                'removed_node' => ['removed_key' => 'removed_value'],
            ],
        ));

        $result = $swarm->run('test');

        // `first` is restored as a completed result; the frontier `second` then runs.
        self::assertSame(['first', 'second'], $result->path());
        self::assertStringNotContainsString(
            'to removed',
            $second->messages()[0]->text(),
        );
        self::assertStringNotContainsString(
            'removed_value',
            $second->messages()[0]->text(),
        );
        self::assertStringContainsString(
            'surviving_value',
            $second->messages()[0]->text(),
        );
        self::assertArrayNotHasKey(
            'removed_node',
            $result->shared()->all(),
        );
    }

    /**
     * A frontier naming a removed member is not resumable, so the task restarts from the entry point.
     *
     * Mirrors upstream `test_swarm_resume_missing_frontier_node_resets_to_fresh_run`: the persisted
     * history, results, and pending handoff all belong to a topology that no longer exists.
     */
    public function testFrontierNamingARemovedMemberRestartsFromTheEntryPoint(): void
    {
        $first = $this->agent('first', 'first output');
        $second = $this->agent('second', 'should not execute');
        $swarm = new Swarm(
            ['first' => $first, 'second' => $second],
            entryMemberId: 'first',
            // The entry member completes without handing off, matching an upstream agent that
            // simply does not request one.
            handoffDecider: static fn(): ?SwarmHandoff => null,
        );
        $swarm->deserializeState($this->resumePayload(
            status: 'executing',
            currentMemberId: 'removed_node',
            path: ['removed_node'],
            memberResults: [
                ['memberId' => 'removed_node', 'status' => 'completed', 'text' => 'x'],
            ],
            handoffs: [
                [
                    'fromMemberId' => 'removed_node',
                    'toMemberId' => 'second',
                    'message' => 'message for second',
                    'metadata' => [],
                ],
            ],
            shared: ['removed_node' => ['leftover' => 'leftover']],
        ));

        $result = $swarm->run('fresh task');

        self::assertSame(['first'], $result->path());
        self::assertSame([], $second->messages());
        self::assertSame('fresh task', $first->messages()[0]->text());
        self::assertArrayNotHasKey('removed_node', $result->shared()->all());
    }

    /**
     * An empty frontier resets for a fresh run rather than resuming stale knowledge.
     *
     * Mirrors upstream `_reset_for_fresh_run`, which clears the swarm-owned shared context so a
     * previous run's context does not survive the reset.
     */
    public function testEmptyFrontierClearsSharedContextForAFreshRun(): void
    {
        $first = $this->agent('first', 'first output');
        $second = $this->agent('second', 'second output');
        $swarm = new Swarm(
            ['first' => $first, 'second' => $second],
            entryMemberId: 'first',
        );
        $swarm->deserializeState($this->resumePayload(
            status: 'executing',
            currentMemberId: null,
            path: [],
            shared: ['ghost' => ['leftover' => 'LEFTOVERVALUE']],
        ));

        $result = $swarm->run('fresh task');

        self::assertSame(['first', 'second'], $result->path());
        self::assertStringNotContainsString(
            'LEFTOVERVALUE',
            $second->messages()[0]->text(),
        );
        self::assertArrayNotHasKey('ghost', $result->shared()->all());
    }

    /**
     * A persisted handoff whose target is also the frontier stays pending, so the member runs again.
     *
     * Restore takes the payload literally: a frontier equals its handoff target both when the
     * frontier already satisfies that handoff and when the handoff is merely still owed, and the
     * two are indistinguishable afterwards. Mirrors upstream
     * `test_swarm_resume_honors_a_persisted_handoff_the_frontier_does_not_carry`.
     */
    public function testPersistedHandoffEqualToTheFrontierIsHonoredAsStillPending(): void
    {
        $first = $this->agent('first', 'first output');
        $second = $this->agent('second', 'should not execute');
        $swarm = new Swarm(
            ['first' => $first, 'second' => $second],
            entryMemberId: 'first',
            maxSteps: 6,
        );
        $swarm->deserializeState($this->resumePayload(
            status: 'executing',
            currentMemberId: 'first',
            path: ['first'],
            memberResults: [
                ['memberId' => 'first', 'status' => 'completed', 'text' => 'previous'],
            ],
            handoffs: [
                [
                    'fromMemberId' => 'first',
                    'toMemberId' => 'first',
                    'message' => 'again',
                    'metadata' => [],
                ],
            ],
        ));

        $result = $swarm->run('test');

        self::assertSame('first', $result->path()[0]);
        self::assertSame('first', $result->path()[1]);
        self::assertStringContainsString(
            'again',
            $first->messages()[0]->text(),
        );
    }

    /**
     * A member left mid-flight by a crash is replayed rather than trusted.
     *
     * The restored history ends at a member whose recorded status is not Completed, so that entry
     * is dropped and the member owes its turn again.
     */
    public function testUncommittedMemberIsReplayedOnResume(): void
    {
        $first = $this->agent('first', 'first output');
        $second = $this->agent('second', 'second output');
        $swarm = new Swarm(
            ['first' => $first, 'second' => $second],
            entryMemberId: 'first',
        );
        $swarm->deserializeState($this->resumePayload(
            status: 'executing',
            currentMemberId: 'second',
            path: ['first', 'second'],
            memberResults: [
                ['memberId' => 'first', 'status' => 'completed', 'text' => 'first note'],
                ['memberId' => 'second', 'status' => 'failed', 'text' => 'partial'],
            ],
        ));

        $result = $swarm->run('test');

        // The failed `second` entry is rolled back and its member re-run, so it appears exactly once
        // in the resulting history, now backed by a fresh execution rather than the partial record.
        self::assertSame(['first', 'second'], $result->path());
        self::assertNotSame([], $second->messages());
        self::assertSame('second output', $result->resultFor('second')?->text());
    }

    /**
     * Terminal checkpoints start fresh each time; previous history cannot exhaust the step budget.
     */
    public function testRepeatedSerializeDeserializeAtACompletedRunIsAFixedPoint(): void
    {
        $first = $this->agent('solo', 'solo note');
        $swarm = new Swarm(['solo' => $first], entryMemberId: 'solo', maxSteps: 2);
        $result = $swarm->run('test');

        $snapshot = $swarm->serializeState($result);
        for ($generation = 0; $generation < 3; $generation++) {
            $restored = new Swarm(
                ['solo' => $this->agent('solo', 'fresh solo')],
                entryMemberId: 'solo',
                maxSteps: 2,
            );
            $restored->deserializeState($snapshot);
            $replayed = $restored->run('test');

            self::assertSame(MultiAgentStatus::Completed, $replayed->status());
            self::assertSame(['solo'], $replayed->path());
            self::assertSame('fresh solo', $replayed->text());
            self::assertSame(1, $replayed->executionCount);

            $snapshot = $restored->serializeState($replayed);
            self::assertSame(['solo'], $snapshot['path']);
        }
    }

    /**
     * A completed run restores to a fresh entry invocation, matching upstream
     * `test_swarm_resume_after_completion_starts_clean_run`.
     */
    public function testCompletedRunRestartsFromEntryPoint(): void
    {
        $first = $this->agent('first', 'first output');
        $second = $this->agent('second', 'should not execute');
        $swarm = new Swarm(
            ['first' => $first, 'second' => $second],
            entryMemberId: 'first',
        );
        $result = $swarm->run('test');
        $state = $swarm->serializeState($result);

        $restoredFirst = $this->agent('first', 'fresh first');
        $restoredSecond = $this->agent('second', 'fresh second');
        $restored = new Swarm(
            ['first' => $restoredFirst, 'second' => $restoredSecond],
            entryMemberId: 'first',
        );
        $restored->deserializeState($state);
        $replayed = $restored->run('ignored');

        self::assertSame(MultiAgentStatus::Completed, $replayed->status());
        self::assertSame($result->path(), $replayed->path());
        self::assertSame('fresh second', $replayed->text());
        self::assertSame('ignored', $restoredFirst->messages()[0]->text());
        self::assertCount(2, $restoredSecond->messages());
    }

    // ---------------------------------------------------------------------
    // Gap 2: repeated handoffs
    // ---------------------------------------------------------------------

    /**
     * A member handing off more than once yields a FAILED result, not an exception.
     *
     * Upstream `SwarmState.should_continue` reports the limit as a FAILED result carrying the
     * reason rather than raising, so a self-handoff loop terminates like every other limit.
     */
    public function testRepeatedSelfHandoffsFailWithTheUpstreamReason(): void
    {
        $solo = $this->agent('solo', 'solo note');
        $swarm = new Swarm(
            ['solo' => $solo],
            entryMemberId: 'solo',
            maxSteps: 3,
            handoffDecider: static fn(
                $result,
                $context,
            ): SwarmHandoff => new SwarmHandoff(
                fromMemberId: $context->currentMemberId,
                toMemberId: $context->currentMemberId,
                message: 'again',
            ),
        );

        $result = $swarm->run('test');

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertSame('Max handoffs reached: 3', $result->failureReason());
        self::assertSame(['solo', 'solo', 'solo'], $result->path());
    }

    /**
     * Two handoff requests inside a single turn collapse to the last one, as upstream does.
     *
     * Upstream `_handle_handoff` overwrites `handoff_node`, so the later request wins and only one
     * handoff is recorded for the turn.
     */
    public function testRepeatedHandoffRequestsInOneTurnKeepTheLastHandoff(): void
    {
        $alpha = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse(
                    'handoff_to_agent',
                    'h1',
                    '{"agent_name":"beta","message":"first ask"}',
                ),
                Events::toolUse(
                    'handoff_to_agent',
                    'h2',
                    '{"agent_name":"beta","message":"second ask"}',
                ),
                Events::text('alpha done'),
            ]),
            name: 'alpha',
            id: 'alpha',
        ));
        $beta = $this->agent('beta', 'beta done');
        $swarm = new Swarm(
            ['alpha' => $alpha, 'beta' => $beta],
            entryMemberId: 'alpha',
            maxSteps: 5,
        );

        $result = $swarm->run('go');

        self::assertSame(['alpha', 'beta'], $result->path());
        self::assertCount(1, $result->handoffs);
        self::assertSame('second ask', $result->handoffs[0]->message);
    }

    /**
     * A member that hands off is recorded once, and its handoff message reaches the target.
     *
     * Mirrors upstream `test_swarm_handoff_functionality` and
     * `test_swarm_stream_closed_at_node_stop_event_keeps_committed_turn`.
     */
    public function testCommittedHandoffCarriesItsMessageToTheTarget(): void
    {
        $alpha = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse(
                    'handoff_to_agent',
                    'h1',
                    '{"agent_name":"beta","message":"message for beta"}',
                ),
                Events::text('alpha done'),
            ]),
            name: 'alpha',
            id: 'alpha',
        ));
        $beta = $this->agent('beta', 'beta done');
        $swarm = new Swarm(
            ['alpha' => $alpha, 'beta' => $beta],
            entryMemberId: 'alpha',
        );

        $result = $swarm->run('go');

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(['alpha', 'beta'], $result->path());
        self::assertStringContainsString(
            'message for beta',
            $beta->messages()[0]->text(),
        );
    }

    // ---------------------------------------------------------------------
    // Gap 3: result string formatting (8b1f5372)
    // ---------------------------------------------------------------------

    /**
     * A swarm result renders as `<memberId>: <text>` lines, joined by newlines.
     *
     * Mirrors upstream `MultiAgentResult.__str__` priority 2.
     */
    public function testSwarmResultRendersMemberPrefixedLines(): void
    {
        $first = new PersistentFakeOrchestrator('writer', 'Test response');
        $result = (new Swarm(['writer' => $first], entryMemberId: 'writer'))
            ->run('test');

        self::assertSame('writer: Test response', (string) $result);
    }

    /**
     * A member result delegates its string form to the inner result.
     *
     * Mirrors upstream `NodeResult.__str__`.
     */
    public function testSwarmMemberResultDelegatesToTheInnerResult(): void
    {
        $member = new SwarmMemberResult(
            memberId: 'writer',
            agent: $this->agent('writer', 'Hello world'),
            result: ExecutionSupport::syntheticAgentResult(
                'Hello world',
            ),
        );

        self::assertSame('Hello world', (string) $member);
    }

    /**
     * Members whose text is empty are skipped rather than rendered as bare prefixes.
     *
     * Mirrors upstream `test_multi_agent_result_str_skips_empty_node_strings`.
     */
    public function testSwarmResultSkipsMembersWithEmptyText(): void
    {
        $swarm = new Swarm(
            [
                'empty' => new PersistentFakeOrchestrator('empty', ''),
                'content' => new PersistentFakeOrchestrator('content', 'Has content'),
            ],
            entryMemberId: 'empty',
            handoffDecider: static fn(
                $result,
                $context,
            ): SwarmHandoff => new SwarmHandoff(
                fromMemberId: $context->currentMemberId,
                toMemberId: 'content',
                message: 'continue',
            ),
        );

        $result = $swarm->run('test');

        self::assertStringNotContainsString('empty:', (string) $result);
        self::assertStringContainsString('content: Has content', (string) $result);
    }

    /**
     * Interrupts outrank node results in the string form.
     *
     * Mirrors upstream `MultiAgentResult.__str__` priority 1 and
     * `test_multi_agent_result_str_with_interrupts`.
     */
    public function testSwarmResultStringPrioritizesInterrupts(): void
    {
        $interrupt = new Interrupt(
            id: 'int-1',
            name: 'approval',
            reason: 'needs review',
        );
        $result = new SwarmResult(
            results: [
                new SwarmMemberResult(
                    memberId: 'node',
                    agent: $this->agent('node', 'should not appear'),
                    result: ExecutionSupport::syntheticAgentResult(
                        'should not appear',
                        MultiAgentStatus::Interrupted,
                        [$interrupt],
                    ),
                    status: MultiAgentStatus::Interrupted,
                ),
            ],
            status: MultiAgentStatus::Interrupted,
        );

        $rendered = (string) $result;

        self::assertStringContainsString('approval', $rendered);
        self::assertStringContainsString('int-1', $rendered);
        self::assertStringNotContainsString('should not appear', $rendered);
    }

    /**
     * User-owned whitespace survives; only the framework separator is absent.
     *
     * Upstream removes exactly one trailing newline that `AgentResult.__str__` appends as a
     * separator, preserving leading indentation, markdown hard-breaks, and payload trailing
     * newlines. PHP appends no such separator, so the payload must survive verbatim. Mirrors
     * `test_multi_agent_result_str_preserves_payload_whitespace` and
     * `test_multi_agent_result_str_whitespace_exact_output`.
     */
    public function testSwarmResultStringPreservesPayloadWhitespace(): void
    {
        $text = "  line1  \nline2\n";
        $result = new SwarmResult(
            results: [
                new SwarmMemberResult(
                    memberId: 'node',
                    agent: $this->agent('node', $text),
                    result: ExecutionSupport::syntheticAgentResult(
                        $text,
                    ),
                ),
            ],
        );

        self::assertSame("node:   line1  \nline2\n", (string) $result);
    }

    /**
     * A nested swarm result renders recursively.
     *
     * Mirrors upstream `test_node_result_str_with_nested_multiagent`.
     */
    public function testNestedSwarmResultRendersRecursively(): void
    {
        $inner = new SwarmResult(
            results: [
                new SwarmMemberResult(
                    memberId: 'inner_node',
                    agent: $this->agent('inner_node', 'Nested response'),
                    result: ExecutionSupport::syntheticAgentResult(
                        'Nested response',
                    ),
                ),
            ],
        );

        $outer = new SwarmResult(
            results: [
                new SwarmMemberResult(
                    memberId: 'outer',
                    agent: $this->agent('outer', 'outer'),
                    result: $inner,
                ),
            ],
        );

        self::assertStringContainsString(
            'inner_node: Nested response',
            (string) $outer,
        );
    }

    // ---------------------------------------------------------------------
    // Gap 4: plugin lifecycle
    // ---------------------------------------------------------------------

    /**
     * A swarm plugin is initialized once per swarm, not once per member or invocation.
     *
     * Upstream `_MultiAgentPluginRegistry.add_and_init` runs at orchestrator construction; the
     * execution loop never re-initializes. Mirrors upstream `test_swarm_initializes_plugins`.
     */
    public function testPluginIsInitializedOnceForTheSwarmNotPerMember(): void
    {
        $plugin = new RecordingPlugin('monitoring');
        $swarm = new Swarm(
            [
                'first' => new PersistentFakeOrchestrator('first', 'first output'),
                'second' => new PersistentFakeOrchestrator('second', 'second output'),
            ],
            entryMemberId: 'first',
            maxSteps: 4,
            plugins: [$plugin],
        );

        $result = $swarm->run('go');

        self::assertSame(1, $plugin->initializations);
        self::assertSame(['first', 'second'], $result->path());
        // The plugin's hooks still fire for every member the swarm drives.
        self::assertSame(2, $plugin->observedCalls);
    }

    /**
     * Initialization is not repeated across invocations of the same swarm.
     *
     * A second `run()` on the same orchestrator must not re-attach the plugin.
     */
    public function testPluginIsNotReinitializedAcrossInvocations(): void
    {
        $plugin = new RecordingPlugin('monitoring');
        $swarm = new Swarm(
            [
                'first' => new PersistentFakeOrchestrator('first', 'first output'),
                'second' => new PersistentFakeOrchestrator('second', 'second output'),
            ],
            entryMemberId: 'first',
            plugins: [$plugin],
        );

        $swarm->run('first run');
        $swarm->run('second run');

        self::assertSame(1, $plugin->initializations);
    }

    /**
     * Plugin hooks coexist with hooks registered through the public API.
     *
     * Mirrors upstream `test_swarm_plugins_coexist_with_hooks`.
     */
    public function testPluginHooksCoexistWithDirectHooks(): void
    {
        $plugin = new RecordingPlugin('monitoring');
        $direct = [];
        $swarm = new Swarm(
            ['solo' => new PersistentFakeOrchestrator('solo', 'solo output')],
            entryMemberId: 'solo',
            plugins: [$plugin],
        );
        $swarm->addHook(
            'multiAgentNodeStart',
            static function (MultiAgentEvent $event) use (&$direct): void {
                $direct[] = $event->type;
            },
        );

        $swarm->run('go');

        self::assertCount(1, $direct);
        self::assertCount(1, $plugin->observed);
    }

    /**
     * Two plugins sharing a name cannot be attached to the same swarm.
     *
     * Mirrors upstream `test_swarm_duplicate_plugin_raises_error`.
     */
    public function testDuplicatePluginNamesAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already registered');

        new Swarm(
            ['solo' => new PersistentFakeOrchestrator('solo', 'solo output')],
            entryMemberId: 'solo',
            plugins: [
                new RecordingPlugin('monitoring'),
                new RecordingPlugin('monitoring'),
            ],
        );
    }

    /**
     * A member agent's own plugins are initialized once by the agent, not once per swarm step.
     *
     * The swarm drives members through their public entry points, so it must not reach into a
     * member's plugin lifecycle.
     */
    public function testMemberAgentPluginsAreInitializedOnceByTheMember(): void
    {
        $counter = new class implements Plugin, RuntimePlugin {
            public int $inits = 0;

            public function name(): string
            {
                return 'counter';
            }

            public function decorateModel(Model $model): Model
            {
                return $model;
            }

            public function initialize(Agent $agent): void
            {
                $this->inits++;
            }
        };

        $first = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('first output')]),
            name: 'first',
            id: 'first',
            plugins: [$counter],
        ));
        $swarm = new Swarm(
            [
                'first' => $first,
                'second' => new PersistentFakeOrchestrator('second', 'second output'),
            ],
            entryMemberId: 'first',
            plugins: [],
        );

        $swarm->run('go');
        $swarm->run('go again');

        self::assertSame(1, $counter->inits);
    }

    // ---------------------------------------------------------------------
    // Gap 5: finalize-before-yield (3d4cf9a1)
    // ---------------------------------------------------------------------

    /**
     * The after-invocation hook runs exactly once, before the terminal result is yielded.
     *
     * Upstream `3d4cf9a1` moved the terminal result yield past the invocation teardown, so a
     * consumer reacting to the result observes an already-finalized invocation.
     */
    public function testAfterInvocationFinalizesBeforeTheTerminalResultIsYielded(): void
    {
        $swarm = new Swarm(
            [
                'first' => new PersistentFakeOrchestrator('first', 'first output'),
                'second' => new PersistentFakeOrchestrator('second', 'second output'),
            ],
            entryMemberId: 'first',
        );
        $observed = [];
        $swarm->addHook('*', static function (MultiAgentEvent $event) use (
            &$observed,
        ): void {
            $observed[] = $event->type;
        });

        $stream = $swarm->stream('go');
        foreach ($stream as $event) {
            self::assertInstanceOf(MultiAgentEvent::class, $event);
        }
        $result = $stream->getReturn();

        $afterIndex = array_search('multiAgentAfterInvocation', $observed, true);
        $resultIndex = array_search('multiAgentResult', $observed, true);

        self::assertIsInt($afterIndex);
        self::assertIsInt($resultIndex);
        self::assertLessThan($resultIndex, $afterIndex);
        self::assertSame(1, count(array_filter(
            $observed,
            static fn(string $type): bool => $type === 'multiAgentAfterInvocation',
        )));
        self::assertSame(MultiAgentStatus::Completed, $result->status());
    }

    /**
     * The after-invocation hook fires exactly once on a failing run too.
     *
     * Mirrors upstream `test_graph_after_hook_receives_state_on_error`: cleanup runs whether the
     * invocation succeeded or failed.
     */
    public function testAfterInvocationFiresExactlyOnceOnFailure(): void
    {
        $plugin = new RecordingPlugin('monitoring', ['multiAgentAfterInvocation']);
        $swarm = new Swarm(
            ['solo' => new PersistentFakeOrchestrator('solo', 'solo output')],
            entryMemberId: 'solo',
            maxSteps: 1,
            handoffDecider: static fn(
                $result,
                $context,
            ): SwarmHandoff => new SwarmHandoff(
                fromMemberId: $context->currentMemberId,
                toMemberId: $context->currentMemberId,
                message: 'again',
            ),
            plugins: [$plugin],
        );

        $stream = $swarm->stream('go');
        foreach ($stream as $_event) {
        }
        $result = $stream->getReturn();

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertSame(1, $plugin->observedCalls);
    }

    /**
     * The terminal result is still the last event of a successful stream.
     */
    public function testTerminalResultIsTheLastStreamEvent(): void
    {
        $swarm = new Swarm(
            ['solo' => new PersistentFakeOrchestrator('solo', 'solo output')],
            entryMemberId: 'solo',
        );

        $stream = $swarm->stream('go');
        $last = null;
        foreach ($stream as $event) {
            $last = $event;
        }
        $stream->getReturn();

        self::assertInstanceOf(MultiAgentEvent::class, $last);
        self::assertSame('multiAgentResult', $last->type);
    }

    // ---------------------------------------------------------------------
    // Supporting invariants
    // ---------------------------------------------------------------------

    /**
     * A restored payload round-trips through serialize without losing shared knowledge.
     *
     * Mirrors upstream `test_swarm_serialize_deserialize_serialize_preserves_state`.
     */
    public function testSerializeRoundTripPreservesSharedContextAndHandoffs(): void
    {
        $swarm = new Swarm(
            [
                'first' => new PersistentFakeOrchestrator('first', 'first output'),
                'second' => new PersistentFakeOrchestrator('second', 'second output'),
            ],
            entryMemberId: 'first',
        );
        $result = $swarm->run('go');

        $first = $swarm->serializeState($result);
        // The upstream round-trip guarantee applies to resumable state, not a terminal run.
        $first['status'] = 'executing';
        $first['currentMemberId'] = 'second';
        $first['readyMemberIds'] = ['second'];
        $restored = new Swarm(
            [
                'first' => new PersistentFakeOrchestrator('first', 'unused'),
                'second' => new PersistentFakeOrchestrator('second', 'unused'),
            ],
            entryMemberId: 'first',
        );
        $restored->deserializeState($first);
        $second = $restored->serializeState();

        self::assertSame($first['shared'], $second['shared']);
        self::assertSame($first['handoffs'], $second['handoffs']);
        self::assertSame($first['path'], $second['path']);
    }

    /**
     * A payload naming a different swarm is rejected.
     */
    public function testDeserializeRejectsAForeignSwarmPayload(): void
    {
        $swarm = new Swarm(
            ['solo' => new PersistentFakeOrchestrator('solo', 'solo output')],
            entryMemberId: 'solo',
            swarmId: 'swarm-a',
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Swarm state id mismatch');

        $swarm->deserializeState([
            'type' => 'swarm',
            'id' => 'swarm-b',
            'status' => 'pending',
        ]);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Build a persisted swarm payload.
     *
     * @param list<string> $path
     * @param list<array<string, mixed>> $memberResults
     * @param list<array<string, mixed>> $handoffs
     * @param array<string, mixed> $shared
     * @return array<string, mixed>
     */
    private function resumePayload(
        string $status,
        ?string $currentMemberId,
        array $path,
        array $memberResults = [],
        array $handoffs = [],
        array $shared = [],
    ): array {
        return [
            'type' => 'swarm',
            'id' => 'swarm',
            'status' => $status,
            'entryMemberId' => 'first',
            'currentMemberId' => $currentMemberId,
            'readyMemberIds' => $currentMemberId === null ? [] : [$currentMemberId],
            'path' => $path,
            'members' => ['first', 'second'],
            'memberResults' => $memberResults,
            'results' => $memberResults,
            'handoffs' => $handoffs,
            'sharedContext' => [],
            'interrupts' => [],
            'shared' => $shared,
            'reason' => null,
        ];
    }

    private function agent(string $id, string $text): Agent
    {
        return new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text($text)]),
            name: $id,
            id: $id,
        ));
    }
}
