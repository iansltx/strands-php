<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpPrompt implements \JsonSerializable
{
    /**
     * @param list<array<string, mixed>> $arguments
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public string $name,
        public string $description = '',
        public array $arguments = [],
        public array $raw = [],
    ) {
        if ($name === '') {
            throw new \InvalidArgumentException('MCP prompt name must not be empty.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $name = $data['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new \UnexpectedValueException('MCP prompt payload is missing a non-empty name.');
        }

        $description = $data['description'] ?? '';
        if (!is_string($description)) {
            $description = '';
        }

        $argumentsData = $data['arguments'] ?? [];
        if (!is_array($argumentsData)) {
            $argumentsData = [];
        }

        $arguments = [];
        foreach ($argumentsData as $argument) {
            if (is_array($argument)) {
                /** @var array<string, mixed> $argument */
                $arguments[] = $argument;
            }
        }

        return new self($name, $description, $arguments, $data);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'arguments' => $this->arguments,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
