<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\NullCancellation;
use Generator;
use Strands\Agent\Agent;
use Strands\Agent\CancellationSignal;
use Strands\Agent\InvocationContext;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Snapshot;
use Strands\Messages\ContentBlock;
use Strands\Runtime\CancellationBridge;
use Strands\Runtime\ExecutionDeadline;
use Strands\Session\SnapshotSessionManager;
use Strands\Telemetry\CurrentContext;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final readonly class Swarm implements MultiAgentOrchestrator
{
    /** @var array<string, Agent|MultiAgentOrchestrator> */
    private array $agents;

    /** @var (\Closure(SwarmMemberResult, SwarmContext): ?SwarmHandoff)|null */
    private ?\Closure $handoffDecider;

    private string $entryMemberId;

    public int $maxSteps;

    /** @var array<string, Snapshot|null> */
    private array $agentSnapshots;

    private MultiAgentHookRegistry $hooks;

    private ?float $nodeTimeout;

    private ?float $overallTimeout;

    private bool $resetOnRevisit;

    private int $repetitiveHandoffDetectionWindow;

    private int $repetitiveHandoffMinUniqueMembers;

    private SharedContext $initialSharedContext;

        /**
         * Pristine copy of the constructor-seeded shared context.
         *
         * A restored payload overwrites `initialSharedContext`, but a reset-to-fresh-run must start from
         * what this instance was built with rather than from the previous run's knowledge, matching
         * upstream `_reset_for_fresh_run` clearing the swarm-owned shared context.
         */
    private SharedContext $seedSharedContext;

    private bool $injectCoordinationTools;

    private RestoredMultiAgentState $restoredState;

    private LatestRunState $latestRunState;

    /** @var \ArrayObject<int, string|ContentBlock|list<ContentBlock|array<string, mixed>>> */
    private \ArrayObject $currentTask;

    /**
     * @param list<Agent|MultiAgentOrchestrator>|array<string, Agent|MultiAgentOrchestrator> $agents
     * @param (callable(SwarmMemberResult, SwarmContext): ?SwarmHandoff)|null $handoffDecider
     * @param list<MultiAgentPlugin> $plugins Orchestrator-level plugins, initialized once per swarm
     *     rather than once per member or per invocation.
     * @param array<string, bool|int|float|string|null> $traceAttributes
     */
    public function __construct(
        array $agents,
        ?string $entryMemberId = null,
        int $maxSteps = 50,
        ?callable $handoffDecider = null,
        private string $swarmId = "swarm",
        private string $swarmName = "Swarm",
        private ?string $swarmDescription = null,
        ?float $nodeTimeout = null,
        ?float $overallTimeout = null,
        ?float $executionTimeout = null,
        bool $resetOnRevisit = false,
        int $repetitiveHandoffDetectionWindow = 0,
        int $repetitiveHandoffMinUniqueMembers = 0,
        int $repetitiveHandoffMinUniqueAgents = 0,
        ?SharedContext $sharedContext = null,
        bool $injectCoordinationTools = true,
        private ?int $maxHandoffs = null,
        ?int $maxIterations = null,
        array $plugins = [],
        private readonly ?SnapshotSessionManager $sessionManager = null,
        private array $traceAttributes = [],
    ) {
        if ($agents === []) {
            throw new \InvalidArgumentException(
                "Swarm requires at least one agent.",
            );
        }

        $effectiveMaxSteps = $maxIterations ?? ($maxHandoffs ?? $maxSteps);
        if ($effectiveMaxSteps < 1) {
            throw new \InvalidArgumentException(
                "Swarm max steps must be greater than zero.",
            );
        }

        if ($this->swarmId === "") {
            throw new \InvalidArgumentException(
                "Swarm id must be a non-empty string.",
            );
        }

        if ($this->swarmName === "") {
            throw new \InvalidArgumentException(
                "Swarm name must be a non-empty string.",
            );
        }

        $overallTimeout ??= $executionTimeout;
        $this->assertTimeout($nodeTimeout, "Swarm node timeout");
        $this->assertTimeout($overallTimeout, "Swarm overall timeout");
        if ($maxHandoffs !== null && $maxHandoffs < 1) {
            throw new \InvalidArgumentException('Swarm max handoffs must be greater than zero.');
        }
        $this->assertNonNegative(
            $repetitiveHandoffDetectionWindow,
            "Swarm repetitive handoff detection window",
        );
        $effectiveMinUnique =
            $repetitiveHandoffMinUniqueAgents > 0
                ? $repetitiveHandoffMinUniqueAgents
                : $repetitiveHandoffMinUniqueMembers;
        $this->assertNonNegative(
            $effectiveMinUnique,
            "Swarm repetitive handoff minimum unique members",
        );

        $normalizedAgents = [];
        foreach ($agents as $id => $agent) {
            if (
                !$agent instanceof Agent &&
                !$agent instanceof MultiAgentOrchestrator
            ) {
                throw new \InvalidArgumentException(
                    "Swarm members must be Agent or MultiAgentOrchestrator instances.",
                );
            }

            $memberId = is_string($id)
                ? $id
                : ExecutionSupport::executorId($agent);
            if ($memberId === "") {
                throw new \InvalidArgumentException(
                    "Swarm member id must be a non-empty string.",
                );
            }

            if (isset($normalizedAgents[$memberId])) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'Swarm member "%s" is already registered.',
                        $memberId,
                    ),
                );
            }

            $normalizedAgents[$memberId] = $agent;
        }

        $entryMemberId ??= array_key_first($normalizedAgents);
        if (
            $entryMemberId === null ||
            !isset($normalizedAgents[$entryMemberId])
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Swarm entry member "%s" is not registered.',
                    (string) $entryMemberId,
                ),
            );
        }

        $snapshots = [];
        foreach ($normalizedAgents as $id => $executor) {
            $snapshots[$id] = ExecutionSupport::snapshot($executor);
        }

        $this->agents = $normalizedAgents;
        $this->entryMemberId = $entryMemberId;
        $this->maxSteps = $effectiveMaxSteps;
        $this->handoffDecider =
            $handoffDecider === null
                ? null
                : \Closure::fromCallable($handoffDecider);
        $this->agentSnapshots = $snapshots;
        $this->hooks = new MultiAgentHookRegistry();
        $this->nodeTimeout = $nodeTimeout;
        $this->overallTimeout = $overallTimeout;
        $this->resetOnRevisit = $resetOnRevisit;
        $this->repetitiveHandoffDetectionWindow = $repetitiveHandoffDetectionWindow;
        $this->repetitiveHandoffMinUniqueMembers = $effectiveMinUnique;
        $this->initialSharedContext =
            $sharedContext?->copy() ?? new SharedContext();
        $this->seedSharedContext = $this->initialSharedContext->copy();
        $this->injectCoordinationTools = $injectCoordinationTools;
        $this->restoredState = new RestoredMultiAgentState();
        $this->latestRunState = new LatestRunState();
        $this->currentTask = new \ArrayObject();

        foreach ($plugins as $plugin) {
            if (!$plugin instanceof MultiAgentPlugin) {
                throw new \InvalidArgumentException(
                    "Swarm plugins must implement MultiAgentPlugin.",
                );
            }

            $this->hooks->addPlugin($plugin, $this);
        }

        // The snapshot session manager wires its hooks at this init point, mirroring
        // upstream's MultiAgentInitializedEvent registration on the swarm's hook registry.
        if ($this->sessionManager !== null) {
            $this->hooks->addPlugin($this->sessionManager, $this);
        }
    }

    public static function fromAgents(
        Agent|MultiAgentOrchestrator ...$agents,
    ): self {
        return new self(array_values($agents));
    }

    public function id(): string
    {
        return $this->swarmId;
    }

    public function name(): string
    {
        return $this->swarmName;
    }

    public function description(): ?string
    {
        return $this->swarmDescription;
    }

    /** @return array<string, Agent|MultiAgentOrchestrator> */
    public function agents(): array
    {
        return $this->agents;
    }

    public function sharedContext(): SharedContext
    {
        return $this->initialSharedContext->copy();
    }

    /**
     * @param callable(MultiAgentEvent): mixed $callback
     * @return callable(): void
     */
    public function addHook(string $eventType, callable $callback): callable
    {
        return $this->hooks->add($eventType, $callback);
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function run(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): SwarmResult {
        $stream = $this->stream($input, $options);
        foreach ($stream as $_event) {
        }

        return $stream->getReturn();
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, SwarmResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        return yield from CurrentContext::isolateStream(MultiAgentTelemetry::stream(
            'invoke_swarm',
            $input,
            $this->traceAttributes,
            $this->streamInvocation($input, $options),
        ));
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, SwarmResult>
     */
    private function streamInvocation(string|ContentBlock|array $input, ?InvokeOptions $options): Generator
    {
        $responses = ExecutionSupport::interruptResponses($input);
        // Lifecycle hooks run before the run consumes restored state, mirroring upstream
        // `5d5ffd2b`: the before-invocation event is dispatched before the orchestrator reads
        // its in-memory state, so a snapshot session manager restores the persisted state
        // lazily on this first invocation and the resume machinery applies it (together with
        // the caller's interrupt response) instead of starting from scratch.
        yield $this->event("multiAgentBeforeInvocation", [
            "type" => "swarm",
            "id" => $this->swarmId,
            "input" => $responses === null ? ExecutionSupport::inputToText($input) : '',
            "restored" => $this->restoredState->payload() !== null,
        ]);

        $restored = $this->restoredState->payload();
        if ($responses !== null) {
            $restored ??= $this->serializeState();
            if ($this->restoredFrontier($restored) === null) {
                throw new \LogicException('The interrupted swarm member is unavailable.');
            }
            ExecutionSupport::restoreInterruptedExecutors($this->agents, $restored, $responses);
            $input = ExecutionSupport::restoreInput($restored['currentInput'] ?? null, '');
        }
        $this->restoredState->clear();
        $savedContext = $restored['invocationContext'] ?? null;
        $options = ExecutionSupport::sharedRequestOptions(
            $options,
            is_array($savedContext) ? InvocationContext::restoreState($savedContext) : null,
        );
        $this->currentTask->offsetSet(0, $input);
        if ($restored === null) {
            $this->latestRunState->clear();
        }
        $history = $this->restoredSwarmHistory($restored);
        $sharedOutputs = $this->restoredSharedOutputs($restored, $history);
        $shared = $this->restoredSharedContext($restored) ?? $this->seedSharedContext->copy();
        $handoffs = $this->restoredHandoffs($restored);
        $previousHandoff =
            $handoffs === [] ? null : $handoffs[count($handoffs) - 1];


        // A frontier naming a member this swarm no longer defines is not resumable: the persisted
        // history, results, and handoff all describe a topology that no longer exists, so restoring
        // a surviving member would hand it another member's work. Fall back to a fresh run and drop
        // the stale shared context rather than rendering it into the new run's prompts.
        $frontier = $this->restoredFrontier($restored);
        if ($restored !== null && $frontier === null) {
            $restored = null;
            $history = [];
            $sharedOutputs = [];
            $handoffs = [];
            $previousHandoff = null;
            $shared = $this->seedSharedContext->copy();
        }

        $currentMemberId =
            $frontier ??
            $this->restoredCurrentMemberId(
                $restored,
                $history,
                $previousHandoff,
            );
        if (
            $history !== [] &&
            $history[count($history) - 1]->memberId === $currentMemberId &&
            $history[count($history) - 1]->status() !==
                MultiAgentStatus::Completed
        ) {
            array_pop($history);
        }

        $visited = [];
        foreach ($history as $memberResult) {
            $visited[$memberResult->memberId] = true;
        }
        $startedAt = microtime(true);
        $accounting = AccountingSnapshot::fromArray($restored);
        $deadline = $this->overallTimeout === null ? null : new ExecutionDeadline($this->overallTimeout);
        $caller = $options->cancellationSignal === null ? null : new CancellationBridge($options->cancellationSignal);
        $abort = new CompositeCancellation(
            $deadline?->cancellation() ?? new NullCancellation(),
            $caller?->cancellation() ?? new NullCancellation(),
        );

        for ($step = count($history); $step < $this->maxSteps; $step++) {
            $reason = $this->repetitiveHandoffReason($history);
            if ($reason !== null) {
                return yield from $this->finish(
                    $history,
                    $sharedOutputs,
                    $handoffs,
                    MultiAgentStatus::Failed,
                    $reason,
                    $shared,
                    $accounting,
                    $startedAt,
                    $options->invocationContext,
                    $this->event("multiAgentRepetitiveHandoff", [
                        "reason" => $reason,
                    ]),
                );
            }

            $reason = $this->cancellationReason($abort, $options->cancellationSignal, $startedAt);
            if ($reason !== null) {
                if ($history === []) {
                    $history[] = new SwarmMemberResult(
                        $currentMemberId,
                        $this->agents[$currentMemberId],
                        ExecutionSupport::syntheticAgentResult($reason, MultiAgentStatus::Failed),
                        MultiAgentStatus::Failed,
                    );
                }
                return yield from $this->finish(
                    $history,
                    $sharedOutputs,
                    $handoffs,
                    MultiAgentStatus::Failed,
                    $reason,
                    $shared,
                    $accounting,
                    $startedAt,
                    $options->invocationContext,
                    $this->event($options->cancellationSignal?->isCancelled() ? 'multiAgentCancelled' : 'multiAgentTimeout', [
                        "scope" => "overall",
                        "reason" => $reason,
                    ]),
                );
            }

            if ($this->resetOnRevisit && isset($visited[$currentMemberId])) {
                ExecutionSupport::restoreSnapshot(
                    $this->agents[$currentMemberId],
                    $this->agentSnapshots[$currentMemberId] ?? null,
                );
                yield $this->event("multiAgentNodeReset", [
                    "memberId" => $currentMemberId,
                    "nodeId" => $currentMemberId,
                ]);
            }

            $visited[$currentMemberId] = true;
            $context = new SwarmContext(
                originalInput: $input,
                currentMemberId: $currentMemberId,
                availableMemberIds: array_keys($this->agents),
                history: $history,
                sharedContext: $sharedOutputs,
                previousHandoff: $previousHandoff,
                shared: $shared,
            );
            $memberInput = $this->buildMemberInput($context);
            $agent = $this->agents[$currentMemberId];
            $requestedHandoff = null;
            $memberOptions = ExecutionSupport::mergeOptionsWithTools(
                $agent,
                $options,
                $this->injectCoordinationTools
                    ? $this->coordinationTools(
                        $context,
                        $shared,
                        $requestedHandoff,
                    )
                    : [],
            ) ?? $options;

            yield $this->event("multiAgentBeforeNode", [
                "memberId" => $currentMemberId,
                "nodeId" => $currentMemberId,
                "step" => $step + 1,
            ]);
            yield $this->event("multiAgentNodeStart", [
                "memberId" => $currentMemberId,
                "nodeId" => $currentMemberId,
                "nodeType" => $this->executorType($agent),
                "step" => $step + 1,
            ]);

            $beforeAccounting = AccountingSnapshot::before($agent);
            $memberResponses = $responses;
            $responses = null;
            $worker = static function (CancellationSignal $signal) use ($agent, $memberInput, $memberOptions, $memberResponses): Generator {
                return yield from ExecutionSupport::stream($agent, $memberInput, $memberOptions->withCancellationSignal($signal), $memberResponses);
            };
            $executionStream = NodeStreams::stream([$currentMemberId => $worker], $this->nodeTimeout, $abort);
            $outcome = null;
            try {
                foreach ($executionStream as $event) {
                    if ($event instanceof NodeExecution) {
                        $outcome = $event;
                        continue;
                    }
                    yield $this->event('multiAgentNodeStream', [
                        'memberId' => $currentMemberId, 'nodeId' => $currentMemberId, 'event' => $event,
                    ]);
                }
            } catch (CancelledException $error) {
                if ($this->cancellationReason($abort, $options->cancellationSignal, $startedAt) === null) {
                    throw $error;
                }
            } finally {
                unset($executionStream);
            }

            $overallReason = $this->cancellationReason($abort, $options->cancellationSignal, $startedAt);
            $reason = $overallReason ?? ($outcome?->timedOut ? $this->nodeTimeoutReason($currentMemberId) : null);
            $elapsed = $outcome->seconds ?? microtime(true) - $startedAt;
            $execution = $outcome?->result;
            $error = null;
            if ($execution !== null) {
                $accounting = $accounting->plus(AccountingSnapshot::fromResult($execution, $beforeAccounting));
            } elseif ($reason === null) {
                $error = $outcome->error ?? new \RuntimeException(sprintf('Swarm member "%s" ended without a result.', $currentMemberId));
                $reason = $error->getMessage();
            }
            $execution ??= ExecutionSupport::syntheticAgentResult($reason ?? '', MultiAgentStatus::Failed);
            $status = $reason === null ? ExecutionSupport::resultStatus($execution) : MultiAgentStatus::Failed;

            $memberResult = new SwarmMemberResult(
                memberId: $currentMemberId,
                agent: $agent,
                result: $execution,
                status: $status,
            );
            $history[] = $memberResult;
            $sharedOutputs[$currentMemberId] = $memberResult->text();
            $shared->addContext(
                $currentMemberId,
                "output",
                $memberResult->text(),
            );

            // Commit the mid-run state before the node-stop event so lifecycle hooks
            // (snapshot session persistence under the "node" strategy) capture live
            // state rather than a stale or empty serialization.
            $this->latestRunState->record(
                $this->result(
                    $history,
                    $sharedOutputs,
                    $handoffs,
                    MultiAgentStatus::Executing,
                    null,
                    $shared,
                    $accounting,
                    $startedAt,
                    $options->invocationContext,
                ),
            );

            yield $this->event("multiAgentNodeStop", [
                "memberId" => $currentMemberId,
                "nodeId" => $currentMemberId,
                "status" => $memberResult->status()->value,
                "elapsedSeconds" => $elapsed,
                "result" => $memberResult,
                "reason" => $reason,
            ]);
            yield $this->event("multiAgentAfterNode", [
                "memberId" => $currentMemberId,
                "nodeId" => $currentMemberId,
                "status" => $memberResult->status()->value,
            ]);

            if ($reason !== null) {
                $detail = match (true) {
                    $error !== null => null,
                    $overallReason === null => $this->event('multiAgentNodeTimeout', ['memberId' => $currentMemberId, 'nodeId' => $currentMemberId, 'reason' => $reason]),
                    default => $this->event($options->cancellationSignal?->isCancelled() ? 'multiAgentCancelled' : 'multiAgentTimeout', ['scope' => 'overall', 'reason' => $reason]),
                };
                return yield from $this->finish(
                    $history,
                    $sharedOutputs,
                    $handoffs,
                    MultiAgentStatus::Failed,
                    $reason,
                    $shared,
                    $accounting,
                    $startedAt,
                    $options->invocationContext,
                    $detail,
                );
            }

            if ($memberResult->status() !== MultiAgentStatus::Completed) {
                $interrupted = null;
                if ($memberResult->status() === MultiAgentStatus::Interrupted) {
                    $interrupted = $this->event("multiAgentNodeInterrupt", [
                        "memberId" => $currentMemberId,
                        "nodeId" => $currentMemberId,
                        "interrupts" => ExecutionSupport::resultInterrupts(
                            $execution,
                        ),
                    ]);
                }

                return yield from $this->finish(
                    $history,
                    $sharedOutputs,
                    $handoffs,
                    $memberResult->status(),
                    null,
                    $shared,
                    $accounting,
                    $startedAt,
                    $options->invocationContext,
                    $interrupted,
                );
            }

            $reason = $this->cancellationReason($abort, $options->cancellationSignal, $startedAt);
            if ($reason !== null) {
                return yield from $this->finish(
                    $history,
                    $sharedOutputs,
                    $handoffs,
                    MultiAgentStatus::Failed,
                    $reason,
                    $shared,
                    $accounting,
                    $startedAt,
                    $options->invocationContext,
                    $this->event($options->cancellationSignal?->isCancelled() ? 'multiAgentCancelled' : 'multiAgentTimeout', [
                        "scope" => "overall",
                        "reason" => $reason,
                    ]),
                );
            }

            $context = new SwarmContext(
                originalInput: $input,
                currentMemberId: $currentMemberId,
                availableMemberIds: array_keys($this->agents),
                history: $history,
                sharedContext: $sharedOutputs,
                previousHandoff: $previousHandoff,
                shared: $shared,
            );
            $handoff = $this->nextHandoff(
                $memberResult,
                $context,
                $requestedHandoff,
            );
            if ($handoff === null) {
                return yield from $this->finish(
                    $history,
                    $sharedOutputs,
                    $handoffs,
                    MultiAgentStatus::Completed,
                    null,
                    $shared,
                    $accounting,
                    $startedAt,
                    $options->invocationContext,
                );
            }

            if (!isset($this->agents[$handoff->toMemberId])) {
                throw new \OutOfBoundsException(
                    sprintf(
                        'Swarm handoff target "%s" is not registered.',
                        $handoff->toMemberId,
                    ),
                );
            }

            if ($this->maxHandoffs !== null && count($handoffs) >= $this->maxHandoffs) {
                return yield from $this->finish(
                    $history,
                    $sharedOutputs,
                    $handoffs,
                    MultiAgentStatus::Failed,
                    sprintf('Max handoffs reached: %d', $this->maxHandoffs),
                    $shared,
                    $accounting,
                    $startedAt,
                    $options->invocationContext,
                );
            }
            $handoffs[] = $handoff;
            $previousHandoff = $handoff;
            yield $this->event("multiAgentHandoff", [
                "fromNodeIds" => [$handoff->fromMemberId],
                "toNodeIds" => [$handoff->toMemberId],
                "from" => $handoff->fromMemberId,
                "to" => $handoff->toMemberId,
                "handoff" => $handoff,
                "message" => $handoff->message,
            ]);
            $currentMemberId = $handoff->toMemberId;
        }

        // Upstream `SwarmState.should_continue` reports the limit as a FAILED result carrying the
        // reason, rather than raising, so a member that keeps handing off more than once terminates
        // the same way as every other limit. The string is copied verbatim from upstream.
        $reason = sprintf("Max handoffs reached: %d", $this->maxSteps);

        return yield from $this->finish(
            $history,
            $sharedOutputs,
            $handoffs,
            MultiAgentStatus::Failed,
            $reason,
            $shared,
            $accounting,
            $startedAt,
            $options->invocationContext,
            $this->event("multiAgentMaxSteps", [
                "maxSteps" => $this->maxSteps,
                "reason" => $reason,
            ]),
        );
    }

    /**
     * Finalize the invocation before yielding the terminal result.
     *
     * Upstream `3d4cf9a1` moved the terminal result yield past the invocation teardown, so a
     * consumer that reacts to the result observes an already-finalized invocation: the
     * after-invocation hook has run, and the result carries the committed state.
     *
     * @param list<SwarmMemberResult> $history
     * @param array<string, string> $sharedOutputs
     * @param list<SwarmHandoff> $handoffs
     * @return Generator<int, MultiAgentEvent, mixed, SwarmResult>
     */
    private function finish(
        array $history,
        array $sharedOutputs,
        array $handoffs,
        MultiAgentStatus $status,
        ?string $reason,
        SharedContext $shared,
        AccountingSnapshot $accounting,
        float $startedAt,
        ?InvocationContext $invocationContext,
        ?MultiAgentEvent $detail = null,
    ): Generator {
        if ($status === MultiAgentStatus::Failed) {
            $this->discardPendingInterrupts();
        }
        $result = $this->result(
            $history,
            $sharedOutputs,
            $handoffs,
            $status,
            $reason,
            $shared,
            $accounting,
            $startedAt,
            $invocationContext,
        );

        // Commit the final result before the after-invocation hooks run, so snapshot
        // session persistence captures the completed state, mirroring upstream ordering
        // (AfterMultiAgentInvocationEvent fires after the final state is settled).
        $this->latestRunState->record($result);

        if ($detail instanceof MultiAgentEvent) {
            yield $detail;
        }

        $finalized = ["status" => $result->status()->value];
        if ($reason !== null) {
            $finalized["reason"] = $reason;
        }
        yield $this->event("multiAgentAfterInvocation", $finalized);
        yield $this->event("multiAgentResult", ["result" => $result]);

        return $result;
    }

    /** @internal This swarm is a child of a failed invocation. */
    public function discardPendingInterrupts(): void
    {
        ExecutionSupport::discardPendingInterrupts($this->agents);
        $latest = $this->latestRunState->latest();
        if ($latest instanceof SwarmResult && $latest->status() === MultiAgentStatus::Interrupted) {
            $this->latestRunState->record($latest->withFailure('Parent invocation failed.'));
        }
        if ($this->statusFromPayload($this->restoredState->payload()) === MultiAgentStatus::Interrupted) {
            $this->restoredState->clear();
            $this->currentTask->exchangeArray([]);
        }
    }

    /** @return array<string, mixed> */
    public function serializeState(?SwarmResult $result = null): array
    {
        if ($result === null) {
            // Prefer the latest committed run state (mid- or post-run) over re-serializing
            // a restored payload, mirroring upstream reading its live SwarmState.
            $live = $this->latestRunState->latest();
            if ($live instanceof SwarmResult) {
                $result = $live;
            }
        }
        $restored = $result === null ? $this->restoredState->payload() : null;
        $memberResults =
            $result instanceof SwarmResult
                ? array_map(
                    fn(
                        SwarmMemberResult $memberResult,
                    ): array => $this->serializeMemberResult($memberResult),
                    $result->nodeResults(),
                )
                : $this->arrayList(
                    $restored["memberResults"] ?? ($restored["results"] ?? []),
                );
        $path = $result?->path() ?? $this->stringList($restored["path"] ?? []);
        $status =
            $result?->status()->value ??
            (is_string($restored["status"] ?? null)
                ? $restored["status"]
                : MultiAgentStatus::Pending->value);
        $shared =
            $result?->shared()->all() ??
            (is_array($restored["shared"] ?? null)
                ? $this->stringKeyed($restored["shared"])
                : $this->initialSharedContext->all());
        $currentMemberId =
            $this->stateString($restored, "currentMemberId", "current") ??
            ($status === MultiAgentStatus::Pending->value
                ? $this->entryMemberId
                : null);
        $readyMemberIds = $this->stringList(
            $restored["readyMemberIds"] ?? ($restored["ready"] ?? []),
        );
        if (
            $result !== null && in_array($result->status(), [
            MultiAgentStatus::Executing,
            MultiAgentStatus::Interrupted,
            ], true)
        ) {
            $currentMemberId = $result->finalMemberId();
        }
        if ($readyMemberIds === [] && $currentMemberId !== null) {
            $readyMemberIds = [$currentMemberId];
        }

        return [
            "type" => "swarm",
            "id" => $this->swarmId,
            "status" => $status,
            "entryMemberId" => $this->entryMemberId,
            "currentMemberId" => $currentMemberId,
            "readyMemberIds" => $readyMemberIds,
            "path" => $path,
            "members" => array_keys($this->agents),
            "memberResults" => $memberResults,
            "results" => $memberResults,
            "handoffs" =>
                $result instanceof SwarmResult
                    ? array_map(
                        static fn(
                            SwarmHandoff $handoff,
                        ): array => $handoff->jsonSerialize(),
                        $result->handoffs,
                    )
                    : $this->arrayList($restored["handoffs"] ?? []),
            "sharedContext" =>
                $result->sharedContext ??
                (is_array($restored["sharedContext"] ?? null)
                    ? $this->stringStringMap($restored["sharedContext"])
                    : []),
            "interrupts" =>
                $result?->interrupts() ??
                $this->arrayList($restored["interrupts"] ?? []),
            'currentInput' => $this->currentTask->offsetExists(0)
                ? $this->currentTask->offsetGet(0) : ($restored['currentInput'] ?? null),
            'executorSnapshots' => $result?->status() === MultiAgentStatus::Interrupted
                ? ExecutionSupport::takeInterruptedSnapshots($this->agents) : ($restored['executorSnapshots'] ?? []),
            'invocationContext' => $result?->invocationContext?->exportState() ?? ($restored['invocationContext'] ?? null),
            "shared" => $shared,
            "reason" =>
                $result?->failureReason() ??
                $this->stringOrNull($restored["reason"] ?? null),
            "accumulatedUsage" => $result?->accumulatedUsage()->toArray()
                ?? AccountingSnapshot::fromArray($restored)->usage->toArray(),
            "accumulatedMetrics" => $result?->accumulatedMetrics()->toArray()
                ?? AccountingSnapshot::fromArray($restored)->metrics->toArray(),
            "executionCount" => $result->executionCount ?? (int) ($restored["executionCount"] ?? 0),
            "executionTime" => $result->executionTime ?? (int) ($restored["executionTime"] ?? 0),
        ];
    }

    /** @param array<string, mixed> $payload */
    public function deserializeState(array $payload): void
    {
        if (($payload["type"] ?? null) !== "swarm") {
            throw new \InvalidArgumentException(
                "Serialized multi-agent state is not a swarm payload.",
            );
        }

        if (
            isset($payload["id"]) &&
            is_string($payload["id"]) &&
            $payload["id"] !== $this->swarmId
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Swarm state id mismatch: expected "%s", got "%s".',
                    $this->swarmId,
                    $payload["id"],
                ),
            );
        }

        $this->currentTask->exchangeArray([]);

        if (
            $this->statusFromPayload($payload) === MultiAgentStatus::Failed ||
            ($payload["readyMemberIds"] ?? null) === [] ||
            ($this->statusFromPayload($payload) === MultiAgentStatus::Completed &&
                !isset($payload["readyMemberIds"]))
        ) {
            foreach ($this->agents as $memberId => $executor) {
                ExecutionSupport::restoreSnapshot($executor, $this->agentSnapshots[$memberId] ?? null);
            }
            $this->initialSharedContext->replace($this->seedSharedContext->all());
            $this->latestRunState->clear();
            $this->restoredState->clear();
            return;
        }

        if (is_array($payload["shared"] ?? null)) {
            $this->initialSharedContext->replace(
                $this->stringKeyed($payload["shared"]),
            );
        }

        // A restored payload replaces the committed run state, mirroring upstream
        // deserialize_state overwriting the live SwarmState.
        $this->latestRunState->clear();
        $this->restoredState->restore($payload);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return list<SwarmMemberResult>
     */
    private function restoredSwarmHistory(?array $payload): array
    {
        if ($payload === null) {
            return [];
        }

        $items = $this->arrayList(
            $payload["memberResults"] ?? ($payload["results"] ?? []),
        );
        $path = $this->stringList($payload["path"] ?? []);
        if ($items === [] && $path !== []) {
            foreach ($path as $memberId) {
                $items[] = [
                    "memberId" => $memberId,
                    "status" => MultiAgentStatus::Completed->value,
                    "text" => "",
                ];
            }
        }

        $history = [];
        $lastIndex = count($items) - 1;
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $memberId =
                $this->stringOrNull(
                    $item["memberId"] ??
                        ($item["member_id"] ?? ($item["nodeId"] ?? null)),
                ) ??
                ($path[$index] ?? null);
            if ($memberId === null || !isset($this->agents[$memberId])) {
                continue;
            }

            $status = $this->statusFromValue(
                $item["status"] ??
                    ($index === $lastIndex
                        ? $payload["status"] ?? null
                        : MultiAgentStatus::Completed->value),
            );
            $text = $this->stringOrNull($item["text"] ?? null) ?? "";
            $interrupts = $this->arrayList($item["interrupts"] ?? []);
            $history[] = new SwarmMemberResult(
                memberId: $memberId,
                agent: $this->agents[$memberId],
                result: ExecutionSupport::syntheticAgentResult(
                    $text,
                    $status,
                    $interrupts,
                ),
                status: $status,
            );
        }

        return $history;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param list<SwarmMemberResult> $history
     * @return array<string, string>
     */
    private function restoredSharedOutputs(
        ?array $payload,
        array $history,
    ): array {
        if ($payload !== null && is_array($payload["sharedContext"] ?? null)) {
            return $this->stringStringMap($payload["sharedContext"]);
        }

        $outputs = [];
        foreach ($history as $memberResult) {
            $outputs[$memberResult->memberId] = $memberResult->text();
        }

        return $outputs;
    }

    /**
         * Resolve the resume frontier: the member the next invocation must run.
         *
         * Mirrors upstream `deserialize_state`, which reads `next_nodes_to_execute` and treats an empty
         * list — or one naming a node this swarm no longer defines — as unresumable. Returns null in
         * both cases so the caller can fall back to a fresh run.
         *
         * @param array<string, mixed>|null $payload
         */
    private function restoredFrontier(?array $payload): ?string
    {
        if ($payload === null) {
            return null;
        }

        $candidates = [];
        $current = $this->stateString($payload, "currentMemberId", "current");
        if ($current !== null) {
            $candidates[] = $current;
        }
        foreach (
            $this->stringList(
                $payload["readyMemberIds"] ?? ($payload["ready"] ?? []),
            ) as $memberId
        ) {
            $candidates[] = $memberId;
        }

        foreach ($candidates as $memberId) {
            if (isset($this->agents[$memberId])) {
                return $memberId;
            }
        }

        return null;
    }

        /** @param array<string, mixed>|null $payload */
    private function restoredSharedContext(?array $payload): ?SharedContext
    {
        if ($payload === null || !is_array($payload["shared"] ?? null)) {
            return null;
        }

        // Shared context is keyed by member id and is rendered into every later member's prompt, so
        // entries belonging to a member this swarm no longer defines are dropped rather than leaked.
        $values = $this->stringKeyed($payload["shared"]);
        foreach (array_keys($values) as $memberId) {
            if (!isset($this->agents[$memberId])) {
                unset($values[$memberId]);
            }
        }

        return SharedContext::fromArray($values);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return list<SwarmHandoff>
     */
    private function restoredHandoffs(?array $payload): array
    {
        if ($payload === null) {
            return [];
        }

        $handoffs = [];
        foreach ($this->arrayList($payload["handoffs"] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $from = $this->stringOrNull(
                $item["fromMemberId"] ?? ($item["from_member_id"] ?? null),
            );
            $to = $this->stringOrNull(
                $item["toMemberId"] ?? ($item["to_member_id"] ?? null),
            );
            if ($from === null || $to === null) {
                continue;
            }

            // A handoff message is written for its target and rendered into that target's prompt,
            // so a handoff naming a member this swarm no longer defines is dropped whole.
            if (
                !isset($this->agents[$from]) ||
                !isset($this->agents[$to])
            ) {
                continue;
            }

            $metadata = is_array($item["metadata"] ?? null)
                ? $this->stringKeyed($item["metadata"])
                : [];
            $handoffs[] = new SwarmHandoff(
                fromMemberId: $from,
                toMemberId: $to,
                message: $this->stringOrNull($item["message"] ?? null) ?? "",
                metadata: $metadata,
            );
        }

        return $handoffs;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param list<SwarmMemberResult> $history
     */
    private function restoredCurrentMemberId(
        ?array $payload,
        array $history,
        ?SwarmHandoff $previousHandoff,
    ): string {
        $current = $this->stateString($payload, "currentMemberId", "current");
        if ($current !== null && isset($this->agents[$current])) {
            return $current;
        }

        foreach (
            $this->stringList(
                $payload["readyMemberIds"] ?? ($payload["ready"] ?? []),
            ) as $memberId
        ) {
            if (isset($this->agents[$memberId])) {
                return $memberId;
            }
        }

        if (
            $previousHandoff instanceof SwarmHandoff &&
            isset($this->agents[$previousHandoff->toMemberId])
        ) {
            return $previousHandoff->toMemberId;
        }

        if ($history !== []) {
            return $history[count($history) - 1]->memberId;
        }

        return $this->entryMemberId;
    }

    /** @return array<string, mixed> */
    private function serializeMemberResult(
        SwarmMemberResult $memberResult,
    ): array {
        $output = $memberResult->output();

        return [
            "memberId" => $memberResult->memberId,
            "nodeId" => $memberResult->memberId,
            "agentId" => $memberResult->executorId(),
            "agentName" => $memberResult->executorName(),
            "status" => $memberResult->status()->value,
            "text" => $memberResult->text(),
            "interrupts" => ExecutionSupport::resultInterrupts($output),
            "result" => $output->jsonSerialize(),
        ];
    }

    /** @param array<string, mixed>|null $payload */
    private function statusFromPayload(?array $payload): MultiAgentStatus
    {
        return $this->statusFromValue($payload["status"] ?? null);
    }

    private function statusFromValue(mixed $value): MultiAgentStatus
    {
        if (!is_string($value)) {
            return MultiAgentStatus::Pending;
        }

        return MultiAgentStatus::tryFrom(strtolower($value)) ??
        match (strtoupper($value)) {
            "COMPLETED" => MultiAgentStatus::Completed,
            "FAILED" => MultiAgentStatus::Failed,
            "EXECUTING" => MultiAgentStatus::Executing,
            "INTERRUPTED", "CANCELLED" => MultiAgentStatus::Interrupted,
            default => MultiAgentStatus::Pending,
        };
    }

    /** @param array<string, mixed>|null $payload */
    private function stateString(
        ?array $payload,
        string $key,
        string $alias,
    ): ?string {
        if ($payload === null) {
            return null;
        }

        return $this->stringOrNull(
            $payload[$key] ?? ($payload[$alias] ?? null),
        );
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== "" ? $value : null;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $strings = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $strings[] = $item;
            }
        }

        return $strings;
    }

    /** @return list<mixed> */
    private function arrayList(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private function stringKeyed(array $value): array
    {
        $normalized = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $normalized[$key] = $item;
            }
        }

        return $normalized;
    }

    /**
     * @param array<mixed> $value
     * @return array<string, string>
     */
    private function stringStringMap(array $value): array
    {
        $normalized = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && is_string($item)) {
                $normalized[$key] = $item;
            }
        }

        return $normalized;
    }

    private function nextHandoff(
        SwarmMemberResult $result,
        SwarmContext $context,
        ?SwarmHandoff $requestedHandoff = null,
    ): ?SwarmHandoff {
        if ($requestedHandoff instanceof SwarmHandoff) {
            return $requestedHandoff;
        }

        if ($this->handoffDecider !== null) {
            return ($this->handoffDecider)($result, $context);
        }

        return $this->defaultHandoff($result, $context);
    }

    private function defaultHandoff(
        SwarmMemberResult $result,
        SwarmContext $context,
    ): ?SwarmHandoff {
        $memberIds = $context->availableMemberIds;
        $currentIndex = array_search(
            $context->currentMemberId,
            $memberIds,
            true,
        );
        if ($currentIndex === false) {
            return null;
        }

        $visitedMemberIds = $context->visitedMemberIds();
        $memberCount = count($memberIds);
        for ($offset = 1; $offset < $memberCount; $offset++) {
            $candidate = $memberIds[($currentIndex + $offset) % $memberCount];
            if (in_array($candidate, $visitedMemberIds, true)) {
                continue;
            }

            return new SwarmHandoff(
                fromMemberId: $context->currentMemberId,
                toMemberId: $candidate,
                message: $result->text(),
            );
        }

        return null;
    }

    /**
     * @return string|ContentBlock|list<ContentBlock|array<string, mixed>>
     */
    private function buildMemberInput(
        SwarmContext $context,
    ): string|ContentBlock|array {
        if ($context->history === [] && $context->previousHandoff === null) {
            return $context->originalInput;
        }

        $sections = [];

        if (
            $context->previousHandoff instanceof SwarmHandoff &&
            $context->previousHandoff->message !== ""
        ) {
            $sections[] =
                "Handoff message:\n" . $context->previousHandoff->message;
        }

        $originalText = ExecutionSupport::inputToText($context->originalInput);
        if ($originalText !== "") {
            $sections[] = "Original task:\n" . $originalText;
        }

        if ($context->sharedContext !== []) {
            $sharedLines = [];
            foreach ($context->sharedContext as $memberId => $text) {
                $sharedLines[] = sprintf("- %s: %s", $memberId, $text);
            }
            $sections[] = "Shared context:\n" . implode("\n", $sharedLines);
        }

        if ($context->shared->all() !== []) {
            $sharedKnowledge = [];
            foreach ($context->shared->all() as $memberId => $values) {
                $sharedKnowledge[] = sprintf(
                    "- %s: %s",
                    $memberId,
                    $this->jsonEncode($values),
                );
            }
            $sections[] =
                "Shared knowledge:\n" . implode("\n", $sharedKnowledge);
        }

        $collaborators = [];
        foreach ($this->agents as $memberId => $agent) {
            if ($memberId === $context->currentMemberId) {
                continue;
            }

            $description = ExecutionSupport::executorDescription($agent);
            $line = "- " . $memberId;
            if ($description !== null && $description !== "") {
                $line .= ": " . $description;
            }
            $collaborators[] = $line;
        }
        if ($collaborators !== []) {
            $sections[] =
                "Available collaborators:\n" . implode("\n", $collaborators);
        }

        if ($this->injectCoordinationTools) {
            $sections[] =
                "Coordination tools: use handoff_to_agent to transfer control " .
                "or share_context to add shared knowledge.";
        }

        $sections[] = "Current member: " . $context->currentMemberId;

        return implode("\n\n", $sections);
    }

    /**
     * @param SwarmHandoff|null $requestedHandoff
     * @return list<FunctionTool>
     */
    private function coordinationTools(
        SwarmContext $context,
        SharedContext $shared,
        ?SwarmHandoff &$requestedHandoff,
    ): array {
        return [
            new FunctionTool(
                "handoff_to_agent",
                "Transfer control to another member in the swarm.",
                [
                    "type" => "object",
                    "properties" => [
                        "agent_name" => ["type" => "string"],
                        "member_id" => ["type" => "string"],
                        "to_member_id" => ["type" => "string"],
                        "message" => ["type" => "string"],
                        "context" => ["type" => "object"],
                    ],
                    "additionalProperties" => true,
                ],
                function (
                    array $input,
                    ToolContext $_context,
                ) use (
                    $context,
                    $shared,
                    &$requestedHandoff,
                ): array {
                    $targetMemberId = $this->stringInput($input, [
                        "agent_name",
                        "member_id",
                        "to_member_id",
                        "agentName",
                        "memberId",
                        "toMemberId",
                    ]);
                    if (
                        $targetMemberId === null ||
                        !isset($this->agents[$targetMemberId])
                    ) {
                        return [
                            "status" => "error",
                            "message" => sprintf(
                                'Unknown swarm member "%s".',
                                (string) $targetMemberId,
                            ),
                            "availableMemberIds" =>
                                $context->availableMemberIds,
                        ];
                    }

                    $message = $this->stringInput($input, ["message"]) ?? "";
                    $contextValues = $this->objectInput($input, "context");
                    foreach ($contextValues as $key => $value) {
                        $shared->addContext(
                            $context->currentMemberId,
                            $key,
                            $value,
                        );
                    }

                    $requestedHandoff = new SwarmHandoff(
                        fromMemberId: $context->currentMemberId,
                        toMemberId: $targetMemberId,
                        message: $message,
                        metadata: [
                            "source" => "tool",
                            "context" => $contextValues,
                        ],
                    );

                    return [
                        "status" => "success",
                        "toMemberId" => $targetMemberId,
                        "message" => $message,
                    ];
                },
            ),
            new FunctionTool(
                "share_context",
                "Add JSON-serializable knowledge to the swarm shared context.",
                [
                    "type" => "object",
                    "properties" => [
                        "key" => ["type" => "string"],
                        "value" => new \stdClass(),
                        "namespace" => ["type" => "string"],
                    ],
                    "additionalProperties" => true,
                ],
                function (
                    array $input,
                    ToolContext $_context,
                ) use (
                    $context,
                    $shared,
                ): array {
                    $key = $this->stringInput($input, ["key"]);
                    if ($key === null) {
                        return [
                            "status" => "error",
                            "message" => "Shared context key is required.",
                        ];
                    }

                    $namespace =
                        $this->stringInput($input, ["namespace"]) ??
                        $context->currentMemberId;
                    $shared->addContext(
                        $namespace,
                        $key,
                        $input["value"] ?? null,
                    );

                    return [
                        "status" => "success",
                        "namespace" => $namespace,
                        "key" => $key,
                    ];
                },
            ),
        ];
    }

    /** @param list<SwarmMemberResult> $history */
    private function repetitiveHandoffReason(array $history): ?string
    {
        if (
            $this->repetitiveHandoffDetectionWindow <= 0 ||
            $this->repetitiveHandoffMinUniqueMembers <= 0 ||
            count($history) < $this->repetitiveHandoffDetectionWindow
        ) {
            return null;
        }

        $recent = array_slice(
            $history,
            -$this->repetitiveHandoffDetectionWindow,
        );
        $uniqueMembers = array_unique(
            array_map(
                static fn(
                    SwarmMemberResult $result,
                ): string => $result->memberId,
                $recent,
            ),
        );
        $uniqueCount = count($uniqueMembers);
        if ($uniqueCount >= $this->repetitiveHandoffMinUniqueMembers) {
            return null;
        }

        return sprintf(
            "Repetitive handoff detected: %d unique members across the last %d visits.",
            $uniqueCount,
            $this->repetitiveHandoffDetectionWindow,
        );
    }

    /**
     * @param list<SwarmMemberResult> $history
     * @param array<string, string> $sharedOutputs
     * @param list<SwarmHandoff> $handoffs
     */
    private function result(
        array $history,
        array $sharedOutputs,
        array $handoffs,
        MultiAgentStatus $status,
        ?string $reason,
        SharedContext $shared,
        AccountingSnapshot $accounting,
        float $startedAt,
        ?InvocationContext $invocationContext,
    ): SwarmResult {
        return new SwarmResult(
            results: $history,
            sharedContext: $sharedOutputs,
            handoffs: $handoffs,
            status: $status,
            reason: $reason,
            shared: $shared,
            invocationContext: $invocationContext,
            accumulatedUsage: $accounting->usage,
            accumulatedMetrics: $accounting->metrics,
            executionCount: $accounting->executionCount,
            executionTime: $accounting->executionTime + (int) round((microtime(true) - $startedAt) * 1000),
        );
    }

    private function event(string $type, mixed $data = null): MultiAgentEvent
    {
        $event = new MultiAgentEvent($type, $data, $this);
        $this->hooks->dispatch($event);

        return $event;
    }

    private function executorType(
        Agent|MultiAgentOrchestrator $executor,
    ): string {
        return $executor instanceof MultiAgentOrchestrator
            ? "multiagent"
            : "agent";
    }

    /** @phpstan-impure */
    private function cancellationReason(Cancellation $abort, ?CancellationSignal $caller, float $startedAt): ?string
    {
        if ($caller?->isCancelled()) {
            return 'Swarm execution cancelled.';
        }
        if ($abort->isRequested() || ($this->overallTimeout !== null && microtime(true) - $startedAt > $this->overallTimeout)) {
            return $this->overallTimeoutReason();
        }

        return null;
    }

    private function nodeTimeoutReason(string $memberId): string
    {
        return sprintf(
            'Swarm member "%s" execution timed out after %.6F seconds.',
            $memberId,
            $this->nodeTimeout ?? 0.0,
        );
    }

    private function overallTimeoutReason(): string
    {
        return sprintf(
            "Swarm execution timed out after %.6F seconds.",
            $this->overallTimeout ?? 0.0,
        );
    }

    private function assertTimeout(?float $timeout, string $label): void
    {
        if ($timeout !== null && (!is_finite($timeout) || $timeout <= 0.0)) {
            throw new \InvalidArgumentException(
                sprintf("%s must be greater than zero.", $label),
            );
        }
    }

    private function assertNonNegative(int $value, string $label): void
    {
        if ($value < 0) {
            throw new \InvalidArgumentException(
                sprintf("%s must not be negative.", $label),
            );
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $keys
     */
    private function stringInput(array $input, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $input[$key] ?? null;
            if (is_string($value) && $value !== "") {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function objectInput(array $input, string $key): array
    {
        $value = $input[$key] ?? [];
        if (!is_array($value) || array_is_list($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private function jsonEncode(mixed $value): string
    {
        $encoded = json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return $encoded === false ? "" : $encoded;
    }
}
