<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpPromptResult implements \JsonSerializable
{
    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public array $messages,
        public ?string $description = null,
        public array $raw = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $messagesData = $data['messages'] ?? [];
        if (!is_array($messagesData)) {
            throw new \UnexpectedValueException('MCP prompts/get response must include a messages array.');
        }

        $messages = [];
        foreach ($messagesData as $message) {
            if (!is_array($message)) {
                throw new \UnexpectedValueException('MCP prompt messages must be arrays.');
            }

            /** @var array<string, mixed> $message */
            $messages[] = $message;
        }

        $description = $data['description'] ?? null;
        if ($description !== null && !is_string($description)) {
            $description = null;
        }

        return new self($messages, $description, $data);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['messages' => $this->messages];
        if ($this->description !== null) {
            $data['description'] = $this->description;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
