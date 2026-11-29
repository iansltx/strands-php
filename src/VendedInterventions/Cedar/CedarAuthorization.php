<?php

declare(strict_types=1);

namespace Strands\VendedInterventions\Cedar;

use Amp\Sync\LocalMutex;
use Strands\Agent\Agent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interventions\Deny;
use Strands\Interventions\InterventionHandler;
use Strands\Interventions\OnError;
use Strands\Interventions\Proceed;
use Strands\Tools\ToolSpec;

/** Evaluates Cedar policy before a tool call and persists each agent's usage counts. */
final class CedarAuthorization extends InterventionHandler
{
    private const string STATE_KEY = 'cedar-authorization';
    private const string TYPE_PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]*(?:::[A-Za-z_][A-Za-z0-9_]*)*\z/';

    /** @var \WeakMap<Agent, LocalMutex> */
    private \WeakMap $agents;
    /** @var array{type: string, id: string}|null */
    private readonly ?array $principal;
    /** @var (\Closure(array<string, mixed>): (array{type: string, id: string}|null))|null */
    private readonly ?\Closure $principalResolver;
    /** @var (\Closure(array{toolName: string, toolInput: array<mixed>, invocationState: array<string, mixed>}): array<string, mixed>)|null */
    private readonly ?\Closure $contextEnricher;

    private string $policyText;
    /** @var list<array<string, mixed>|\stdClass> */
    private array $entityData;
    private ?string $schemaText;

    /**
     * @param string $policies Inline policies or a path ending in .cedar.
     * @param list<ToolSpec> $tools Used to generate a schema when none is provided.
     * @param list<array<string, mixed>|\stdClass>|string|null $entities Entities, inline JSON, or a JSON file path.
     * @param array{type: string, id: string}|null $principal
     * @param (callable(array<string, mixed>): (array{type: string, id: string}|null))|null $principalResolver
     * @param (callable(array{toolName: string, toolInput: array<mixed>, invocationState: array<string, mixed>}): array<string, mixed>)|null $contextEnricher
     */
    public function __construct(
        private readonly string $policies,
        private readonly array $tools = [],
        private readonly array|string|null $entities = null,
        private readonly ?string $schema = null,
        ?array $principal = null,
        ?callable $principalResolver = null,
        ?callable $contextEnricher = null,
        private readonly ?string $namespace = null,
        private readonly OnError $onError = OnError::Throw,
        private readonly CedarEngine $engine = new CedarPythonEngine(),
    ) {
        if ($principal !== null && $principalResolver !== null) {
            throw new \InvalidArgumentException('Provide either a Cedar principal or a principal resolver.');
        }
        if ($namespace !== null && preg_match(self::TYPE_PATTERN, $namespace) !== 1) {
            throw new \InvalidArgumentException('Invalid Cedar namespace.');
        }
        $this->principal = $principal ?? ($principalResolver === null ? ['type' => $this->type('User'), 'id' => 'anonymous'] : null);
        $this->principalResolver = $principalResolver === null ? null : \Closure::fromCallable($principalResolver);
        $this->contextEnricher = $contextEnricher === null ? null : \Closure::fromCallable($contextEnricher);
        $this->agents = new \WeakMap();
        $this->reload();
    }

    public function name(): string
    {
        return self::STATE_KEY;
    }

    public function onError(): OnError
    {
        return $this->onError;
    }

    public function beforeToolCall(BeforeToolCallEvent $event): Proceed|Deny
    {
        $state = $event->invocationState?->all() ?? [];
        $principal = $this->principalResolver === null ? $this->principal : ($this->principalResolver)($state);
        if (!self::validIdentity($principal)) {
            return new Deny('No valid Cedar principal identity was found.');
        }
        $tool = $event->toolUse->name;
        $input = $event->toolUse->input ?? [];
        if (!is_array($input)) {
            return new Deny('Cedar tool input must be an object.');
        }
        $agent = $event->agent;
        $mutex = $this->agents[$agent] ??= new LocalMutex();
        $lock = $mutex->acquire();
        try {
            $counts = $agent->appState->get(self::STATE_KEY, []);
            $counts = is_array($counts) ? $counts : [];
            $count = $counts[$tool] ?? 0;
            if (!is_int($count) || $count < 0 || $count === PHP_INT_MAX) {
                return new Deny('The Cedar tool call counter is invalid.');
            }
            $session = $this->contextEnricher === null ? [] : ($this->contextEnricher)([
                'toolName' => $tool, 'toolInput' => $input, 'invocationState' => $state,
            ]);
            $session['call_count'] = $count + 1;
            $session['hour_utc'] = (int) gmdate('G');
            try {
                $decision = $this->engine->authorize([
                    'principal' => $principal,
                    'action' => ['type' => $this->type('Action'), 'id' => $tool],
                    'resource' => ['type' => $this->type('Resource'), 'id' => $this->namespace === null ? 'agent' : 'default'],
                    'context' => ['input' => (object) $input, 'session' => (object) $session],
                ], $this->policyText, $this->entityData, $this->schemaText);
            } catch (\Throwable $error) {
                return new Deny('Cedar evaluation failed: ' . $error->getMessage());
            }
            if (!$decision->evaluated || !$decision->allowed) {
                $message = $decision->evaluated ? 'Access denied by Cedar policy' : 'Cedar evaluation failed';
                $details = array_filter([...$decision->policies, ...$decision->errors]);
                return new Deny($message . ($details === [] ? '.' : ': ' . implode(', ', $details)));
            }
            $counts[$tool] = $count + 1;
            $agent->appState->set(self::STATE_KEY, $counts);

            return new Proceed();
        } finally {
            $lock->release();
        }
    }

    /** Validate all replacements before applying them. */
    public function reload(): void
    {
        $policies = self::loadText($this->policies, '.cedar');
        $entities = $this->loadEntities();
        $schema = $this->schema === null ? null : self::loadText($this->schema, '.cedarschema');
        $schema = $this->engine->prepare($policies, $entities, $schema, $this->tools, $this->namespace);

        $this->policyText = $policies;
        $this->entityData = $entities;
        $this->schemaText = $schema;
    }

    public function resetCallCounts(?Agent $agent = null): void
    {
        if ($agent !== null) {
            $this->reset($agent);
            return;
        }
        foreach ($this->agents as $registered => $mutex) {
            $this->reset($registered);
        }
    }

    private function reset(Agent $agent): void
    {
        $lock = ($this->agents[$agent] ??= new LocalMutex())->acquire();
        try {
            $agent->appState->delete(self::STATE_KEY);
        } finally {
            $lock->release();
        }
    }

    private function type(string $name): string
    {
        return $this->namespace === null ? $name : $this->namespace . '::' . $name;
    }

    /** @phpstan-assert-if-true array{type: string, id: string} $identity */
    private static function validIdentity(mixed $identity): bool
    {
        return is_array($identity) && is_string($identity['type'] ?? null) && is_string($identity['id'] ?? null)
            && preg_match(self::TYPE_PATTERN, $identity['type']) === 1 && $identity['id'] !== '';
    }

    /** @return list<array<string, mixed>|\stdClass> */
    private function loadEntities(): array
    {
        $source = $this->entities ?? [];
        if (!is_string($source)) {
            return array_map(static function (array|\stdClass $entity): array|\stdClass {
                if (is_array($entity) && ($entity['attrs'] ?? null) === []) {
                    $entity['attrs'] = new \stdClass();
                }
                return $entity;
            }, $source);
        }
        $json = str_starts_with(ltrim($source), '[') ? $source : self::read($source);
        $parsed = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (!is_array($parsed) || !array_is_list($parsed) || !array_all($parsed, static fn (mixed $entity): bool => $entity instanceof \stdClass)) {
            throw new \InvalidArgumentException('Cedar entities must be a JSON array of objects.');
        }

        return $parsed;
    }

    private static function loadText(string $source, string $extension): string
    {
        return str_ends_with(trim($source), $extension) ? self::read(trim($source)) : $source;
    }

    private static function read(string $path): string
    {
        $text = is_file($path) ? @file_get_contents($path, length: 16 * 1024 * 1024 + 1) : false;
        if ($text === false || strlen($text) > 16 * 1024 * 1024) {
            throw new \InvalidArgumentException('Unable to read Cedar input file: ' . $path);
        }

        return $text;
    }
}
