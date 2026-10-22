<?php

declare(strict_types=1);

namespace Strands\MultiAgent\Spec;

use Strands\Models\Model;

/**
 * Resolved configuration, not an Agent constructor call. Null tools/model defer inheritance.
 * Opaque authority values are retained without coercion, as in upstream's resolution helpers.
 *
 * @template-covariant TInstructions = string
 * @template-covariant TTool = string
 * @template-covariant TModel = Model|string
 */
final readonly class AgentSpec
{
    /**
     * @param TInstructions|null $instructions
     * @param list<TTool>|null $tools
     * @param TModel|null $model
     */
    public function __construct(
        public ?string $name = null,
        public ?string $agentType = null,
        public mixed $instructions = null,
        public ?array $tools = null,
        public mixed $model = null,
    ) {
    }
}
