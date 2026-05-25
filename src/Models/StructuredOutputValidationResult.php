<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class StructuredOutputValidationResult
{
    private function __construct(
        public bool $valid,
        public mixed $value = null,
        public ?string $error = null,
    ) {
    }

    public static function valid(mixed $value): self
    {
        return new self(true, $value);
    }

    public static function invalid(string $error): self
    {
        return new self(false, null, $error);
    }
}
