<?php

declare(strict_types=1);

namespace Strands\A2A;

use Generator;
use Strands\Agent\InvokeOptions;

final class Server implements TaskDispatcher
{
    /** @var array<string, TaskExecutor> */
    private array $executors = [];

    private TaskStore $taskStore;

    /** Override for the URL advertised in the AgentCard; null falls back to the per-call URL. */
    private ?string $agentCardUrl = null;

    /** @param list<TaskExecutor>|array<string, TaskExecutor> $executors */
    public function __construct(
        array $executors = [],
        private ?A2AAgentCard $agentCard = null,
        ?TaskStore $taskStore = null,
    ) {
        $this->taskStore = $taskStore ?? new InMemoryTaskStore();
        foreach ($executors as $executor) {
            $this->register($executor);
        }
    }

    public function register(TaskExecutor $executor): self
    {
        $id = $executor->id();
        if ($id === "") {
            throw new \InvalidArgumentException(
                "A2A executor id must be a non-empty string.",
            );
        }

        if (isset($this->executors[$id])) {
            throw new \InvalidArgumentException(
                sprintf('A2A executor "%s" is already registered.', $id),
            );
        }

        $this->executors[$id] = $executor;

        return $this;
    }

    /** @return array<string, TaskExecutor> */
    public function executors(): array
    {
        return $this->executors;
    }

    public function taskStore(): TaskStore
    {
        return $this->taskStore;
    }

    /**
     * The URL advertised in the AgentCard: the override when set, else `$fallback`.
     *
     * Defaults to the per-call URL so the card can advertise a custom base (upstream commit
     * 5afa2901, e.g. without a trailing slash or behind a different gateway host).
     */
    public function agentCardUrl(string $fallback = "/a2a"): string
    {
        return $this->agentCardUrl ?? $fallback;
    }

    /**
     * Override the URL advertised in the AgentCard; pass null to clear the override.
     */
    public function setAgentCardUrl(?string $url): self
    {
        $this->agentCardUrl = $url;

        return $this;
    }

    public function agentCard(string $url = "/a2a"): A2AAgentCard
    {
        $url = $this->agentCardUrl($url);

        if ($this->agentCard instanceof A2AAgentCard) {
            return $this->agentCard;
        }

        return new A2AAgentCard(
            name: "Strands A2A Server",
            description: "A2A-compatible Strands PHP server.",
            version: "local",
            url: $url,
            capabilities: ["streaming" => true],
            defaultInputModes: [
                "text/plain",
                "application/json",
                "image/*",
                "application/pdf",
                "video/*",
            ],
            defaultOutputModes: [
                "text/plain",
                "application/json",
                "image/*",
                "application/pdf",
                "video/*",
            ],
            skills: array_map(
                static fn(string $id): array => [
                    "id" => $id,
                    "name" => $id,
                    "description" => "A2A executor " . $id,
                    "tags" => [],
                ],
                array_keys($this->executors),
            ),
            supportedInterfaces: [
                [
                    "url" => $url,
                    "protocolBinding" => "HTTP+JSON",
                    "protocolVersion" => "1.0",
                ],
                [
                    "url" => $url,
                    "protocolBinding" => "JSONRPC",
                    "protocolVersion" => "1.0",
                ],
            ],
        );
    }

    public function httpHandler(
        ?A2AAgentCard $agentCard = null,
        string $basePath = "/a2a",
        ?TaskStore $taskStore = null,
        string $publicUrl = "",
    ): HttpHandler {
        return new HttpHandler(
            server: $this,
            agentCard: $agentCard ?? $this->agentCard,
            basePath: $basePath,
            taskStore: $taskStore,
            publicUrl: $publicUrl,
        );
    }

    public function handle(
        HttpRequest|\Psr\Http\Message\ServerRequestInterface $request,
    ): HttpResponse {
        return $this->httpHandler()->handle($request);
    }

    public function dispatch(
        string $executorId,
        Task $task,
        ?InvokeOptions $options = null,
    ): TaskResult {
        if (!isset($this->executors[$executorId])) {
            throw new \OutOfBoundsException(
                sprintf('A2A executor "%s" is not registered.', $executorId),
            );
        }

        return $this->executors[$executorId]->execute($task, $options);
    }

    /** @return Generator<int, A2AStreamEvent, mixed, TaskResult> */
    public function stream(
        string $executorId,
        Task $task,
        ?InvokeOptions $options = null,
    ): Generator {
        if (!isset($this->executors[$executorId])) {
            throw new \OutOfBoundsException(
                sprintf('A2A executor "%s" is not registered.', $executorId),
            );
        }

        $executor = $this->executors[$executorId];
        if ($executor instanceof StreamingTaskExecutor) {
            return yield from $executor->stream($task, $options);
        }

        $empty = [];
        yield from $empty;

        return $executor->execute($task, $options);
    }
}
