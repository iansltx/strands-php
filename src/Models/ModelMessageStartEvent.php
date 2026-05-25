<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Messages\Role;

final readonly class ModelMessageStartEvent implements ModelStreamEvent
{
    public function __construct(public Role $role)
    {
    }

    public function type(): string
    {
        return 'modelMessageStartEvent';
    }

    /** @return array{type: string, role: string} */
    public function toArray(): array
    {
        return ['type' => $this->type(), 'role' => $this->role->value];
    }

    /** @return array{type: string, role: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
