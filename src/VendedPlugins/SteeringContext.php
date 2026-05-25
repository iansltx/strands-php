<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

final class SteeringContext implements \JsonSerializable
{
    /** @param array<string, mixed> $data */
    public function __construct(private array $data = [])
    {
    }

    public function get(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->data;
        }

        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        if ($key === '') {
            throw new \InvalidArgumentException(
                'Steering context key cannot be empty.',
            );
        }

        $this->data[$key] = $value;
    }

    /** @param array<string, mixed> $data */
    public function update(array $data): void
    {
        foreach ($data as $key => $value) {
            $this->set((string) $key, $value);
        }
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
