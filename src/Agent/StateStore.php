<?php

declare(strict_types=1);

namespace Strands\Agent;

final class StateStore implements \JsonSerializable
{
    /** @param array<string, mixed> $state */
    public function __construct(private array $state = [])
    {
    }

    /**
     * @internal
     * @param array<string, mixed> $state
     */
    public static function sharing(array &$state): self
    {
        $store = new self();
        $store->state =& $state;

        return $store;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->state[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->state[$key] = $value;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->state);
    }

    public function delete(string $key): void
    {
        unset($this->state[$key]);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->state;
    }

    /** @param array<string, mixed> $state */
    public function replace(array $state): void
    {
        $this->state = $state;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->state;
    }
}
