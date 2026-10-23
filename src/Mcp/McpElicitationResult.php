<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpElicitationResult implements \JsonSerializable
{
    /** @param array<string, mixed> $content */
    public function __construct(
        public string $action,
        public array $content = [],
    ) {
        if (!in_array($action, ['accept', 'decline', 'cancel'], true)) {
            throw new \InvalidArgumentException('MCP elicitation action must be accept, decline, or cancel.');
        }
    }

    /** @param array<string, mixed> $content */
    public static function accept(array $content = []): self
    {
        return new self('accept', $content);
    }

    public static function decline(): self
    {
        return new self('decline');
    }

    public static function cancel(): self
    {
        return new self('cancel');
    }

    /** @return array{action: string, content?: array<string, mixed>} */
    public function toArray(): array
    {
        $result = ['action' => $this->action];
        if ($this->content !== []) {
            $result['content'] = $this->content;
        }
        return $result;
    }

    /** @return array{action: string, content?: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
