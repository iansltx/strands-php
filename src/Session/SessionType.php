<?php

declare(strict_types=1);

namespace Strands\Session;

enum SessionType: string
{
    case Agent = "AGENT";
    case MultiAgent = "MULTI_AGENT";

    public static function fromValue(self|string $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        return self::from($value);
    }
}
