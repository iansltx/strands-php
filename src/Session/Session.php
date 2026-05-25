<?php

declare(strict_types=1);

namespace Strands\Session;

final readonly class Session implements \JsonSerializable
{
    public string $createdAt;
    public string $updatedAt;

    public function __construct(
        public string $sessionId,
        public SessionType $sessionType = SessionType::Agent,
        ?string $createdAt = null,
        ?string $updatedAt = null,
    ) {
        if ($sessionId === "") {
            throw new \InvalidArgumentException(
                "Session id must be a non-empty string.",
            );
        }

        $now = self::utcNowIso();
        $this->createdAt = $createdAt ?? $now;
        $this->updatedAt = $updatedAt ?? $now;
    }

    /** @param array<string, mixed> $data */
    public static function fromDict(array $data): self
    {
        return new self(
            sessionId: (string) ($data["session_id"] ?? $data["sessionId"] ?? ""),
            sessionType: SessionType::fromValue(
                (string) (
                    $data["session_type"] ??
                    $data["sessionType"] ??
                    SessionType::Agent->value
                ),
            ),
            createdAt: self::stringOrNull($data["created_at"] ?? $data["createdAt"] ?? null),
            updatedAt: self::stringOrNull($data["updated_at"] ?? $data["updatedAt"] ?? null),
        );
    }

    /** @return array{session_id: string, session_type: string, created_at: string, updated_at: string} */
    public function toDict(): array
    {
        return [
            "session_id" => $this->sessionId,
            "session_type" => $this->sessionType->value,
            "created_at" => $this->createdAt,
            "updated_at" => $this->updatedAt,
        ];
    }

    /** @return array{session_id: string, session_type: string, created_at: string, updated_at: string} */
    public function toArray(): array
    {
        return $this->toDict();
    }

    /** @return array{session_id: string, session_type: string, created_at: string, updated_at: string} */
    public function jsonSerialize(): array
    {
        return $this->toDict();
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function utcNowIso(): string
    {
        return new \DateTimeImmutable("now", new \DateTimeZone("UTC"))->format(
            "Y-m-d\TH:i:s.u\Z",
        );
    }
}
