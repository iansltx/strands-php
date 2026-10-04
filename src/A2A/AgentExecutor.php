<?php

declare(strict_types=1);

namespace Strands\A2A;

use Generator;
use Strands\Agent\Agent;
use Strands\Agent\AgentBase;
use Strands\Agent\AgentResult;
use Strands\Agent\InvokeOptions;
use Strands\Messages\ContentBlock;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\MultiAgentOrchestrator;
use Strands\MultiAgent\MultiAgentRunResult;
use Strands\MultiAgent\MultiAgentStatus;

/**
 * Adapt an agent to the A2A protocol, one invocation per task.
 *
 * Two isolation modes exist for conversation state (see `perContext` for the recommended one).
 * The executor also owns the A2A interrupt round trip: strict extraction of interrupt-response
 * payloads from inbound messages, fail-closed binding against the agent's parked interrupts, and
 * advertisement of parked interrupt ids on `input_required` task states.
 */
final class AgentExecutor implements StreamingTaskExecutor
{
    /** Upstream default cap on concurrently tracked A2A contexts (A2A spec §3.4.1 eviction). */
    public const DEFAULT_MAX_CONTEXTS = 1000;

    /** Registry id used by a per-context executor, whose agents do not share one identity. */
    public const FACTORY_ID = "factory";

    /**
     * LRU map of context id to the dedicated agent built for it (factory mode).
     *
     * @var array<string, AgentBase|MultiAgentOrchestrator>
     */
    private array $contexts = [];

    private int $maxContexts = self::DEFAULT_MAX_CONTEXTS;

    /**
     * The shared agent in single-agent mode; null in factory mode.
     *
     * @var AgentBase|MultiAgentOrchestrator|null
     */
    private AgentBase|MultiAgentOrchestrator|null $agent = null;

    /**
     * Builds a dedicated agent per context id; set only in factory mode.
     *
     * @var callable(string): (AgentBase|MultiAgentOrchestrator)|null
     */
    private $agentFactory = null;

    private ?InvokeOptions $options = null;

    /**
     * Single-agent mode (deprecated upstream): one shared agent serves every A2A request. PHP's
     * synchronous stack keeps this mode as a plain shared-agent passthrough; conversation state is
     * whatever the shared agent carries, so prefer `AgentExecutor::perContext` to isolate state
     * per A2A context id.
     *
     * A single shared `Agent` with a session manager is rejected: the session manager persists
     * every context's turns into one interleaved session.
     *
     * @param int $maxContexts cap on tracked contexts (factory mode); must be >= 1
     */
    public function __construct(
        AgentBase|MultiAgentOrchestrator|null $agent = null,
        ?InvokeOptions $options = null,
        int $maxContexts = self::DEFAULT_MAX_CONTEXTS,
        ?callable $agentFactory = null,
    ) {
        if ($maxContexts < 1) {
            throw new \InvalidArgumentException(
                sprintf("max_contexts must be >= 1, got %d", $maxContexts),
            );
        }

        if (($agent === null) === ($agentFactory === null)) {
            throw new \InvalidArgumentException(
                "Provide exactly one of 'agent' or 'agent_factory'.",
            );
        }

        $this->agent = $agent;
        $this->agentFactory = $agentFactory;
        $this->options = $options;
        $this->maxContexts = $maxContexts;

        if ($this->agent instanceof Agent && $this->agent->sessionManager() !== null) {
            // Upstream rejects a single shared agent carrying a session_manager before any request
            // runs, because the manager would persist every context's messages into one interleaved
            // session.
            throw new \InvalidArgumentException(
                "A single 'agent' with a session_manager is not supported: the session manager "
                . "persists every context's messages into one interleaved session. Use "
                . "'agent_factory' to build a per-context agent with its own session_manager.",
            );
        }
    }

    /**
     * Factory mode: a dedicated agent per A2A context, built on first use via `$agentFactory`.
     *
     * The factory is the place to wire per-context concerns such as a context-scoped session
     * manager (upstream commit 398343fa). Same-context invocations reuse one agent instance and
     * therefore continue the conversation; different contexts never share history. At most
     * `$maxContexts` agents are retained: beyond that the least-recently-used context is evicted
     * and a later request reusing its context id starts fresh.
     *
     * Contexts are keyed on the A2A context id (`a2aContextId` task metadata, which the HTTP layer
     * always populates). That id is not an authentication boundary; multi-tenant deployments must
     * enforce authenticated identity at the transport layer.
     *
     * @param callable(string): (AgentBase|MultiAgentOrchestrator) $agentFactory
     */
    public static function perContext(
        callable $agentFactory,
        int $maxContexts = self::DEFAULT_MAX_CONTEXTS,
    ): self {
        return new self(
            agent: null,
            options: null,
            maxContexts: $maxContexts,
            agentFactory: $agentFactory,
        );
    }

    public function id(): string
    {
        return $this->agent?->id() ?? self::FACTORY_ID;
    }

    /** @return list<string> context ids of tracked per-context agents, least-recently-used first */
    public function contextIds(): array
    {
        return array_keys($this->contexts);
    }

    public function execute(
        Task $task,
        ?InvokeOptions $options = null,
    ): TaskResult {
        $agent = $this->resolveAgent($task);
        $invokeOptions = $this->mergeOptions($options, $task);
        $resumeResponses = A2AInterrupts::resumeResponses($task->content);
        $resumable = $this->resumableAgent($agent);

        if ($resumeResponses !== null) {
            if ($resumable === null) {
                throw new InvalidParamsException(
                    "Received interrupt responses but no interrupt is pending",
                );
            }

            $this->validateInterruptBinding($resumable, $resumeResponses);
            $result = $resumable->resume($resumeResponses);

            return new TaskResult(
                taskId: $task->id,
                agentId: $agent->id(),
                text: $result->text(),
                agentResult: $result,
            );
        }

        $this->rejectNewMessageWhileParked($agent);

        if ($agent instanceof AgentBase) {
            $result = $agent->invoke($this->taskInput($task), $invokeOptions);

            return new TaskResult(
                taskId: $task->id,
                agentId: $agent->id(),
                text: $result->text(),
                agentResult: $result,
            );
        }

        $result = $agent->run($this->taskInput($task), $invokeOptions);

        return new TaskResult(
            taskId: $task->id,
            agentId: $agent->id(),
            text: $result->text(),
            multiAgentResult: $result,
            metadata: [
                "multiAgentStatus" => $result->status()->value,
                "path" => $result->path(),
            ],
        );
    }

    /** @return Generator<int, A2AStreamEvent, mixed, TaskResult> */
    public function stream(
        Task $task,
        ?InvokeOptions $options = null,
    ): Generator {
        $agent = $this->resolveAgent($task);
        $resumeResponses = A2AInterrupts::resumeResponses($task->content);
        $resumable = $this->resumableAgent($agent);

        if ($resumeResponses !== null) {
            if ($resumable === null) {
                throw new InvalidParamsException(
                    "Received interrupt responses but no interrupt is pending",
                );
            }

            $this->validateInterruptBinding($resumable, $resumeResponses);
            $stream = $resumable->streamResume($resumeResponses);
        } else {
            $this->rejectNewMessageWhileParked($agent);

            $stream = $this->agentStream($agent, $task, $options);
            if (!$stream instanceof Generator) {
                $empty = [];
                yield from $empty;

                return $this->execute($task, $options);
            }
        }

        $contextId = $this->contextId($task);
        $textArtifactId = "artifact-" . $task->id;
        $artifactCount = 0;
        $isFirstTextChunk = true;

        yield new A2AStreamEvent(
            "task",
            $this->taskPayload($task, $contextId, "working"),
        );

        try {
            foreach ($stream as $event) {
                $textDelta = $this->textDeltaFromEvent($event);
                if ($textDelta !== "") {
                    yield new A2AStreamEvent("artifactUpdate", [
                        "taskId" => $task->id,
                        "contextId" => $contextId,
                        "artifact" => [
                            "artifactId" => $textArtifactId,
                            "name" => "agent_response",
                            "parts" => [
                                ["kind" => "text", "text" => $textDelta],
                            ],
                        ],
                        "append" => !$isFirstTextChunk,
                    ]);
                    $isFirstTextChunk = false;
                }

                $parts = $this->nonTextPartsFromEvent($event);
                if ($parts !== []) {
                    $artifactCount++;
                    yield new A2AStreamEvent("artifactUpdate", [
                        "taskId" => $task->id,
                        "contextId" => $contextId,
                        "artifact" => [
                            "artifactId" => sprintf(
                                "%s-file-%d",
                                $textArtifactId,
                                $artifactCount,
                            ),
                            "parts" => $parts,
                        ],
                        "append" => false,
                        "lastChunk" => true,
                    ]);
                }
            }

            $result = $stream->getReturn();
        } catch (\Throwable $exception) {
            $message = "Agent execution failed: " . $exception->getMessage();
            yield new A2AStreamEvent(
                "statusUpdate",
                $this->statusUpdate(
                    $task,
                    $contextId,
                    "failed",
                    $message,
                    true,
                ),
            );

            return new TaskResult(
                taskId: $task->id,
                agentId: $agent->id(),
                text: $message,
                metadata: ["error" => $exception->getMessage()],
                stopReason: StopReason::Error,
            );
        }

        $finalParts = $this->finalParts($result, $isFirstTextChunk);
        if ($finalParts !== []) {
            yield new A2AStreamEvent("artifactUpdate", [
                "taskId" => $task->id,
                "contextId" => $contextId,
                "artifact" => [
                    "artifactId" => $textArtifactId,
                    "name" => "agent_response",
                    "parts" => $finalParts,
                ],
                "append" => !$isFirstTextChunk,
                "lastChunk" => true,
            ]);
        }

        $state = $this->stateFromResult($result);
        $message = $this->statusMessageFromResult($result, $state);
        yield new A2AStreamEvent(
            "statusUpdate",
            $this->statusUpdate(
                $task,
                $contextId,
                $state,
                $message,
                true,
                $this->advertisementPartsFor($result, $state),
            ),
        );

        return $this->taskResultFromStreamResult($task, $agent, $result);
    }

    /**
     * The agent serving this task: the factory-built context agent in factory mode, otherwise the
     * single shared agent.
     *
     * @return AgentBase|MultiAgentOrchestrator
     */
    private function resolveAgent(Task $task): AgentBase|MultiAgentOrchestrator
    {
        if ($this->agentFactory !== null) {
            // Factory mode keys isolation on the A2A context id the HTTP layer always populates;
            // unlike single-agent mode there is no derived fallback to silently share an agent.
            $contextId = $task->metadata["a2aContextId"] ?? null;
            if (!is_string($contextId) || $contextId === "") {
                throw new \InvalidArgumentException("Request is missing a context_id");
            }

            return $this->agentForContext($contextId);
        }

        if ($this->agent === null) {
            // Unreachable: __construct validates that exactly one of agent/agentFactory is set.
            throw new \LogicException(
                "A2A executor is misconfigured: no agent and no agent_factory.",
            );
        }

        return $this->agent;
    }

    /**
     * Return the dedicated agent for a context, building it on first use (factory mode). Touching
     * an existing entry makes it the most-recently-used; the LRU is evicted beyond the cap.
     */
    private function agentForContext(string $contextId): AgentBase|MultiAgentOrchestrator
    {
        $agent = $this->contexts[$contextId] ?? null;
        if ($agent !== null) {
            unset($this->contexts[$contextId]);
            $this->contexts[$contextId] = $agent;

            return $agent;
        }

        $factory = $this->agentFactory;
        if ($factory === null) {
            // Unreachable in factory mode: the shared-agent path resolves first.
            throw new \LogicException(
                "A2A executor is misconfigured: no agent and no agent_factory.",
            );
        }

        $agent = $factory($contextId);
        $this->contexts[$contextId] = $agent;
        $this->evictExcessContexts();

        return $agent;
    }

    private function evictExcessContexts(): void
    {
        while (count($this->contexts) > $this->maxContexts) {
            array_shift($this->contexts);
        }
    }

    /**
     * The agent to route interrupt-resume traffic to, when the agent speaks the contract.
     */
    private function resumableAgent(
        AgentBase|MultiAgentOrchestrator $agent,
    ): Agent|InterruptResumable|null {
        if ($agent instanceof Agent) {
            return $agent;
        }

        return $agent instanceof InterruptResumable ? $agent : null;
    }

    /**
     * Verify interrupt responses bind to interrupts actually parked on this context's agent.
     *
     * @param Agent|InterruptResumable $agent
     * @param list<array{interruptId: string, response: mixed}> $responses
     */
    private function validateInterruptBinding(object $agent, array $responses): void
    {
        if (!$agent->isInterrupted()) {
            throw new InvalidParamsException(
                "Received interrupt responses but no interrupt is pending",
            );
        }

        $pendingIds = [];
        foreach ($agent->interrupts() as $interrupt) {
            $pendingIds[$interrupt->id] = true;
        }

        $unknownIds = [];
        foreach ($responses as $response) {
            $interruptId = (string) ($response["interruptId"] ?? "");
            if (!isset($pendingIds[$interruptId])) {
                $unknownIds[] = $interruptId;
            }
        }

        $unknownIds = array_values(array_unique($unknownIds));
        sort($unknownIds);
        if ($unknownIds !== []) {
            throw new InvalidParamsException(
                sprintf(
                    "No pending interrupt matches id(s): %s",
                    implode(", ", $unknownIds),
                ),
            );
        }
    }

    /**
     * Fail closed when conversational content arrives for a task parked on an interrupt.
     */
    private function rejectNewMessageWhileParked(
        AgentBase|MultiAgentOrchestrator $agent,
    ): void {
        $resumable = $agent instanceof Agent || $agent instanceof InterruptResumable
            ? $agent
            : null;
        if ($resumable !== null && $resumable->isInterrupted()) {
            throw new InvalidParamsException(
                "Task is awaiting an interrupt response and cannot accept a new message",
            );
        }
    }

    /** @return list<array<string, mixed>> */
    private function advertisementPartsFor(mixed $result, string $state): array
    {
        if ($state !== "input-required" || !$result instanceof AgentResult) {
            return [];
        }

        return A2AInterrupts::advertisementParts($result->interrupts);
    }

    /**
     * @param list<array<string, mixed>> $advertised
     * @return array<string, mixed>
     */
    private function statusUpdate(
        Task $task,
        string $contextId,
        string $state,
        string $message,
        bool $final,
        array $advertised = [],
    ): array {
        $status = ["state" => $state];
        if ($message !== "") {
            $parts = [["kind" => "text", "text" => $message]];
            foreach ($advertised as $part) {
                $parts[] = $part;
            }

            $status["message"] = [
                "kind" => "message",
                "messageId" => "status-" . $task->id,
                "role" => "agent",
                "parts" => $parts,
            ];
        }

        return [
            "taskId" => $task->id,
            "contextId" => $contextId,
            "status" => $status,
            "final" => $final,
        ];
    }

    private function mergeOptions(
        ?InvokeOptions $options,
        ?Task $task = null,
    ): ?InvokeOptions {
        $merged = $this->options;
        if ($merged === null) {
            $merged = $options;
        } elseif ($options !== null) {
            $merged = new InvokeOptions(
                tools: $options->tools ?? $this->options->tools,
                toolChoice: $options->toolChoice ?? $this->options->toolChoice,
                structuredOutputSchema: $options->structuredOutputSchema ??
                    $this->options->structuredOutputSchema,
                invocationState: array_replace(
                    $this->options->invocationState,
                    $options->invocationState,
                ),
                structuredOutputPrompt: $options->structuredOutputPrompt ??
                    $this->options->structuredOutputPrompt,
                useNativeStructuredOutput: $options->useNativeStructuredOutput,
            );
        }

        if ($task === null) {
            return $merged;
        }

        $requestContext = $task->metadata["a2aRequestContext"] ?? null;
        if ($requestContext === null) {
            return $merged;
        }

        if ($merged === null) {
            return new InvokeOptions(
                invocationState: [
                    "a2aRequestContext" => $requestContext,
                    "a2a_request_context" => $requestContext,
                ],
            );
        }

        $state = $merged->invocationState;
        $state["a2aRequestContext"] = $requestContext;
        $state["a2a_request_context"] = $requestContext;

        return new InvokeOptions(
            tools: $merged->tools,
            toolChoice: $merged->toolChoice,
            structuredOutputSchema: $merged->structuredOutputSchema,
            invocationState: $state,
            structuredOutputPrompt: $merged->structuredOutputPrompt,
            useNativeStructuredOutput: $merged->useNativeStructuredOutput,
        );
    }

    /**
     * @return string|list<ContentBlock|array<string, mixed>>
     */
    private function taskInput(Task $task): string|array
    {
        return $task->content !== [] ? $task->content : $task->input;
    }

    /** @return Generator<int, object, mixed, mixed>|null */
    private function agentStream(
        AgentBase|MultiAgentOrchestrator $agent,
        Task $task,
        ?InvokeOptions $options,
    ): ?Generator {
        $input = $this->taskInput($task);
        $invokeOptions = $this->mergeOptions($options, $task);

        if ($agent instanceof MultiAgentOrchestrator) {
            return $agent->stream($input, $invokeOptions);
        }

        if (!method_exists($agent, "stream")) {
            return null;
        }

        $streamer = \Closure::fromCallable([$agent, "stream"]);
        $stream = $streamer($input, $invokeOptions);

        return $stream instanceof Generator ? $stream : null;
    }

    private function contextId(Task $task): string
    {
        $contextId = $task->metadata["a2aContextId"] ?? null;

        return is_string($contextId) && $contextId !== ""
            ? $contextId
            : "ctx-" . $task->id;
    }

    /** @return array<string, mixed> */
    private function taskPayload(
        Task $task,
        string $contextId,
        string $state,
    ): array {
        return [
            "id" => $task->id,
            "contextId" => $contextId,
            "status" => ["state" => $state],
        ];
    }

    private function textDeltaFromEvent(object $event): string
    {
        if ($event instanceof ModelContentBlockDeltaEvent) {
            $type = $event->delta["type"] ?? null;
            if ($type === "textDelta") {
                return (string) ($event->delta["text"] ?? "");
            }
        }

        if ($event instanceof MultiAgentEvent) {
            $nested = is_array($event->data)
                ? $event->data["event"] ?? null
                : null;
            if (is_object($nested)) {
                return $this->textDeltaFromEvent($nested);
            }
        }

        return "";
    }

    /** @return list<array<string, mixed>> */
    private function nonTextPartsFromEvent(object $event): array
    {
        if ($event instanceof ContentBlock && !$event instanceof TextBlock) {
            return A2AContentPartAdapter::contentBlocksToParts([$event]);
        }

        if ($event instanceof MultiAgentEvent) {
            $nested = is_array($event->data)
                ? $event->data["event"] ?? null
                : null;
            if (is_object($nested)) {
                return $this->nonTextPartsFromEvent($nested);
            }
        }

        return [];
    }

    /** @return list<array<string, mixed>> */
    private function finalParts(mixed $result, bool $isFirstTextChunk): array
    {
        if (!$isFirstTextChunk) {
            return [["kind" => "text", "text" => ""]];
        }

        if ($result instanceof AgentResult) {
            return A2AContentPartAdapter::contentBlocksToParts(
                $result->lastMessage->content,
            );
        }

        if ($result instanceof MultiAgentRunResult) {
            return [["kind" => "text", "text" => $result->text()]];
        }

        return [];
    }

    private function stateFromResult(mixed $result): string
    {
        if ($result instanceof AgentResult) {
            return $this->stateFromStopReason($result->stopReason);
        }

        if ($result instanceof MultiAgentRunResult) {
            return match ($result->status()) {
                MultiAgentStatus::Failed => "failed",
                MultiAgentStatus::Interrupted => "input-required",
                default => "completed",
            };
        }

        return "completed";
    }

    private function stateFromStopReason(StopReason $stopReason): string
    {
        return match ($stopReason) {
            StopReason::Interrupt => "input-required",
            StopReason::Cancelled => "canceled",
            StopReason::ContentFiltered,
            StopReason::Error,
            StopReason::GuardrailIntervened,
            StopReason::MaxTokens,
            StopReason::ModelContextWindowExceeded
                => "failed",
            default => "completed",
        };
    }

    private function statusMessageFromResult(
        mixed $result,
        string $state,
    ): string {
        if ($result instanceof AgentResult) {
            if ($state === "input-required") {
                // stop_reason is the authoritative signal: the prose derives from interrupt
                // details, falling back when none are attached (no result text passthrough).
                return A2AInterrupts::requiresInputText($result->interrupts);
            }

            if ($state === "failed") {
                return $result->text() !== ""
                    ? $result->text()
                    : "Agent execution failed.";
            }
        }

        if ($result instanceof MultiAgentRunResult) {
            return $result->text();
        }

        return "";
    }

    private function taskResultFromStreamResult(
        Task $task,
        AgentBase|MultiAgentOrchestrator $agent,
        mixed $result,
    ): TaskResult {
        if ($result instanceof AgentResult) {
            return new TaskResult(
                taskId: $task->id,
                agentId: $agent->id(),
                text: $result->text(),
                agentResult: $result,
            );
        }

        if ($result instanceof MultiAgentRunResult) {
            return new TaskResult(
                taskId: $task->id,
                agentId: $agent->id(),
                text: $result->text(),
                multiAgentResult: $result,
                metadata: [
                    "multiAgentStatus" => $result->status()->value,
                    "path" => $result->path(),
                ],
            );
        }

        return $this->execute($task);
    }
}
