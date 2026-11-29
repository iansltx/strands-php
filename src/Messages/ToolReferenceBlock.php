<?php

declare(strict_types=1);

namespace Strands\Messages;

use Strands\Tools\ToolName;

/** Identifies a deferred tool whose schema is loaded by this tool result. */
final readonly class ToolReferenceBlock implements ContentBlock
{
    public function __construct(public string $name)
    {
        ToolName::assertValid($name);
    }

    public function type(): string
    {
        return 'toolReferenceBlock';
    }

    /** @return array{toolReference: array{name: string}} */
    public function toArray(): array
    {
        return ['toolReference' => ['name' => $this->name]];
    }

    /** @return array{toolReference: array{name: string}} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
