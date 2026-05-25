<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

final class SharedContext implements \JsonSerializable
{
    /** @var array<string, mixed> */
    private array $values;

    /** @param array<string, mixed> $values */
    public function __construct(array $values = [])
    {
        $this->replace($values);
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        return new self($values);
    }

    public function copy(): self
    {
        return new self($this->values);
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertKey($key);
        $this->assertJsonSerializable($value);
        $this->values[$key] = $value;
    }

    public function put(string $namespace, string $key, mixed $value): void
    {
        $this->addContext($namespace, $key, $value);
    }

    public function addContext(
        string $namespace,
        string $key,
        mixed $value,
    ): void {
        $this->assertKey($namespace, "Namespace");
        $this->assertKey($key);
        $this->assertJsonSerializable($value);

        $existing = $this->values[$namespace] ?? [];
        if (!is_array($existing)) {
            $existing = ["value" => $existing];
        }

        /** @var array<string, mixed> $existing */
        $existing[$key] = $value;
        $this->values[$namespace] = $existing;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->assertKey($key);

        return array_key_exists($key, $this->values)
            ? $this->values[$key]
            : $default;
    }

    public function getFrom(
        string $namespace,
        string $key,
        mixed $default = null,
    ): mixed {
        $this->assertKey($namespace, "Namespace");
        $this->assertKey($key);
        $namespaceValues = $this->values[$namespace] ?? null;
        if (!is_array($namespaceValues)) {
            return $default;
        }

        return array_key_exists($key, $namespaceValues)
            ? $namespaceValues[$key]
            : $default;
    }

    public function has(string $key): bool
    {
        $this->assertKey($key);

        return array_key_exists($key, $this->values);
    }

    public function hasIn(string $namespace, string $key): bool
    {
        $this->assertKey($namespace, "Namespace");
        $this->assertKey($key);
        $namespaceValues = $this->values[$namespace] ?? null;

        return is_array($namespaceValues) &&
            array_key_exists($key, $namespaceValues);
    }

    public function remove(string $key): void
    {
        $this->assertKey($key);
        unset($this->values[$key]);
    }

    public function removeFrom(string $namespace, string $key): void
    {
        $this->assertKey($namespace, "Namespace");
        $this->assertKey($key);
        if (
            !isset($this->values[$namespace]) ||
            !is_array($this->values[$namespace])
        ) {
            return;
        }

        unset($this->values[$namespace][$key]);
    }

    /** @return array<string, mixed> */
    public function forNamespace(string $namespace): array
    {
        $this->assertKey($namespace, "Namespace");
        $namespaceValues = $this->values[$namespace] ?? [];

        return is_array($namespaceValues) ? $namespaceValues : [];
    }

    /** @return array<string, mixed> */
    public function namespaceValues(string $namespace): array
    {
        return $this->forNamespace($namespace);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->values);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->values;
    }

    /** @param array<string, mixed> $values */
    public function replace(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException(
                    "Shared context keys must be strings.",
                );
            }
            $this->assertKey($key);
            $this->assertJsonSerializable($value);
        }

        $this->values = $values;
    }

    /** @param array<string, mixed> $values */
    public function merge(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException(
                    "Shared context keys must be strings.",
                );
            }
            $this->set($key, $value);
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->values;
    }

    private function assertKey(string $key, string $label = "Key"): void
    {
        if (trim($key) === "") {
            throw new \InvalidArgumentException(
                sprintf(
                    "Shared context %s must be a non-empty string.",
                    strtolower($label),
                ),
            );
        }
    }

    private function assertJsonSerializable(mixed $value): void
    {
        try {
            json_encode($value, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException(
                sprintf(
                    "Shared context values must be JSON serializable: %s",
                    $exception->getMessage(),
                ),
                previous: $exception,
            );
        }
    }
}
