<?php

declare(strict_types=1);

namespace Strands\Experimental;

/**
 * Lightweight representation of the experimental Python agent config schema.
 */
final readonly class AgentConfigDefinition implements \JsonSerializable
{
    /** @param list<string> $tools */
    public function __construct(
        public ?string $name = null,
        public ?string $model = null,
        public ?string $prompt = null,
        public array $tools = [],
    ) {
        foreach ($this->tools as $tool) {
            if (!is_string($tool)) {
                throw new \InvalidArgumentException('Agent config tools must be strings.');
            }
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::assertAllowedKeys($data);

        return new self(
            name: self::nullableString($data, 'name'),
            model: self::nullableString($data, 'model'),
            prompt: self::nullableString($data, 'prompt'),
            tools: self::tools($data),
        );
    }

    /** @return array{name?: string|null, model?: string|null, prompt?: string|null, tools: list<string>} */
    public function toArray(): array
    {
        $data = ['tools' => $this->tools];
        if ($this->name !== null) {
            $data['name'] = $this->name;
        }
        if ($this->model !== null) {
            $data['model'] = $this->model;
        }
        if ($this->prompt !== null) {
            $data['prompt'] = $this->prompt;
        }

        return $data;
    }

    /** @return array{name?: string|null, model?: string|null, prompt?: string|null, tools: list<string>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    private static function assertAllowedKeys(array $data): void
    {
        $allowed = ['name' => true, 'model' => true, 'prompt' => true, 'tools' => true];
        foreach ($data as $key => $_) {
            if (!isset($allowed[$key])) {
                throw new \InvalidArgumentException(
                    sprintf('Configuration validation error at root: unknown property "%s".', $key),
                );
            }
        }
    }

    /** @param array<string, mixed> $data */
    private static function nullableString(array $data, string $key): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        if (!is_string($data[$key])) {
            throw new \InvalidArgumentException(
                sprintf('Configuration validation error at %s: expected string or null.', $key),
            );
        }

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function tools(array $data): array
    {
        if (!array_key_exists('tools', $data)) {
            return [];
        }

        if (!is_array($data['tools'])) {
            throw new \InvalidArgumentException(
                'Configuration validation error at tools: expected array of strings.',
            );
        }

        $tools = [];
        foreach ($data['tools'] as $index => $tool) {
            if (!is_string($tool)) {
                throw new \InvalidArgumentException(
                    sprintf('Configuration validation error at tools -> %s: expected string.', (string) $index),
                );
            }
            $tools[] = $tool;
        }

        return $tools;
    }
}
