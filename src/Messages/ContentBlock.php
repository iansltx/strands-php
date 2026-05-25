<?php

declare(strict_types=1);

namespace Strands\Messages;

use JsonSerializable;

interface ContentBlock extends JsonSerializable
{
    public function type(): string;

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
