<?php

declare(strict_types=1);

namespace Strands\Models;

interface ModelStreamEvent extends \JsonSerializable
{
    public function type(): string;

    /** @return array<string, mixed> */
    public function toArray(): array;
}
