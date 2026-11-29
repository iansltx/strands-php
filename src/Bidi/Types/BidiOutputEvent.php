<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

interface BidiOutputEvent extends \JsonSerializable
{
    public function type(): string;

    /** @return array<string, mixed> */
    public function toArray(): array;
}
