<?php

declare(strict_types=1);

namespace Strands\Models;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final readonly class JsonSchema
{
    /**
     * @param list<mixed>|null $values
     * @param array<string, mixed>|null $items
     */
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
        public ?string $type = null,
        public ?string $format = null,
        public ?array $values = null,
        public ?array $items = null,
        public ?bool $required = null,
        public ?bool $nullable = null,
    ) {
    }
}
