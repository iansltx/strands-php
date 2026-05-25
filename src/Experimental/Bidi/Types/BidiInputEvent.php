<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

interface BidiInputEvent extends \JsonSerializable
{
    public function type(): string;

    /** @return array<string, mixed> */
    public function toArray(): array;
}
