<?php

declare(strict_types=1);

namespace Strands\Interventions;

final readonly class Confirm
{
    /** @param (\Closure(mixed): bool)|null $evaluate */
    public function __construct(
        public string $prompt,
        public mixed $response = null,
        public ?\Closure $evaluate = null,
        public ?string $reason = null,
    ) {
    }

    public static function defaultEvaluate(mixed $response): bool
    {
        return $response === true || (is_string($response) && in_array(strtolower(trim($response)), ['y', 'yes'], true));
    }
}
