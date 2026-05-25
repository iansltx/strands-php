<?php

declare(strict_types=1);

namespace Strands\Interrupt;

final class Interrupt implements \JsonSerializable
{
    public function __construct(
        public string $id,
        public string $name,
        public mixed $reason = null,
        public mixed $response = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            "id" => $this->id,
            "name" => $this->name,
            "reason" => $this->reason,
            "response" => $this->response,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data["id"] ?? ""),
            name: (string) ($data["name"] ?? ""),
            reason: $data["reason"] ?? null,
            response: $data["response"] ?? null,
        );
    }
}
