<?php

declare(strict_types=1);

namespace Strands\Session;

final readonly class SnapshotLocation implements \JsonSerializable
{
    public function __construct(
        public string $sessionId,
        public SnapshotScope $scope,
        public string $scopeId,
    ) {
        self::assertIdentifier($sessionId, "Session id");
        self::assertIdentifier($scopeId, "Scope id");
    }

    public static function agent(string $sessionId, string $agentId): self
    {
        return new self($sessionId, SnapshotScope::Agent, $agentId);
    }

    public static function multiAgent(
        string $sessionId,
        string $multiAgentId,
    ): self {
        return new self(
            $sessionId,
            SnapshotScope::MultiAgent,
            $multiAgentId,
        );
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            sessionId: (string) ($data["sessionId"] ?? $data["session_id"] ?? ""),
            scope: SnapshotScope::fromValue(
                (string) ($data["scope"] ?? SnapshotScope::Agent->value),
            ),
            scopeId: (string) ($data["scopeId"] ?? $data["scope_id"] ?? ""),
        );
    }

    /** @return array{sessionId: string, scope: string, scopeId: string} */
    public function toArray(): array
    {
        return [
            "sessionId" => $this->sessionId,
            "scope" => $this->scope->value,
            "scopeId" => $this->scopeId,
        ];
    }

    /** @return array{sessionId: string, scope: string, scopeId: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function assertIdentifier(string $value, string $label): void
    {
        if ($value === "") {
            throw new \InvalidArgumentException(
                sprintf("%s must be a non-empty string.", $label),
            );
        }

        if (str_contains($value, "/") || str_contains($value, "\\")) {
            throw new \InvalidArgumentException(
                sprintf("%s must not contain path separators.", $label),
            );
        }
    }
}
