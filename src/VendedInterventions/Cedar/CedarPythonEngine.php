<?php

declare(strict_types=1);

namespace Strands\VendedInterventions\Cedar;

use Strands\Runtime\JsonProcess;
use Strands\Tools\ToolSpec;

/** Uses the pinned Cedar Rust engine through its Python binding. */
final readonly class CedarPythonEngine implements CedarEngine
{
    public function __construct(private ?string $python = null)
    {
    }

    public function prepare(string $policies, array $entities, ?string $schema, array $tools, ?string $namespace): ?string
    {
        $result = $this->query([
            'operation' => 'validate', 'policies' => $policies, 'entities' => $entities, 'schema' => $schema,
            'namespace' => $namespace, 'tools' => array_map(static fn (ToolSpec $spec): array => $spec->toArray(), $tools),
        ]);
        $resolved = $result['schema'] ?? null;
        if ($resolved !== null && !is_string($resolved)) {
            throw new \RuntimeException('The Cedar worker returned an invalid schema.');
        }

        return $resolved;
    }

    public function authorize(array $request, string $policies, array $entities, ?string $schema): CedarDecision
    {
        $result = $this->query([
            'operation' => 'authorize', 'request' => $request, 'policies' => $policies, 'entities' => $entities, 'schema' => $schema,
        ]);
        $allowed = $result['allowed'] ?? null;
        $evaluated = $result['evaluated'] ?? null;
        if (!is_bool($allowed) || !is_bool($evaluated)) {
            throw new \RuntimeException('The Cedar worker returned an invalid authorization decision.');
        }

        return new CedarDecision($allowed, self::strings($result['policies'] ?? null), self::strings($result['errors'] ?? null), $evaluated);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function query(array $request): array
    {
        $python = $this->python ?? (getenv('STRANDS_CEDAR_PYTHON') ?: 'python3');
        $result = JsonProcess::call([$python, '-I', '-u', __DIR__ . '/cedar_worker.py'], $request);
        if (($result['ok'] ?? null) !== true) {
            $message = $result['error'] ?? null;
            throw new \RuntimeException(is_string($message) ? $message : 'The Cedar worker failed.');
        }

        return $result;
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || !array_all($values, static fn (mixed $value): bool => is_string($value))) {
            throw new \RuntimeException('The Cedar worker returned invalid diagnostics.');
        }

        return $values;
    }
}
