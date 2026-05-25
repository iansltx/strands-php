<?php

declare(strict_types=1);

namespace Strands\A2A;

use Generator;
use GuzzleHttp\ClientInterface;
use Strands\Agent\AgentBase;
use Strands\Agent\AgentEvent;
use Strands\Agent\AgentResult;
use Strands\Agent\InvokeOptions;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\MultiAgent\ExecutionSupport;

final class A2AAgent implements AgentBase
{
    public function __construct(
        private readonly TaskDispatcher $dispatcher,
        private string $executorId,
        private ?string $name = null,
        private ?string $description = null,
    ) {
        if ($executorId === "") {
            throw new \InvalidArgumentException(
                "A2A agent executor id must be a non-empty string.",
            );
        }
    }

    /** @param array<string, string> $headers */
    public static function remote(
        string $endpoint,
        ?ClientInterface $client = null,
        ?string $executorId = null,
        ?string $name = null,
        ?string $description = null,
        array $headers = [],
    ): self {
        return self::fromRemoteConfig(
            new A2ARemoteConfig(
                endpoint: $endpoint,
                client: $client,
                headers: $headers,
                executorId: $executorId,
                name: $name,
                description: $description,
            ),
        );
    }

    public static function fromRemoteConfig(A2ARemoteConfig $config): self
    {
        return new self(
            dispatcher: new A2ARemoteTransport($config),
            executorId: $config->defaultExecutorId(),
            name: $config->name,
            description: $config->description,
        );
    }

    public function id(): string
    {
        return $this->executorId;
    }

    public function name(): string
    {
        return $this->name ?? $this->executorId;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function dispatch(
        Task $task,
        ?InvokeOptions $options = null,
    ): TaskResult {
        $result = $this->dispatcher->dispatch(
            $this->executorId,
            $task,
            $options,
        );
        $this->hydrateRemoteMetadata();

        return $result;
    }

    public function agentCard(): A2AAgentCard
    {
        if ($this->dispatcher instanceof A2ARemoteTransport) {
            $card = $this->dispatcher->discoverAgentCard();
            $this->hydrateFromCard($card);

            return $card;
        }

        return new A2AAgentCard(
            name: $this->name(),
            description: $this->description ?? "",
            version: "local",
            defaultInputModes: ["text/plain"],
            defaultOutputModes: ["text/plain"],
        );
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function invoke(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): AgentResult {
        return $this->invokeTask($input, options: $options)->toAgentResult(
            $input,
            $options !== null ? $options->invocationState : [],
        );
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, AgentResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        $stream = $this->streamTask($input, options: $options);
        foreach ($stream as $event) {
            yield new AgentEvent("a2a_stream", $event->jsonSerialize());
        }

        return $stream
            ->getReturn()
            ->toAgentResult(
                $input,
                $options !== null ? $options->invocationState : [],
            );
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @param array<string, mixed> $metadata
     */
    public function invokeTask(
        string|ContentBlock|array $input,
        ?string $taskId = null,
        array $metadata = [],
        ?InvokeOptions $options = null,
    ): TaskResult {
        $normalizedInput = ExecutionSupport::inputToText($input);
        $task = Task::create(
            input: $normalizedInput,
            id: $taskId ?? $this->taskIdFor($normalizedInput, $metadata),
            metadata: $metadata,
            content: Message::user($input)->content,
        );

        return $this->dispatch($task, $options);
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @param array<string, mixed> $metadata
     * @return Generator<int, A2AStreamEvent, mixed, TaskResult>
     */
    public function streamTask(
        string|ContentBlock|array $input,
        ?string $taskId = null,
        array $metadata = [],
        ?InvokeOptions $options = null,
    ): Generator {
        $normalizedInput = ExecutionSupport::inputToText($input);
        $task = Task::create(
            input: $normalizedInput,
            id: $taskId ?? $this->taskIdFor($normalizedInput, $metadata),
            metadata: $metadata,
            content: Message::user($input)->content,
        );

        $result = yield from $this->dispatcher->stream(
            $this->executorId,
            $task,
            $options,
        );
        $this->hydrateRemoteMetadata();

        return $result;
    }

    /** @param array<string, mixed> $metadata */
    private function taskIdFor(string $input, array $metadata): string
    {
        $encodedMetadata = json_encode(
            $metadata,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $hash = sha1(
            $this->executorId . "|" . $input . "|" . ($encodedMetadata ?: "{}"),
        );

        return sprintf("%s-%s", $this->executorId, substr($hash, 0, 12));
    }

    private function hydrateRemoteMetadata(): void
    {
        if (!$this->dispatcher instanceof A2ARemoteTransport) {
            return;
        }

        $card = $this->dispatcher->cachedAgentCard();
        if ($card instanceof A2AAgentCard) {
            $this->hydrateFromCard($card);
        }
    }

    private function hydrateFromCard(A2AAgentCard $card): void
    {
        if ($this->name === null && $card->name !== "") {
            $this->name = $card->name;
        }

        if ($this->description === null && $card->description !== "") {
            $this->description = $card->description;
        }
    }
}
