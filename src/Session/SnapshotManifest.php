<?php

declare(strict_types=1);

namespace Strands\Session;

final readonly class SnapshotManifest implements \JsonSerializable
{
    public const SCHEMA_VERSION = "1.0";

    public function __construct(
        public string $schemaVersion = self::SCHEMA_VERSION,
        public ?string $updatedAt = null,
    ) {
    }

    public static function default(): self
    {
        return new self(updatedAt: self::utcNowIso());
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            schemaVersion: (string) (
                $data["schemaVersion"] ??
                $data["schema_version"] ??
                self::SCHEMA_VERSION
            ),
            updatedAt: isset($data["updatedAt"]) &&
            is_string($data["updatedAt"])
                ? $data["updatedAt"]
                : (isset($data["updated_at"]) && is_string($data["updated_at"])
                    ? $data["updated_at"]
                    : null),
        );
    }

    /** @return array{schemaVersion: string, updatedAt: string} */
    public function toArray(): array
    {
        return [
            "schemaVersion" => $this->schemaVersion,
            "updatedAt" => $this->updatedAt ?? self::utcNowIso(),
        ];
    }

    /** @return array{schemaVersion: string, updatedAt: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function utcNowIso(): string
    {
        return new \DateTimeImmutable("now", new \DateTimeZone("UTC"))->format(
            "Y-m-d\TH:i:s.u\Z",
        );
    }
}
