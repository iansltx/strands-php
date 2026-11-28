<?php

declare(strict_types=1);

namespace Strands\A2A;

use Strands\Agent\AgentResult;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\MultiAgent\MultiAgentRunResult;
use Strands\MultiAgent\MultiAgentStatus;

final readonly class TaskResult implements \JsonSerializable
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $taskId,
        public string $agentId,
        public string $text,
        public ?AgentResult $agentResult = null,
        public ?MultiAgentRunResult $multiAgentResult = null,
        public array $metadata = [],
        public ?StopReason $stopReason = null,
    ) {
        if ($taskId === "" || $agentId === "") {
            throw new \InvalidArgumentException(
                "A2A task and agent ids must be non-empty strings.",
            );
        }
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|null $input
     * @param array<string, mixed> $invocationState
     */
    public function toAgentResult(
        string|ContentBlock|array|null $input = null,
        array $invocationState = [],
    ): AgentResult {
        if ($this->agentResult !== null) {
            return $this->agentResult;
        }

        $messages = [];
        if ($input !== null) {
            $messages[] = Message::user($input);
        }

        $lastMessage = Message::assistant($this->text);
        $messages[] = $lastMessage;

        return new AgentResult(
            lastMessage: $lastMessage,
            stopReason: $this->stopReason(),
            messages: $messages,
            invocationState: $invocationState,
            interrupts: A2AInterrupts::fromStatus($this->remoteStatus()),
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $data = [
            "taskId" => $this->taskId,
            "agentId" => $this->agentId,
            "text" => $this->text,
            "metadata" => $this->metadata,
        ];

        if ($this->agentResult !== null) {
            $data["agentResult"] = $this->agentResult;
        }

        if ($this->multiAgentResult !== null) {
            $data["multiAgentResult"] = $this->multiAgentResult;
        }

        return $data;
    }

    private function remoteStatus(): mixed
    {
        $update = $this->metadata["a2aStatusUpdate"] ?? null;
        if (is_array($update) && isset($update["status"])) {
            return $update["status"];
        }

        $task = $this->metadata["a2aTask"] ?? null;

        return is_array($task) ? ($task["status"] ?? null) : null;
    }

    private function stopReason(): StopReason
    {
        if ($this->stopReason instanceof StopReason) {
            return $this->stopReason;
        }

        if ($this->multiAgentResult === null) {
            return StopReason::EndTurn;
        }

        return match ($this->multiAgentResult->status()) {
            MultiAgentStatus::Interrupted => StopReason::Interrupt,
            MultiAgentStatus::Failed => StopReason::Error,
            default => StopReason::EndTurn,
        };
    }
}
