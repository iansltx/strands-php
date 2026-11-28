<?php

declare(strict_types=1);

namespace Strands\A2A;

use Generator;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Strands\Agent\InvokeOptions;
use Strands\Messages\StopReason;
use Strands\Support\Json;

final class A2ARemoteTransport implements TaskDispatcher
{
    private ClientInterface $client;

    private ?A2AAgentCard $agentCard = null;

    private ?string $interfaceUrl = null;

    private ?string $protocolBinding = null;

    public function __construct(private readonly A2ARemoteConfig $config)
    {
        $this->client = $config->client ?? new Client();
    }

    public function dispatch(
        string $executorId,
        Task $task,
        ?InvokeOptions $options = null,
    ): TaskResult {
        $this->resolveRemoteInterface();

        return match ($this->protocolBinding) {
            "JSONRPC" => $this->dispatchJsonRpc($executorId, $task),
            default => $this->dispatchHttpJson($executorId, $task),
        };
    }

    /** @return Generator<int, A2AStreamEvent, mixed, TaskResult> */
    public function stream(
        string $executorId,
        Task $task,
        ?InvokeOptions $options = null,
    ): Generator {
        $this->resolveRemoteInterface();

        if (!$this->agentCard()?->supportsStreaming()) {
            $empty = [];
            yield from $empty;

            return $this->dispatch($executorId, $task, $options);
        }

        return match ($this->protocolBinding) {
            "JSONRPC" => (yield from $this->streamJsonRpc($executorId, $task)),
            default => (yield from $this->streamHttpJson($executorId, $task)),
        };
    }

    public function discoverAgentCard(): A2AAgentCard
    {
        if ($this->agentCard instanceof A2AAgentCard) {
            return $this->agentCard;
        }

        $response = $this->client->request(
            "GET",
            $this->config->discoveredCardUrl(),
            [
                "headers" => $this->headers(["Accept" => "application/json"]),
                "http_errors" => false,
            ],
        );

        $body = (string) $response->getBody();
        if ($response->getStatusCode() >= 400) {
            throw new \RuntimeException(
                sprintf(
                    "A2A agent card discovery failed with status %d.",
                    $response->getStatusCode(),
                ),
            );
        }

        $this->agentCard = A2AAgentCard::fromArray(Json::decodeObject($body));

        return $this->agentCard;
    }

    public function cachedAgentCard(): ?A2AAgentCard
    {
        return $this->agentCard;
    }

    private function dispatchHttpJson(
        string $executorId,
        Task $task,
    ): TaskResult {
        $response = $this->client->request(
            "POST",
            $this->messageEndpoint("message:send"),
            [
                "headers" => $this->headers([
                    "Accept" => "application/json",
                    "Content-Type" => "application/json",
                ]),
                "body" => Json::encode($this->sendMessageRequest($task)),
                "http_errors" => false,
            ],
        );

        return $this->taskResultFromResponse(
            $executorId,
            $task,
            $this->decodeJsonResponse($response),
        );
    }

    /** @return Generator<int, A2AStreamEvent, mixed, TaskResult> */
    private function streamHttpJson(string $executorId, Task $task): Generator
    {
        $response = $this->client->request(
            "POST",
            $this->messageEndpoint("message:stream"),
            [
                "headers" => $this->headers([
                    "Accept" => "text/event-stream",
                    "Content-Type" => "application/json",
                ]),
                "body" => Json::encode($this->sendMessageRequest($task)),
                "http_errors" => false,
            ],
        );
        $this->ensureSuccessful($response, "A2A streaming request");

        $state = $this->emptyStreamState();
        foreach ($this->ssePayloads($response->getBody()) as $payload) {
            $state = $this->accumulateStreamPayload($state, $payload);
            yield $this->streamEventFromPayload($payload);
        }

        return $this->taskResultFromStreamState($executorId, $task, $state);
    }

    private function dispatchJsonRpc(string $executorId, Task $task): TaskResult
    {
        $response = $this->client->request("POST", $this->interfaceUrl(), [
            "headers" => $this->headers([
                "Accept" => "application/json",
                "Content-Type" => "application/json",
            ]),
            "body" => Json::encode([
                "jsonrpc" => "2.0",
                "id" => $task->id,
                "method" => "SendMessage",
                "params" => $this->sendMessageRequest($task),
            ]),
            "http_errors" => false,
        ]);

        $decoded = $this->decodeJsonResponse($response);
        if (isset($decoded["error"]) && is_array($decoded["error"])) {
            throw new \RuntimeException(
                "A2A JSON-RPC request failed: " .
                    (string) ($decoded["error"]["message"] ?? "unknown error") .
                    ".",
            );
        }

        if (!isset($decoded["result"]) || !is_array($decoded["result"])) {
            throw new \RuntimeException(
                "A2A JSON-RPC response did not include a result object.",
            );
        }

        return $this->taskResultFromResponse(
            $executorId,
            $task,
            $decoded["result"],
        );
    }

    /** @return Generator<int, A2AStreamEvent, mixed, TaskResult> */
    private function streamJsonRpc(string $executorId, Task $task): Generator
    {
        $response = $this->client->request("POST", $this->interfaceUrl(), [
            "headers" => $this->headers([
                "Accept" => "text/event-stream",
                "Content-Type" => "application/json",
            ]),
            "body" => Json::encode([
                "jsonrpc" => "2.0",
                "id" => $task->id,
                "method" => "SendStreamingMessage",
                "params" => $this->sendMessageRequest($task),
            ]),
            "http_errors" => false,
        ]);
        $this->ensureSuccessful($response, "A2A JSON-RPC streaming request");

        $state = $this->emptyStreamState();
        foreach ($this->ssePayloads($response->getBody()) as $payload) {
            if (isset($payload["error"]) && is_array($payload["error"])) {
                throw new \RuntimeException(
                    "A2A JSON-RPC stream failed: " .
                        (string) ($payload["error"]["message"] ??
                            "unknown error") .
                        ".",
                );
            }

            if (!isset($payload["result"]) || !is_array($payload["result"])) {
                throw new \RuntimeException(
                    "A2A JSON-RPC stream payload did not include a result object.",
                );
            }

            $result = $payload["result"];
            $state = $this->accumulateStreamPayload($state, $result);
            yield $this->streamEventFromPayload($result);
        }

        return $this->taskResultFromStreamState($executorId, $task, $state);
    }

    private function resolveRemoteInterface(): void
    {
        if ($this->interfaceUrl !== null && $this->protocolBinding !== null) {
            return;
        }

        $interface = $this->discoverAgentCard()->preferredInterface();
        if ($interface === null) {
            throw new \RuntimeException(
                "A2A agent card did not expose a supported remote interface.",
            );
        }

        $url = $interface["url"] ?? null;
        if (!is_string($url) || $url === "") {
            throw new \RuntimeException(
                "A2A agent interface URL must be a non-empty string.",
            );
        }

        $this->interfaceUrl = $url;
        $this->protocolBinding = strtoupper(
            (string) ($interface["protocolBinding"] ?? "HTTP+JSON"),
        );
    }

    /** @param array<string, mixed> $payload */
    private function taskResultFromResponse(
        string $executorId,
        Task $requestTask,
        array $payload,
    ): TaskResult {
        if (isset($payload["task"]) && is_array($payload["task"])) {
            /** @var array<string, mixed> $taskPayload */
            $taskPayload = $payload["task"];

            return $this->taskResultFromTaskPayload(
                $executorId,
                $requestTask,
                $taskPayload,
            );
        }

        if (isset($payload["message"]) && is_array($payload["message"])) {
            /** @var array<string, mixed> $messagePayload */
            $messagePayload = $payload["message"];

            return new TaskResult(
                taskId: $requestTask->id,
                agentId: $executorId,
                text: $this->textFromMessage($messagePayload),
                metadata: [
                    "a2aProtocolBinding" => $this->protocolBinding,
                    "a2aMessage" => $messagePayload,
                ],
            );
        }

        throw new \RuntimeException(
            "A2A response did not contain a task or message payload.",
        );
    }

    /**
     * @param array{task: array<string, mixed>|null, message: array<string, mixed>|null, statusUpdate: array<string, mixed>|null, artifacts: array<string, array<string, mixed>>} $state
     */
    private function taskResultFromStreamState(
        string $executorId,
        Task $requestTask,
        array $state,
    ): TaskResult {
        if ($state["task"] !== null || ($state["artifacts"] !== [] && $state["statusUpdate"] !== null)) {
            $taskPayload = $state["task"] ?? [
                "id" => $state["statusUpdate"]["taskId"] ?? $requestTask->id,
            ];
            $taskPayload["contextId"] ??= $state["statusUpdate"]["contextId"] ?? null;
            if ($state["artifacts"] !== []) {
                $taskPayload["artifacts"] = array_values($state["artifacts"]);
            }

            return $this->taskResultFromTaskPayload(
                $executorId,
                $requestTask,
                $taskPayload,
                $state["statusUpdate"],
            );
        }

        if ($state["message"] !== null) {
            return new TaskResult(
                taskId: $requestTask->id,
                agentId: $executorId,
                text: $this->textFromMessage($state["message"]),
                metadata: [
                    "a2aProtocolBinding" => $this->protocolBinding,
                    "a2aMessage" => $state["message"],
                ],
            );
        }

        if ($state["statusUpdate"] !== null) {
            $statusUpdate = $state["statusUpdate"];
            $taskState = $this->taskStateFromStatusUpdate($statusUpdate);
            $metadata = [
                "a2aProtocolBinding" => $this->protocolBinding,
                "a2aStatusUpdate" => $statusUpdate,
            ];
            $contextId = $statusUpdate["contextId"] ?? null;
            if (is_string($contextId) && $contextId !== "") {
                $metadata["a2aContextId"] = $contextId;
            }
            if ($taskState !== null) {
                $metadata["a2aTaskState"] = $taskState;
            }

            return new TaskResult(
                taskId: (string) ($statusUpdate["taskId"] ?? $requestTask->id),
                agentId: $executorId,
                text: $this->textFromStatusUpdate($statusUpdate),
                metadata: $metadata,
                stopReason: $this->stopReasonFromState($taskState),
            );
        }

        throw new \RuntimeException(
            "A2A stream ended without a final task, message, or status update payload.",
        );
    }

    /**
     * @param array<string, mixed> $taskPayload
     * @param array<string, mixed>|null $statusUpdate
     */
    private function taskResultFromTaskPayload(
        string $executorId,
        Task $requestTask,
        array $taskPayload,
        ?array $statusUpdate = null,
    ): TaskResult {
        $taskId = (string) ($taskPayload["id"] ?? $requestTask->id);
        if ($statusUpdate !== null && is_array($statusUpdate["status"] ?? null)) {
            $taskPayload["status"] = $this->mergeStatus(
                $taskPayload["status"] ?? null,
                $statusUpdate["status"],
            );
            $statusUpdate["status"] = $taskPayload["status"];
        }
        $taskState = $this->taskStateFromTaskPayload($taskPayload);
        $contextId = $taskPayload["contextId"] ?? null;
        $text = $this->textFromTaskPayload($taskPayload);
        if ($text === "" && $statusUpdate !== null) {
            $text = $this->textFromStatusUpdate($statusUpdate);
        }

        $metadata = [
            "a2aProtocolBinding" => $this->protocolBinding,
            "a2aTask" => $taskPayload,
        ];
        if (is_string($taskState) && $taskState !== "") {
            $metadata["a2aTaskState"] = $taskState;
        }
        if (is_string($contextId) && $contextId !== "") {
            $metadata["a2aContextId"] = $contextId;
        }
        if ($statusUpdate !== null) {
            $metadata["a2aStatusUpdate"] = $statusUpdate;
        }

        return new TaskResult(
            taskId: $taskId,
            agentId: $executorId,
            text: $text,
            metadata: $metadata,
            stopReason: $this->stopReasonFromState($taskState),
        );
    }

    /**
     * @param array{task: array<string, mixed>|null, message: array<string, mixed>|null, statusUpdate: array<string, mixed>|null, artifacts: array<string, array<string, mixed>>} $state
     * @param array<string, mixed> $payload
     * @return array{task: array<string, mixed>|null, message: array<string, mixed>|null, statusUpdate: array<string, mixed>|null, artifacts: array<string, array<string, mixed>>}
     */
    private function accumulateStreamPayload(
        array $state,
        array $payload,
    ): array {
        if (isset($payload["task"]) && is_array($payload["task"])) {
            /** @var array<string, mixed> $taskPayload */
            $taskPayload = $payload["task"];
            if (is_array($taskPayload["status"] ?? null)) {
                $previousStatus = $state["statusUpdate"]["status"] ?? $state["task"]["status"] ?? null;
                $taskPayload["status"] = $this->mergeStatus($previousStatus, $taskPayload["status"]);
                $state["statusUpdate"] = null;
            }
            $state["task"] = $taskPayload;
            foreach ($this->artifactsFromTaskPayload($taskPayload) as $artifact) {
                $artifactId = (string) ($artifact["artifactId"] ?? "");
                if ($artifactId !== "") {
                    $state["artifacts"][$artifactId] = $artifact;
                }
            }
        }

        if (isset($payload["message"]) && is_array($payload["message"])) {
            /** @var array<string, mixed> $messagePayload */
            $messagePayload = $payload["message"];
            $state["message"] = $messagePayload;
        }

        if (
            isset($payload["statusUpdate"]) &&
            is_array($payload["statusUpdate"])
        ) {
            /** @var array<string, mixed> $statusPayload */
            $statusPayload = $payload["statusUpdate"];
            if (is_array($statusPayload["status"] ?? null)) {
                $previousStatus = $state["statusUpdate"]["status"] ?? $state["task"]["status"] ?? null;
                $statusPayload["status"] = $this->mergeStatus($previousStatus, $statusPayload["status"]);
            }
            $state["statusUpdate"] = $statusPayload;
        }

        if (
            isset($payload["artifactUpdate"]) &&
            is_array($payload["artifactUpdate"])
        ) {
            /** @var array<string, mixed> $artifactUpdate */
            $artifactUpdate = $payload["artifactUpdate"];
            $artifact = $artifactUpdate["artifact"] ?? null;
            if (is_array($artifact)) {
                $artifactId = (string) ($artifact["artifactId"] ?? "");
                if ($artifactId !== "") {
                    $append = (bool) ($artifactUpdate["append"] ?? false);
                    $existing = $state["artifacts"][$artifactId] ?? null;
                    if ($append && is_array($existing)) {
                        $existingParts = $existing["parts"] ?? [];
                        $nextParts = $artifact["parts"] ?? [];
                        if (is_array($existingParts) && is_array($nextParts)) {
                            $artifact["parts"] = array_values(
                                array_merge($existingParts, $nextParts),
                            );
                        }
                        if (
                            !isset($artifact["name"]) &&
                            isset($existing["name"])
                        ) {
                            $artifact["name"] = $existing["name"];
                        }
                    }

                    /** @var array<string, mixed> $artifact */
                    $state["artifacts"][$artifactId] = $artifact;
                }
            }
        }

        return $state;
    }

    /**
     * @return array{task: array<string, mixed>|null, message: array<string, mixed>|null, statusUpdate: array<string, mixed>|null, artifacts: array<string, array<string, mixed>>}
     */
    private function emptyStreamState(): array
    {
        return [
            "task" => null,
            "message" => null,
            "statusUpdate" => null,
            "artifacts" => [],
        ];
    }

    /** @param array<string, mixed> $payload */
    private function streamEventFromPayload(array $payload): A2AStreamEvent
    {
        foreach (["task", "message", "statusUpdate", "artifactUpdate"] as $type) {
            if (isset($payload[$type]) && is_array($payload[$type])) {
                /** @var array<string, mixed> $data */
                $data = $payload[$type];

                return new A2AStreamEvent($type, $data);
            }
        }

        throw new \RuntimeException(
            "A2A stream payload did not contain a supported event type.",
        );
    }

    /** @return Generator<int, array<string, mixed>, mixed, void> */
    private function ssePayloads(StreamInterface $stream): Generator
    {
        $buffer = "";
        $dataLines = [];

        while (!$stream->eof()) {
            $buffer .= $stream->read(8192);

            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $newline), "\r");
                $buffer = substr($buffer, $newline + 1);

                if ($line === "") {
                    if ($dataLines !== []) {
                        yield Json::decodeObject(implode("\n", $dataLines));
                        $dataLines = [];
                    }

                    continue;
                }

                if (str_starts_with($line, "data:")) {
                    $dataLines[] = ltrim(substr($line, 5));
                }
            }
        }

        $remaining = trim($buffer);
        if ($remaining !== "" && str_starts_with($remaining, "data:")) {
            $dataLines[] = ltrim(substr($remaining, 5));
        }

        if ($dataLines !== []) {
            yield Json::decodeObject(implode("\n", $dataLines));
        }
    }

    /** @return array<string, mixed> */
    private function decodeJsonResponse(ResponseInterface $response): array
    {
        $this->ensureSuccessful($response, "A2A request");

        return Json::decodeObject((string) $response->getBody());
    }

    private function ensureSuccessful(
        ResponseInterface $response,
        string $operation,
    ): void {
        if ($response->getStatusCode() >= 400) {
            throw new \RuntimeException(
                sprintf(
                    "%s failed with status %d.",
                    $operation,
                    $response->getStatusCode(),
                ),
            );
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function headers(array $headers): array
    {
        return array_replace(
            [
                "A2A-Version" => $this->config->protocolVersion,
            ],
            $this->config->headers,
            $headers,
        );
    }

    private function interfaceUrl(): string
    {
        $this->resolveRemoteInterface();

        return $this->interfaceUrl ?? $this->config->endpoint;
    }

    private function messageEndpoint(string $suffix): string
    {
        return rtrim($this->interfaceUrl(), "/") . "/" . $suffix;
    }

    /** @return array<string, mixed> */
    private function sendMessageRequest(Task $task): array
    {
        $metadata = $task->metadata;
        $parts =
            $task->content !== []
                ? A2AContentPartAdapter::contentBlocksToParts($task->content)
                : [["kind" => "text", "text" => $task->input]];
        $message = [
            "messageId" => $task->id,
            "role" => "ROLE_USER",
            "parts" => $parts,
        ];

        if (
            isset($metadata["a2aContextId"]) &&
            is_string($metadata["a2aContextId"])
        ) {
            $message["contextId"] = $metadata["a2aContextId"];
            unset($metadata["a2aContextId"]);
        }

        if (
            isset($metadata["a2aTaskId"]) &&
            is_string($metadata["a2aTaskId"])
        ) {
            $message["taskId"] = $metadata["a2aTaskId"];
            unset($metadata["a2aTaskId"]);
        }

        if (
            isset($metadata["a2aReferenceTaskIds"]) &&
            is_array($metadata["a2aReferenceTaskIds"])
        ) {
            $referenceTaskIds = [];
            foreach ($metadata["a2aReferenceTaskIds"] as $referenceTaskId) {
                if (is_string($referenceTaskId)) {
                    $referenceTaskIds[] = $referenceTaskId;
                }
            }
            if ($referenceTaskIds !== []) {
                $message["referenceTaskIds"] = $referenceTaskIds;
            }
            unset($metadata["a2aReferenceTaskIds"]);
        }

        $request = [
            "message" => $message,
            "configuration" => [
                "acceptedOutputModes" => ["text/plain"],
                "returnImmediately" => false,
            ],
        ];

        if ($metadata !== []) {
            $request["metadata"] = $metadata;
        }

        return $request;
    }

    /**
     * An input-required update may omit the message or refresh only its prose.
     * Interrupt advertisements remain current while the task is still waiting for input.
     *
     * @param array<string, mixed> $next
     * @return array<string, mixed>
     */
    private function mergeStatus(mixed $previous, array $next): array
    {
        if (
            !is_array($previous) ||
            !A2AInterrupts::isInputRequired($previous["state"] ?? null) ||
            !A2AInterrupts::isInputRequired($next["state"] ?? null) ||
            !isset($previous["message"])
        ) {
            return $next;
        }

        $message = $next["message"] ?? null;
        if ($message === null) {
            $next["message"] = $previous["message"];
        } elseif (is_array($message) && A2AInterrupts::advertisedDataParts($message) === []) {
            $advertisements = A2AInterrupts::advertisedDataParts($previous["message"]);
            if ($advertisements !== []) {
                $parts = $message["parts"] ?? [];
                $message["parts"] = array_merge(is_array($parts) ? $parts : [], $advertisements);
                $next["message"] = $message;
            }
        }

        return $next;
    }

    /** @param array<string, mixed> $taskPayload */
    private function taskStateFromTaskPayload(array $taskPayload): ?string
    {
        $status = $taskPayload["status"] ?? null;
        if (!is_array($status)) {
            return null;
        }

        $state = $status["state"] ?? null;

        return is_string($state) ? $state : null;
    }

    /** @param array<string, mixed> $statusUpdate */
    private function taskStateFromStatusUpdate(array $statusUpdate): ?string
    {
        $status = $statusUpdate["status"] ?? null;
        if (!is_array($status)) {
            return null;
        }

        $state = $status["state"] ?? null;

        return is_string($state) ? $state : null;
    }

    /** @param array<string, mixed> $taskPayload */
    private function textFromTaskPayload(array $taskPayload): string
    {
        $artifactTexts = [];
        foreach ($this->artifactsFromTaskPayload($taskPayload) as $artifact) {
            $text = $this->textFromArtifact($artifact);
            if ($text !== "") {
                $artifactTexts[] = $text;
            }
        }

        if ($artifactTexts !== []) {
            return implode("\n", $artifactTexts);
        }

        $status = $taskPayload["status"] ?? null;
        if (is_array($status)) {
            $message = $status["message"] ?? null;
            if (is_array($message)) {
                return $this->textFromMessage($message);
            }
        }

        return "";
    }

    /** @param array<string, mixed> $statusUpdate */
    private function textFromStatusUpdate(array $statusUpdate): string
    {
        $status = $statusUpdate["status"] ?? null;
        if (!is_array($status)) {
            return "";
        }

        $message = $status["message"] ?? null;
        if (!is_array($message)) {
            return "";
        }

        return $this->textFromMessage($message);
    }

    /** @param array<string, mixed> $message */
    private function textFromMessage(array $message): string
    {
        $parts = $message["parts"] ?? [];
        if (!is_array($parts)) {
            return "";
        }

        return $this->textFromParts($parts);
    }

    /** @param array<string, mixed> $artifact */
    private function textFromArtifact(array $artifact): string
    {
        $parts = $artifact["parts"] ?? [];
        if (!is_array($parts)) {
            return "";
        }

        return $this->textFromParts($parts);
    }

    /**
     * @param array<int|string, mixed> $parts
     */
    private function textFromParts(array $parts): string
    {
        $chunks = [];
        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }

            if (isset($part["text"]) && is_string($part["text"])) {
                $chunks[] = $part["text"];
                continue;
            }

            if (array_key_exists("data", $part)) {
                $chunks[] = Json::stringify($part["data"]);
                continue;
            }

            if (array_key_exists("json", $part)) {
                $chunks[] = Json::stringify($part["json"]);
                continue;
            }

            $file = $part["file"] ?? null;
            if (is_array($file)) {
                if (isset($file["uri"]) && is_string($file["uri"])) {
                    $chunks[] = $file["uri"];
                    continue;
                }

                if (isset($file["url"]) && is_string($file["url"])) {
                    $chunks[] = $file["url"];
                    continue;
                }

                if (isset($file["name"]) && is_string($file["name"])) {
                    $chunks[] = "[File: " . $file["name"] . "]";
                    continue;
                }
            }

            if (isset($part["url"]) && is_string($part["url"])) {
                $chunks[] = $part["url"];
                continue;
            }
        }

        return implode("", $chunks);
    }

    /**
     * @param array<string, mixed> $taskPayload
     * @return list<array<string, mixed>>
     */
    private function artifactsFromTaskPayload(array $taskPayload): array
    {
        $artifacts = $taskPayload["artifacts"] ?? [];
        if (!is_array($artifacts)) {
            return [];
        }

        $normalized = [];
        foreach ($artifacts as $artifact) {
            if (is_array($artifact)) {
                /** @var array<string, mixed> $artifact */
                $normalized[] = $artifact;
            }
        }

        return $normalized;
    }

    private function stopReasonFromState(?string $state): StopReason
    {
        $normalized = strtolower(
            str_replace(["TASK_STATE_", "_"], ["", "-"], $state ?? ""),
        );

        return match ($normalized) {
            "input-required", "auth-required" => StopReason::Interrupt,
            "canceled", "cancelled" => StopReason::Cancelled,
            "failed" => StopReason::Error,
            default => StopReason::EndTurn,
        };
    }

    private function agentCard(): ?A2AAgentCard
    {
        return $this->agentCard;
    }
}
