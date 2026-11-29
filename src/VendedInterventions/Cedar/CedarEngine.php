<?php

declare(strict_types=1);

namespace Strands\VendedInterventions\Cedar;

use Strands\Tools\ToolSpec;

interface CedarEngine
{
    /**
     * Validate the policy and entity data and return the effective schema, if supplied or generated.
     * @param list<array<string, mixed>|\stdClass> $entities
     * @param list<ToolSpec> $tools
     */
    public function prepare(string $policies, array $entities, ?string $schema, array $tools, ?string $namespace): ?string;

    /**
     * @param array<string, mixed> $request
     * @param list<array<string, mixed>|\stdClass> $entities
     */
    public function authorize(array $request, string $policies, array $entities, ?string $schema): CedarDecision;
}
