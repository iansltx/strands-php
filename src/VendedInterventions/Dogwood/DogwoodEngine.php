<?php

declare(strict_types=1);

namespace Strands\VendedInterventions\Dogwood;

use Strands\Tools\ToolSpec;

interface DogwoodEngine
{
    /**
     * @param list<ToolSpec> $tools
     * @param list<array<string, mixed>> $entities
     * @return array{principalType: string, actions: list<string>, enrichedActions: list<string>}
     */
    public function initialize(string $policies, ?string $schema, array $tools, array $entities, ?string $namespace, bool $enrich): array;

    /**
     * Evaluate one request. A null result permits the call.
     * @param array{type: string, id: string} $principal
     * @param array<mixed> $input
     * @param array<string, mixed>|null $session
     */
    public function decide(string $tool, array $principal, array $input, ?array $session): ?string;

    /**
     * Record the outcome of an allowed call for temporal predicates.
     * @param array{type: string, id: string} $principal
     * @param array<mixed> $input
     */
    public function record(string $tool, array $principal, array $input, bool $succeeded): void;

    public function reset(): void;
}
