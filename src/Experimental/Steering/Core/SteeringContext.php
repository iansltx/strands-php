<?php

declare(strict_types=1);

namespace Strands\Experimental\Steering\Core;

final class SteeringContext implements \JsonSerializable
{
    /** @var array<string, mixed> */
    private array $values;

    /** @param array<string, mixed> $values */
    public function __construct(array $values = [])
    {
        $this->values = $values;
    }

    public function set(string $name, mixed $value): void
    {
        if ($name === '') {
            throw new \InvalidArgumentException('Steering context name cannot be empty.');
        }

        $this->values[$name] = $value;
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->values;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->all();
    }
}
