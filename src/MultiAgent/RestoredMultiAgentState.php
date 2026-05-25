<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

final class RestoredMultiAgentState
{
    /** @var array<string, mixed>|null */
    private ?array $payload = null;

    /** @param array<string, mixed> $payload */
    public function restore(array $payload): void
    {
        $this->payload = $payload;
    }

    /** @return array<string, mixed>|null */
    public function payload(): ?array
    {
        return $this->payload;
    }

    /** @return array<string, mixed>|null */
    public function consume(): ?array
    {
        $payload = $this->payload;
        $this->payload = null;

        return $payload;
    }

    public function clear(): void
    {
        $this->payload = null;
    }
}
