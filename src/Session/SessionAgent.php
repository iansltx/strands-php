<?php

declare(strict_types=1);

namespace Strands\Session;

use Strands\Agent\Agent;
use Strands\Agent\Snapshot;

final readonly class SessionAgent implements \JsonSerializable
{
    public string $createdAt;
    public string $updatedAt;

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $conversationManagerState
     * @param array<string, mixed> $internalState
     */
    public function __construct(
        public string $agentId,
        public array $state = [],
        public array $conversationManagerState = [],
        public array $internalState = [],
        ?string $createdAt = null,
        ?string $updatedAt = null,
    ) {
        if ($agentId === "") {
            throw new \InvalidArgumentException(
                "Session agent id must be a non-empty string.",
            );
        }

        $now = self::utcNowIso();
        $this->createdAt = $createdAt ?? $now;
        $this->updatedAt = $updatedAt ?? $now;
    }

    public static function fromAgent(Agent $agent): self
    {
        $snapshot = $agent->takeSnapshot();

        return new self(
            agentId: $agent->id(),
            state: $snapshot->appState,
            conversationManagerState: $snapshot->conversationManagerState,
            internalState: [
                "interrupt_state" => $snapshot->interruptState,
                "model_state" => $snapshot->modelState,
            ],
        );
    }

    /** @param array<string, mixed> $data */
    public static function fromDict(array $data): self
    {
        $state = $data["state"] ?? [];
        $conversationManagerState =
            $data["conversation_manager_state"] ??
            $data["conversationManagerState"] ??
            [];
        $internalState =
            $data["_internal_state"] ??
            $data["internalState"] ??
            [];

        return new self(
            agentId: (string) ($data["agent_id"] ?? $data["agentId"] ?? ""),
            state: is_array($state) ? self::stringKeyed($state) : [],
            conversationManagerState: is_array($conversationManagerState)
                ? self::stringKeyed($conversationManagerState)
                : [],
            internalState: is_array($internalState)
                ? self::stringKeyed($internalState)
                : [],
            createdAt: self::stringOrNull($data["created_at"] ?? $data["createdAt"] ?? null),
            updatedAt: self::stringOrNull($data["updated_at"] ?? $data["updatedAt"] ?? null),
        );
    }

    public function initializeInternalState(Agent $agent): void
    {
        $snapshot = $agent->takeSnapshot();
        $agent->loadSnapshot(
            new Snapshot(
                messages: $snapshot->messages,
                appState: $this->state,
                modelState: is_array($this->internalState["model_state"] ?? null)
                    ? self::stringKeyed($this->internalState["model_state"])
                    : $snapshot->modelState,
                systemPrompt: $snapshot->systemPrompt,
                conversationManagerClass: $snapshot->conversationManagerClass,
                conversationManagerState: $this->conversationManagerState,
                interruptState: is_array($this->internalState["interrupt_state"] ?? null)
                    ? self::stringKeyed($this->internalState["interrupt_state"])
                    : $snapshot->interruptState,
            ),
        );
    }

    public function withCreatedAt(string $createdAt): self
    {
        return new self(
            agentId: $this->agentId,
            state: $this->state,
            conversationManagerState: $this->conversationManagerState,
            internalState: $this->internalState,
            createdAt: $createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /** @return array<string, mixed> */
    public function toDict(): array
    {
        return [
            "agent_id" => $this->agentId,
            "state" => $this->state,
            "conversation_manager_state" => $this->conversationManagerState,
            "_internal_state" => $this->internalState,
            "created_at" => $this->createdAt,
            "updated_at" => $this->updatedAt,
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->toDict();
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toDict();
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $value): array
    {
        $normalized = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $normalized[$key] = $item;
            }
        }

        return $normalized;
    }

    private static function utcNowIso(): string
    {
        return new \DateTimeImmutable("now", new \DateTimeZone("UTC"))->format(
            "Y-m-d\TH:i:s.u\Z",
        );
    }
}
