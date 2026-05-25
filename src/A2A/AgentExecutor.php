<?php

declare(strict_types=1);

namespace Strands\A2A;

use Generator;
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

final readonly class AgentExecutor implements StreamingTaskExecutor
{
    public function __construct(
        private AgentBase|MultiAgentOrchestrator $agent,
        private ?InvokeOptions $options = null,
    ) {
    }

    public function id(): string
    {
        return $this->agent->id();
    }

    public function execute(
        Task $task,
        ?InvokeOptions $options = null,
    ): TaskResult {
        $invokeOptions = $this->mergeOptions($options, $task);
        $input = $this->taskInput($task);

        if ($this->agent instanceof AgentBase) {
            $result = $this->agent->invoke($input, $invokeOptions);

            return new TaskResult(
                taskId: $task->id,
                agentId: $this->agent->id(),
                text: $result->text(),
                agentResult: $result,
            );
        }

        $result = $this->agent->run($input, $invokeOptions);

        return new TaskResult(
            taskId: $task->id,
            agentId: $this->agent->id(),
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
        $stream = $this->agentStream($task, $options);
        if (!$stream instanceof Generator) {
            $empty = [];
            yield from $empty;

            return $this->execute($task, $options);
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
                agentId: $this->agent->id(),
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
            $this->statusUpdate($task, $contextId, $state, $message, true),
        );

        return $this->taskResultFromStreamResult($task, $result);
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
        Task $task,
        ?InvokeOptions $options,
    ): ?Generator {
        $input = $this->taskInput($task);
        $invokeOptions = $this->mergeOptions($options, $task);

        if ($this->agent instanceof MultiAgentOrchestrator) {
            return $this->agent->stream($input, $invokeOptions);
        }

        if (!method_exists($this->agent, "stream")) {
            return null;
        }

        $streamer = \Closure::fromCallable([$this->agent, "stream"]);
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
                return $result->text() !== ""
                    ? $result->text()
                    : "Agent requires additional input to continue.";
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

    /** @return array<string, mixed> */
    private function statusUpdate(
        Task $task,
        string $contextId,
        string $state,
        string $message,
        bool $final,
    ): array {
        $status = ["state" => $state];
        if ($message !== "") {
            $status["message"] = [
                "kind" => "message",
                "messageId" => "status-" . $task->id,
                "role" => "agent",
                "parts" => [["kind" => "text", "text" => $message]],
            ];
        }

        return [
            "taskId" => $task->id,
            "contextId" => $contextId,
            "status" => $status,
            "final" => $final,
        ];
    }

    private function taskResultFromStreamResult(
        Task $task,
        mixed $result,
    ): TaskResult {
        if ($result instanceof AgentResult) {
            return new TaskResult(
                taskId: $task->id,
                agentId: $this->agent->id(),
                text: $result->text(),
                agentResult: $result,
            );
        }

        if ($result instanceof MultiAgentRunResult) {
            return new TaskResult(
                taskId: $task->id,
                agentId: $this->agent->id(),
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
