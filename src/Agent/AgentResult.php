<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Experimental\Checkpoint\Checkpoint;
use Strands\Interrupt\Interrupt;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Telemetry\EventLoopMetrics;

final readonly class AgentResult implements \JsonSerializable
{
    public Message $message;
    public EventLoopMetrics $metrics;
    public mixed $state;
    public ?int $contextSize;
    public ?int $projectedContextSize;

    /**
     * @param list<Message> $messages
     * @param array<string, mixed> $invocationState
     * @param list<Interrupt> $interrupts
     */
    public function __construct(
        public Message $lastMessage,
        public StopReason $stopReason,
        public array $messages,
        public array $invocationState = [],
        public mixed $structuredOutput = null,
        public array $interrupts = [],
        ?EventLoopMetrics $metrics = null,
        mixed $state = null,
        ?int $contextSize = null,
        ?int $projectedContextSize = null,
        public ?Checkpoint $checkpoint = null,
        // Snapshot of the actual signal, not a cooperative stop; invocation cleanup clears the live signal.
        public bool $cancelSignalSet = false,
        public ?InvocationContext $invocationContext = null,
    ) {
        $this->message = $lastMessage;
        $this->metrics = $metrics ?? new EventLoopMetrics();
        $this->state = $state ?? $invocationState;
        $this->contextSize =
            $contextSize ?? $this->metrics->latestContextSize();
        $this->projectedContextSize =
            $projectedContextSize ?? $this->metrics->projectedContextSize();
    }

    public function message(): Message
    {
        return $this->message;
    }

    public function metrics(): EventLoopMetrics
    {
        return $this->metrics;
    }

    public function state(): mixed
    {
        return $this->state;
    }

    public function structuredOutput(): mixed
    {
        return $this->structuredOutput;
    }

    public function contextSize(): ?int
    {
        return $this->contextSize;
    }

    public function projectedContextSize(): ?int
    {
        return $this->projectedContextSize;
    }

    public function text(): string
    {
        return $this->lastMessage->text();
    }

    public function isInterrupted(): bool
    {
        return $this->stopReason === StopReason::Interrupt;
    }

    public function json(): mixed
    {
        if ($this->structuredOutput !== null) {
            return $this->structuredOutput;
        }

        foreach ($this->lastMessage->content as $block) {
            if ($block instanceof JsonBlock) {
                return $block->json;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            "lastMessage" => $this->lastMessage->toArray(),
            "message" => $this->message->toArray(),
            "stopReason" => $this->stopReason->value,
            "messages" => array_map(
                static fn(Message $message): array => $message->toArray(),
                $this->messages,
            ),
            "invocationState" => $this->invocationState,
            "state" => $this->state,
            "metrics" => $this->metrics->toArray(),
            "contextSize" => $this->contextSize,
            "projectedContextSize" => $this->projectedContextSize,
            "structuredOutput" => $this->structuredOutput,
            "interrupts" => array_map(
                static fn(Interrupt $interrupt): array => $interrupt->toArray(),
                $this->interrupts,
            ),
            "checkpoint" => $this->checkpoint?->toArray(),
            "cancelSignalSet" => $this->cancelSignalSet,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
