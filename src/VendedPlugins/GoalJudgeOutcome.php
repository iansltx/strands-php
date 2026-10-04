<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Models\JsonSchema;

/**
 * Structured outcome the judge agent fills via structured output.
 *
 * Ported from the upstream `JudgeOutcome` pydantic model; field descriptions are verbatim.
 */
final readonly class GoalJudgeOutcome
{
    public function __construct(
        #[JsonSchema(
            description: 'True if and only if the response fully satisfies every part of the stated goal.',
        )]
        public bool $passed,
        #[JsonSchema(
            description: 'Required when passed is false. Name the specific unmet part of the goal and the '
                . 'concrete change needed to satisfy it on the next attempt. Quote or point at the offending '
                . 'part of the response rather than restating the goal. Omit when passed is true.',
        )]
        public ?string $feedback = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            passed: (bool) ($data['passed'] ?? false),
            feedback: isset($data['feedback']) && is_string($data['feedback']) ? $data['feedback'] : null,
        );
    }
}
