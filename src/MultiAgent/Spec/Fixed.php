<?php

declare(strict_types=1);

namespace Strands\MultiAgent\Spec;

/**
 * A developer-pinned value, hidden from the model.
 *
 * @template-covariant TValue = mixed
 */
final readonly class Fixed
{
    /** @param TValue|null $value */
    public function __construct(public mixed $value = null)
    {
    }
}
