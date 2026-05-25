<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\A2A\AgentExecutor;
use Strands\A2A\Task;
use Strands\Agent\AgentBase;
use Strands\Agent\AgentResult;
use Strands\Agent\InvokeOptions;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\MultiAgentOrchestrator;
use Strands\MultiAgent\MultiAgentRunResult;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\MultiAgentStepResult;
use Strands\MultiAgent\SharedContext;

final class AgentExecutorCoverageTest extends TestCase
{
    public function testExecuteMergesInvocationOptionsAndInjectsRequestContext(): void
    {
        $agent = new class implements AgentBase {
            public mixed $capturedInput = null;
            public ?InvokeOptions $capturedOptions = null;

            public function id(): string
            {
                return "worker";
            }

            public function name(): string
            {
                return "worker";
            }

            public function description(): ?string
            {
                return "Worker agent";
            }

            public function invoke(
                string|\Strands\Messages\ContentBlock|array $input,
                ?InvokeOptions $options = null,
            ): AgentResult {
                $this->capturedInput = $input;
                $this->capturedOptions = $options;

                return new AgentResult(
                    lastMessage: Message::assistant("done"),
                    stopReason: StopReason::EndTurn,
                    messages: [Message::assistant("done")],
                    invocationState: $options?->invocationState ?? [],
                );
            }
        };
        $executor = new AgentExecutor(
            $agent,
            new InvokeOptions(
                invocationState: [
                    "shared" => "base",
                    "onlyBase" => "keep",
                ],
            ),
        );
        $task = Task::create(
            input: "ignored",
            id: "task-1",
            metadata: [
                "a2aRequestContext" => ["taskId" => "task-1"],
                "a2aContextId" => "ctx-1",
            ],
            content: [new TextBlock("hello"), new JsonBlock(["ok" => true])],
        );

        $result = $executor->execute(
            $task,
            new InvokeOptions(
                invocationState: [
                    "shared" => "call",
                    "onlyCall" => "yes",
                ],
            ),
        );

        self::assertSame("done", $result->text);
        self::assertSame("worker", $result->agentId);
        self::assertIsArray($agent->capturedInput);
        self::assertCount(2, $agent->capturedInput);
        self::assertInstanceOf(JsonBlock::class, $agent->capturedInput[1]);
        self::assertSame(
            [
                "shared" => "call",
                "onlyBase" => "keep",
                "onlyCall" => "yes",
                "a2aRequestContext" => ["taskId" => "task-1"],
                "a2a_request_context" => ["taskId" => "task-1"],
            ],
            $agent->capturedOptions?->invocationState,
        );
    }

    public function testStreamFallsBackWhenAgentDoesNotExposeStreamingMethod(): void
    {
        $agent = new class implements AgentBase {
            public function id(): string
            {
                return "worker";
            }

            public function name(): string
            {
                return "worker";
            }

            public function description(): ?string
            {
                return null;
            }

            public function invoke(
                string|\Strands\Messages\ContentBlock|array $input,
                ?InvokeOptions $options = null,
            ): AgentResult {
                return new AgentResult(
                    lastMessage: Message::assistant("fallback"),
                    stopReason: StopReason::EndTurn,
                    messages: [Message::assistant("fallback")],
                    invocationState: $options?->invocationState ?? [],
                );
            }
        };
        $executor = new AgentExecutor($agent);

        $stream = $executor->stream(Task::create("hello", "task-2"));

        self::assertSame([], iterator_to_array($stream, false));
        self::assertSame("fallback", $stream->getReturn()->text);
    }

    public function testStreamEmitsTextAndNonTextArtifactsAndCompletionStatus(): void
    {
        $agent = new class implements AgentBase {
            public function id(): string
            {
                return "worker";
            }

            public function name(): string
            {
                return "worker";
            }

            public function description(): ?string
            {
                return null;
            }

            public function invoke(
                string|\Strands\Messages\ContentBlock|array $input,
                ?InvokeOptions $options = null,
            ): AgentResult {
                return new AgentResult(
                    lastMessage: Message::assistant("final"),
                    stopReason: StopReason::EndTurn,
                    messages: [Message::assistant("final")],
                );
            }

            /** @return \Generator<int, object, mixed, AgentResult> */
            public function stream(
                string|\Strands\Messages\ContentBlock|array $input,
                ?InvokeOptions $options = null,
            ): \Generator {
                yield new ModelContentBlockDeltaEvent([
                    "type" => "textDelta",
                    "text" => "hello ",
                ]);
                yield new JsonBlock(["ok" => true]);

                return new AgentResult(
                    lastMessage: Message::assistant("final"),
                    stopReason: StopReason::EndTurn,
                    messages: [Message::assistant("final")],
                );
            }
        };
        $executor = new AgentExecutor($agent);
        $stream = $executor->stream(
            Task::create("hello", "task-3", ["a2aContextId" => "ctx-3"]),
        );
        $events = iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertCount(5, $events);
        self::assertSame("task", $events[0]->type);
        self::assertSame("ctx-3", $events[0]->data["contextId"]);
        self::assertSame("artifactUpdate", $events[1]->type);
        self::assertSame(
            "hello ",
            $events[1]->data["artifact"]["parts"][0]["text"],
        );
        self::assertFalse($events[1]->data["append"]);
        self::assertSame("artifactUpdate", $events[2]->type);
        self::assertSame(
            ["kind" => "data", "data" => ["ok" => true]],
            $events[2]->data["artifact"]["parts"][0],
        );
        self::assertTrue($events[2]->data["lastChunk"]);
        self::assertSame("artifactUpdate", $events[3]->type);
        self::assertTrue($events[3]->data["append"]);
        self::assertTrue($events[3]->data["lastChunk"]);
        self::assertSame("", $events[3]->data["artifact"]["parts"][0]["text"]);
        self::assertSame("statusUpdate", $events[4]->type);
        self::assertSame("completed", $events[4]->data["status"]["state"]);
        self::assertSame("final", $result->text);
    }

    public function testStreamConvertsThrownExceptionsIntoFailedTaskResults(): void
    {
        $agent = new class implements AgentBase {
            public function id(): string
            {
                return "worker";
            }

            public function name(): string
            {
                return "worker";
            }

            public function description(): ?string
            {
                return null;
            }

            public function invoke(
                string|\Strands\Messages\ContentBlock|array $input,
                ?InvokeOptions $options = null,
            ): AgentResult {
                return new AgentResult(
                    lastMessage: Message::assistant("unused"),
                    stopReason: StopReason::EndTurn,
                    messages: [Message::assistant("unused")],
                );
            }

            /** @return \Generator<int, object, mixed, AgentResult> */
            public function stream(
                string|\Strands\Messages\ContentBlock|array $input,
                ?InvokeOptions $options = null,
            ): \Generator {
                throw new \RuntimeException("boom");
                yield new TextBlock("unreachable");
            }
        };
        $executor = new AgentExecutor($agent);
        $stream = $executor->stream(Task::create("hello", "task-4"));
        $events = iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertCount(2, $events);
        self::assertSame("task", $events[0]->type);
        self::assertSame("statusUpdate", $events[1]->type);
        self::assertSame("failed", $events[1]->data["status"]["state"]);
        self::assertSame(
            "Agent execution failed: boom",
            $events[1]->data["status"]["message"]["parts"][0]["text"],
        );
        self::assertSame(StopReason::Error, $result->stopReason);
        self::assertSame("boom", $result->metadata["error"]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExecuteAndStreamMapMultiAgentResults(): void
    {
        ini_set("memory_limit", "1024M");

        $orchestrator = new class implements MultiAgentOrchestrator {
            public function id(): string
            {
                return "swarm";
            }

            public function name(): string
            {
                return "swarm";
            }

            public function description(): ?string
            {
                return "Swarm";
            }

            public function run(
                string|\Strands\Messages\ContentBlock|array $input,
                ?InvokeOptions $options = null,
            ): MultiAgentRunResult {
                return AgentExecutorCoverageTest::multiAgentResultFactory(
                    MultiAgentStatus::Failed,
                    "failed result",
                    ["alpha", "beta"],
                );
            }

            /** @return \Generator<int, object, mixed, MultiAgentRunResult> */
            public function stream(
                string|\Strands\Messages\ContentBlock|array $input,
                ?InvokeOptions $options = null,
            ): \Generator {
                yield new MultiAgentEvent("nested", [
                    "event" => new ModelContentBlockDeltaEvent([
                        "type" => "textDelta",
                        "text" => "partial",
                    ]),
                ]);

                return AgentExecutorCoverageTest::multiAgentResultFactory(
                    MultiAgentStatus::Interrupted,
                    "Need more input",
                    ["router", "writer"],
                );
            }
        };
        $executor = new AgentExecutor($orchestrator);

        $executeResult = $executor->execute(Task::create("plan", "task-5"));
        self::assertSame("failed result", $executeResult->text);
        self::assertSame(
            "failed",
            $executeResult->metadata["multiAgentStatus"],
        );
        self::assertSame(["alpha", "beta"], $executeResult->metadata["path"]);

        $stream = $executor->stream(Task::create("plan", "task-6"));
        $events = iterator_to_array($stream, false);
        $streamResult = $stream->getReturn();

        self::assertCount(4, $events);
        self::assertSame("task", $events[0]->type);
        self::assertSame("artifactUpdate", $events[1]->type);
        self::assertSame(
            "partial",
            $events[1]->data["artifact"]["parts"][0]["text"],
        );
        self::assertSame("artifactUpdate", $events[2]->type);
        self::assertTrue($events[2]->data["append"]);
        self::assertSame("", $events[2]->data["artifact"]["parts"][0]["text"]);
        self::assertSame("statusUpdate", $events[3]->type);
        self::assertSame("input-required", $events[3]->data["status"]["state"]);
        self::assertSame(
            "Need more input",
            $events[3]->data["status"]["message"]["parts"][0]["text"],
        );
        self::assertSame("Need more input", $streamResult->text);
        self::assertSame(
            "interrupted",
            $streamResult->metadata["multiAgentStatus"],
        );
        self::assertSame(["router", "writer"], $streamResult->metadata["path"]);
    }

    public static function multiAgentResultFactory(
        MultiAgentStatus $status,
        string $text,
        array $path,
    ): MultiAgentRunResult {
        $agentResult = new AgentResult(
            lastMessage: Message::assistant($text),
            stopReason: StopReason::EndTurn,
            messages: [Message::assistant($text)],
        );

        return new class ($status, $text, $path, $agentResult) implements
            MultiAgentRunResult
        {
            /** @param list<string> $path */
            public function __construct(
                private MultiAgentStatus $status,
                private string $text,
                private array $path,
                private AgentResult $agentResult,
            ) {
            }

            public function status(): MultiAgentStatus
            {
                return $this->status;
            }

            public function last(): MultiAgentStepResult
            {
                return new class (
                    $this->status,
                    $this->text,
                    $this->agentResult,
                ) implements MultiAgentStepResult {
                    public function __construct(
                        private MultiAgentStatus $status,
                        private string $text,
                        private AgentResult $agentResult,
                    ) {
                    }

                    public function nodeId(): string
                    {
                        return "node-1";
                    }

                    public function executorId(): string
                    {
                        return "executor-1";
                    }

                    public function executorName(): string
                    {
                        return "Executor";
                    }

                    public function status(): MultiAgentStatus
                    {
                        return $this->status;
                    }

                    public function output(): AgentResult|MultiAgentRunResult
                    {
                        return $this->agentResult;
                    }

                    public function text(): string
                    {
                        return $this->text;
                    }

                    public function agentResults(): array
                    {
                        return [$this->agentResult];
                    }

                    public function jsonSerialize(): array
                    {
                        return ["text" => $this->text];
                    }
                };
            }

            public function nodeResults(): array
            {
                return [$this->last()];
            }

            public function text(): string
            {
                return $this->text;
            }

            public function path(): array
            {
                return $this->path;
            }

            public function agentResults(): array
            {
                return [$this->agentResult];
            }

            public function interrupts(): array
            {
                return [];
            }

            public function shared(): SharedContext
            {
                return new SharedContext();
            }

            public function failureReason(): ?string
            {
                return $this->status === MultiAgentStatus::Failed
                    ? $this->text
                    : null;
            }

            public function jsonSerialize(): array
            {
                return [
                    "status" => $this->status->value,
                    "text" => $this->text,
                    "path" => $this->path,
                ];
            }
        };
    }
}
