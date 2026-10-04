<?php

declare(strict_types=1);

namespace Strands\A2A;

use Generator;
use Psr\Http\Message\ServerRequestInterface;
use Strands\Agent\InvokeOptions;
use Strands\Messages\ContentBlock;
use Strands\Messages\StopReason;
use Strands\MultiAgent\ExecutionSupport;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\Support\Json;

final class HttpHandler
{
    private TaskStore $taskStore;

    public function __construct(
        private readonly Server $server,
        private readonly ?A2AAgentCard $agentCard = null,
        private readonly string $basePath = "/a2a",
        ?TaskStore $taskStore = null,
        private readonly string $publicUrl = "",
    ) {
        if ($basePath === "") {
            throw new \InvalidArgumentException(
                "A2A HTTP handler base path must be a non-empty string.",
            );
        }

        $this->taskStore = $taskStore ?? $server->taskStore();
    }

    public function handle(HttpRequest|ServerRequestInterface $request): HttpResponse
    {
        $request = $request instanceof ServerRequestInterface
            ? HttpRequest::fromPsr($request)
            : $request;

        try {
            $method = strtoupper($request->method);
            $path = $this->normalizePath($request->path);

            if ($method === "GET" && $this->isAgentCardPath($path)) {
                return HttpResponse::json($this->card()->jsonSerialize());
            }

            if ($method !== "POST") {
                return $this->httpError(405, "Method not allowed.");
            }

            if ($path === $this->endpointPath("message:send")) {
                return HttpResponse::json($this->handleSend($request->body));
            }

            if ($path === $this->endpointPath("message:stream")) {
                return HttpResponse::eventStream(
                    $this->handleStream($request->body),
                );
            }

            if ($path === $this->normalizePath($this->basePath)) {
                return $this->handleJsonRpc($request->body);
            }

            return $this->httpError(404, "A2A endpoint not found.");
        } catch (InvalidParamsException $exception) {
            return $this->httpError(400, $exception->getMessage());
        } catch (\InvalidArgumentException $exception) {
            return $this->httpError(400, $exception->getMessage());
        } catch (\OutOfBoundsException $exception) {
            return $this->httpError(404, $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->httpError(500, $exception->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function handleSend(string $body): array
    {
        $payload = Json::decodeObject($body);
        $taskPayload = $this->executeMessage($payload);

        return ["task" => $taskPayload];
    }

    /** @return list<array<string, mixed>> */
    private function handleStream(string $body): array
    {
        $payload = Json::decodeObject($body);
        $context = $this->requestContext($payload);
        $this->taskStore->save(
            $this->taskPayload($context["task"], $context["contextId"], "working"),
        );

        $stream = $this->server->stream(
            $context["executorId"],
            $context["task"],
            $context["options"],
        );

        return $this->payloadsFromStream($stream, false, null);
    }

    private function handleJsonRpc(string $body): HttpResponse
    {
        $id = null;
        try {
            $request = Json::decodeObject($body);
            $id = $request["id"] ?? null;
            $method = isset($request["method"]) && is_string($request["method"])
                ? $request["method"]
                : "";
            $params = $request["params"] ?? [];
            if (!is_array($params)) {
                throw new \InvalidArgumentException(
                    "A2A JSON-RPC params must be an object.",
                );
            }
            /** @var array<string, mixed> $params */

            if ($this->isSendMethod($method)) {
                return HttpResponse::json([
                    "jsonrpc" => "2.0",
                    "id" => $id,
                    "result" => ["task" => $this->executeMessage($params)],
                ]);
            }

            if ($this->isStreamMethod($method)) {
                $context = $this->requestContext($params);
                $this->taskStore->save(
                    $this->taskPayload(
                        $context["task"],
                        $context["contextId"],
                        "working",
                    ),
                );
                $stream = $this->server->stream(
                    $context["executorId"],
                    $context["task"],
                    $context["options"],
                );

                return HttpResponse::eventStream(
                    $this->payloadsFromStream($stream, true, $id),
                );
            }

            if ($this->isGetTaskMethod($method)) {
                $taskId = $this->taskIdFromParams($params);
                $task = $this->taskStore->find($taskId);
                if ($task === null) {
                    return HttpResponse::json(
                        $this->jsonRpcError($id, -32004, "Task not found."),
                    );
                }

                return HttpResponse::json([
                    "jsonrpc" => "2.0",
                    "id" => $id,
                    "result" => ["task" => $task],
                ]);
            }

            return HttpResponse::json(
                $this->jsonRpcError($id, -32601, "Method not found."),
            );
        } catch (InvalidParamsException $exception) {
            return HttpResponse::json(
                $this->jsonRpcError($id, -32602, $exception->getMessage()),
            );
        } catch (\InvalidArgumentException $exception) {
            return HttpResponse::json(
                $this->jsonRpcError($id, -32600, $exception->getMessage()),
            );
        } catch (\OutOfBoundsException $exception) {
            return HttpResponse::json(
                $this->jsonRpcError($id, -32004, $exception->getMessage()),
            );
        } catch (\Throwable $exception) {
            return HttpResponse::json(
                $this->jsonRpcError($id, -32603, $exception->getMessage()),
            );
        }
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function executeMessage(array $payload): array
    {
        $context = $this->requestContext($payload);
        $this->taskStore->save(
            $this->taskPayload($context["task"], $context["contextId"], "working"),
        );
        $result = $this->server->dispatch(
            $context["executorId"],
            $context["task"],
            $context["options"],
        );
        $taskPayload = $this->taskPayloadFromResult(
            $result,
            $context["contextId"],
        );
        $this->taskStore->save($taskPayload);

        return $taskPayload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{executorId: string, task: Task, contextId: string, options: InvokeOptions|null}
     */
    private function requestContext(array $payload): array
    {
        $message = $payload["message"] ?? null;
        if (!is_array($message)) {
            throw new \InvalidArgumentException(
                "A2A request must include a message object.",
            );
        }
        /** @var array<string, mixed> $message */

        $metadata = $payload["metadata"] ?? [];
        if (!is_array($metadata)) {
            $metadata = [];
        }
        /** @var array<string, mixed> $metadata */

        $parts = $message["parts"] ?? [];
        if (!is_array($parts)) {
            throw new \InvalidArgumentException(
                "A2A request message parts must be an array.",
            );
        }

        $normalizedParts = $this->normalizeParts($parts);
        $content = A2AContentPartAdapter::partsToContentBlocks($normalizedParts);
        if ($content === []) {
            throw new \InvalidArgumentException(
                "A2A request message did not contain supported parts.",
            );
        }

        $taskId = $this->stringFrom($message, "taskId") ??
            $this->stringFrom($message, "messageId") ??
            $this->stringFrom($payload, "taskId") ??
            "task-" . substr(sha1(Json::encode($payload)), 0, 12);
        $contextId = $this->stringFrom($message, "contextId") ??
            $this->stringFrom($payload, "contextId") ??
            $this->stringFrom($metadata, "a2aContextId") ??
            "ctx-" . $taskId;
        $executorId = $this->executorId($payload, $message, $metadata);

        $requestContext = [
            "taskId" => $taskId,
            "contextId" => $contextId,
            "userMessage" => $message,
            "metadata" => $metadata,
            "configuration" => $payload["configuration"] ?? [],
        ];
        $taskMetadata = $metadata;
        $taskMetadata["a2aContextId"] = $contextId;
        $taskMetadata["a2aRequestContext"] = $requestContext;

        return [
            "executorId" => $executorId,
            "task" => Task::create(
                input: ExecutionSupport::inputToText($content),
                id: $taskId,
                metadata: $taskMetadata,
                content: $content,
            ),
            "contextId" => $contextId,
            "options" => new InvokeOptions(invocationState: [
                "a2aRequestContext" => $requestContext,
                "a2a_request_context" => $requestContext,
            ]),
        ];
    }

    /**
     * @param array<int|string, mixed> $parts
     * @return list<array<string, mixed>>
     */
    private function normalizeParts(array $parts): array
    {
        $normalized = [];
        foreach ($parts as $part) {
            if (is_array($part)) {
                /** @var array<string, mixed> $part */
                $normalized[] = $part;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $message
     * @param array<string, mixed> $metadata
     */
    private function executorId(
        array $payload,
        array $message,
        array $metadata,
    ): string {
        $messageMetadata = $message["metadata"] ?? [];
        if (!is_array($messageMetadata)) {
            $messageMetadata = [];
        }
        /** @var array<string, mixed> $messageMetadata */

        $executorId = $this->stringFrom($payload, "executorId") ??
            $this->stringFrom($metadata, "executorId") ??
            $this->stringFrom($messageMetadata, "executorId");
        if ($executorId !== null && $executorId !== "") {
            return $executorId;
        }

        $executors = $this->server->executors();
        if (count($executors) === 1) {
            return (string) array_key_first($executors);
        }

        throw new \InvalidArgumentException(
            "A2A request must specify executorId when multiple executors are registered.",
        );
    }

    /** @param array<string, mixed> $data */
    private function stringFrom(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== "" ? $value : null;
    }

    /**
     * @param Generator<int, A2AStreamEvent, mixed, TaskResult> $stream
     * @return list<array<string, mixed>>
     */
    private function payloadsFromStream(
        Generator $stream,
        bool $jsonRpc,
        mixed $id,
    ): array {
        $payloads = [];
        foreach ($stream as $event) {
            $this->recordStreamEvent($event);
            $payload = [$event->type => $event->data];
            $payloads[] = $jsonRpc
                ? ["jsonrpc" => "2.0", "id" => $id, "result" => $payload]
                : $payload;
        }

        $result = $stream->getReturn();
        if ($payloads === []) {
            $taskPayload = $this->taskPayloadFromResult(
                $result,
                $this->contextIdFromResult($result),
            );
            $this->taskStore->save($taskPayload);
            $payload = ["task" => $taskPayload];
            $payloads[] = $jsonRpc
                ? ["jsonrpc" => "2.0", "id" => $id, "result" => $payload]
                : $payload;
        }

        return $payloads;
    }

    private function recordStreamEvent(A2AStreamEvent $event): void
    {
        if ($event->type === "task") {
            $this->taskStore->save($event->data);
            return;
        }

        if ($event->type === "artifactUpdate") {
            $this->recordArtifactUpdate($event->data);
            return;
        }

        if ($event->type === "statusUpdate") {
            $this->recordStatusUpdate($event->data);
        }
    }

    /** @param array<string, mixed> $update */
    private function recordArtifactUpdate(array $update): void
    {
        $taskId = $this->stringFrom($update, "taskId");
        if ($taskId === null) {
            return;
        }

        $task = $this->taskStore->find($taskId) ?? [
            "id" => $taskId,
            "contextId" => $this->stringFrom($update, "contextId") ??
                "ctx-" . $taskId,
            "status" => ["state" => "working"],
        ];
        $artifact = $update["artifact"] ?? null;
        if (!is_array($artifact)) {
            return;
        }
        /** @var array<string, mixed> $artifact */

        $artifactId = $this->stringFrom($artifact, "artifactId");
        if ($artifactId === null) {
            return;
        }

        $artifacts = $task["artifacts"] ?? [];
        if (!is_array($artifacts)) {
            $artifacts = [];
        }

        $existingIndex = null;
        foreach ($artifacts as $index => $existing) {
            if (
                is_array($existing) &&
                ($existing["artifactId"] ?? null) === $artifactId
            ) {
                $existingIndex = $index;
                break;
            }
        }

        if (($update["append"] ?? false) === true && $existingIndex !== null) {
            /** @var array<string, mixed> $existing */
            $existing = $artifacts[$existingIndex];
            $existingParts = $existing["parts"] ?? [];
            $nextParts = $artifact["parts"] ?? [];
            if (is_array($existingParts) && is_array($nextParts)) {
                $artifact["parts"] = array_values(
                    array_merge($existingParts, $nextParts),
                );
            }
            $artifact = array_replace($existing, $artifact);
        }

        if ($existingIndex === null) {
            $artifacts[] = $artifact;
        } else {
            $artifacts[$existingIndex] = $artifact;
        }

        $task["artifacts"] = array_values($artifacts);
        $this->taskStore->save($task);
    }

    /** @param array<string, mixed> $update */
    private function recordStatusUpdate(array $update): void
    {
        $taskId = $this->stringFrom($update, "taskId");
        if ($taskId === null) {
            return;
        }

        $task = $this->taskStore->find($taskId) ?? [
            "id" => $taskId,
            "contextId" => $this->stringFrom($update, "contextId") ??
                "ctx-" . $taskId,
        ];
        if (isset($update["contextId"])) {
            $task["contextId"] = $update["contextId"];
        }
        if (isset($update["status"]) && is_array($update["status"])) {
            $task["status"] = $update["status"];
        }

        $this->taskStore->save($task);
    }

    private function contextIdFromResult(TaskResult $result): string
    {
        $contextId = $result->metadata["a2aContextId"] ?? null;

        return is_string($contextId) && $contextId !== ""
            ? $contextId
            : "ctx-" . $result->taskId;
    }

    /** @return array<string, mixed> */
    private function taskPayloadFromResult(
        TaskResult $result,
        string $contextId,
    ): array {
        $state = $this->stateFromResult($result);
        $task = [
            "id" => $result->taskId,
            "contextId" => $contextId,
            "status" => ["state" => $state],
        ];

        $parts = $this->partsFromResult($result);
        if ($parts !== []) {
            $task["artifacts"] = [[
                "artifactId" => "artifact-" . $result->taskId,
                "name" => "agent_response",
                "parts" => $parts,
            ]];
        }

        $advertisedParts = [];
        $messageText = $result->text;
        if (
            $state === "input-required" &&
            $result->agentResult !== null
        ) {
            // The interrupt ids are generated server-side, so the status message carries them in a
            // DataPart that lets a client address its response back to the interrupt that raised it.
            // stop_reason is the authoritative signal; the prose derives from interrupt details.
            $advertisedParts = A2AInterrupts::advertisementParts(
                $result->agentResult->interrupts,
            );
            $messageText = A2AInterrupts::requiresInputText(
                $result->agentResult->interrupts,
            );
        }

        if (
            in_array($state, ["input-required", "auth-required", "failed"], true) &&
            $messageText !== ""
        ) {
            $messageParts = [["kind" => "text", "text" => $messageText]];
            foreach ($advertisedParts as $advertisedPart) {
                $messageParts[] = $advertisedPart;
            }

            $task["status"]["message"] = [
                "kind" => "message",
                "messageId" => "status-" . $result->taskId,
                "role" => "agent",
                "parts" => $messageParts,
            ];
        }

        if ($result->metadata !== []) {
            $task["metadata"] = $result->metadata;
        }

        return $task;
    }

    /** @return list<array<string, mixed>> */
    private function partsFromResult(TaskResult $result): array
    {
        if ($result->agentResult !== null) {
            return A2AContentPartAdapter::contentBlocksToParts(
                $result->agentResult->lastMessage->content,
            );
        }

        if ($result->multiAgentResult !== null) {
            return [["kind" => "text", "text" => $result->multiAgentResult->text()]];
        }

        if ($result->text !== "") {
            return [["kind" => "text", "text" => $result->text]];
        }

        return [];
    }

    private function stateFromResult(TaskResult $result): string
    {
        if ($result->agentResult !== null) {
            return $this->stateFromStopReason($result->agentResult->stopReason);
        }

        if ($result->multiAgentResult !== null) {
            return match ($result->multiAgentResult->status()) {
                MultiAgentStatus::Failed => "failed",
                MultiAgentStatus::Interrupted => "input-required",
                default => "completed",
            };
        }

        if ($result->stopReason instanceof StopReason) {
            return $this->stateFromStopReason($result->stopReason);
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
            StopReason::ModelContextWindowExceeded => "failed",
            default => "completed",
        };
    }

    /** @return array<string, mixed> */
    private function taskPayload(Task $task, string $contextId, string $state): array
    {
        return [
            "id" => $task->id,
            "contextId" => $contextId,
            "status" => ["state" => $state],
        ];
    }

    private function normalizePath(string $path): string
    {
        if ($path === "") {
            return "/";
        }

        $normalized = "/" . trim($path, "/");

        return $normalized === "/" ? "/" : $normalized;
    }

    private function endpointPath(string $suffix): string
    {
        return $this->normalizePath($this->basePath . "/" . $suffix);
    }

    private function isAgentCardPath(string $path): bool
    {
        return in_array(
            $path,
            ["/.well-known/agent-card.json", "/agent-card.json"],
            true,
        );
    }

    private function card(): A2AAgentCard
    {
        if ($this->agentCard instanceof A2AAgentCard) {
            return $this->agentCard;
        }

        $url = $this->publicUrl !== ""
            ? $this->publicUrl
            : $this->normalizePath($this->basePath);

        return $this->server->agentCard($url);
    }

    private function isSendMethod(string $method): bool
    {
        return in_array($method, ["SendMessage", "sendMessage", "message/send"], true);
    }

    private function isStreamMethod(string $method): bool
    {
        return in_array(
            $method,
            ["SendStreamingMessage", "sendStreamingMessage", "message/stream"],
            true,
        );
    }

    private function isGetTaskMethod(string $method): bool
    {
        return in_array($method, ["GetTask", "getTask", "tasks/get"], true);
    }

    /** @param array<string, mixed> $params */
    private function taskIdFromParams(array $params): string
    {
        $taskId = $this->stringFrom($params, "id") ??
            $this->stringFrom($params, "taskId");
        if ($taskId === null) {
            throw new \InvalidArgumentException(
                "A2A task lookup requires id or taskId.",
            );
        }

        return $taskId;
    }

    /** @return array<string, mixed> */
    private function jsonRpcError(mixed $id, int $code, string $message): array
    {
        return [
            "jsonrpc" => "2.0",
            "id" => $id,
            "error" => ["code" => $code, "message" => $message],
        ];
    }

    private function httpError(int $statusCode, string $message): HttpResponse
    {
        return HttpResponse::json(["error" => $message], $statusCode);
    }
}
