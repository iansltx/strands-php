<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Models\Model;

/**
 * Tuning for the auto-built judge used when `goal` is a natural-language string.
 *
 * Harmlessly ignored when `goal` is a validator function — no judge is built in that case.
 * Ported from the upstream `JudgeConfig` dataclass.
 */
final readonly class GoalJudgeConfig
{
    public function __construct(
        public ?Model $model = null,
        public string $systemPrompt = GoalJudge::SYSTEM_PROMPT,
    ) {
    }
}
