<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class CachePointBlock implements ContentBlock
{
    public function __construct(
        public string $cacheType = "default",
        public ?string $ttl = null,
    ) {
    }

    public function type(): string
    {
        return "cachePointBlock";
    }

    /** @return array{cachePoint: array<string, string>} */
    public function toArray(): array
    {
        $cachePoint = ["type" => $this->cacheType];
        if ($this->ttl !== null) {
            $cachePoint["ttl"] = $this->ttl;
        }

        return ["cachePoint" => $cachePoint];
    }

    /** @return array{cachePoint: array{cacheType: string}} */
    public function toLegacyArray(): array
    {
        return ["cachePoint" => ["cacheType" => $this->cacheType]];
    }

    /** @return array{cachePoint: array<string, string>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{cachePoint: array<string, mixed>} $data */
    public static function fromArray(array $data): self
    {
        $cachePoint = $data["cachePoint"];

        return new self(
            cacheType: (string) ($cachePoint["type"] ??
                ($cachePoint["cacheType"] ?? "default")),
            ttl: isset($cachePoint["ttl"]) ? (string) $cachePoint["ttl"] : null,
        );
    }
}
