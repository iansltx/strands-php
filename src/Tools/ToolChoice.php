<?php

declare(strict_types=1);

namespace Strands\Tools;

final readonly class ToolChoice implements \JsonSerializable
{
    private function __construct(public string $type, public ?string $name = null)
    {
    }

    public static function auto(): self
    {
        return new self('auto');
    }

    public static function any(): self
    {
        return new self('any');
    }

    public static function tool(string $name): self
    {
        ToolName::assertValid($name);

        return new self('tool', $name);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return match ($this->type) {
            'auto' => ['auto' => new \stdClass()],
            'any' => ['any' => new \stdClass()],
            default => ['tool' => ['name' => $this->name]],
        };
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
