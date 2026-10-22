<?php

declare(strict_types=1);

namespace Strands\MultiAgent\Spec;

/**
 * A model-visible name and its developer-owned value.
 *
 * @template-covariant TValue = mixed
 */
final readonly class Option
{
    /** @param TValue|UnsetValue $value */
    public function __construct(
        public string $name,
        public mixed $value = UnsetValue::Value,
        public string $description = '',
    ) {
    }
}
