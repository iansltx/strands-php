<?php

declare(strict_types=1);

namespace Strands\Session;

enum SnapshotScope: string
{
    case Agent = "agent";
    case MultiAgent = "multiAgent";

    public static function fromValue(self|string $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        return self::from($value);
    }
}
