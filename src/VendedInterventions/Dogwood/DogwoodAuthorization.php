<?php

declare(strict_types=1);

namespace Strands\VendedInterventions\Dogwood;

use Strands\Agent\Agent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interventions\Deny;
use Strands\Interventions\InterventionHandler;
use Strands\Interventions\OnError;
use Strands\Interventions\Proceed;
use Strands\Interrupt\InterruptException;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

/** Authorizes tool requests and records outcomes in the Dogwood temporal history. */
final class DogwoodAuthorization extends InterventionHandler
{
    /**
     * @var \WeakMap<Agent, array<string, array{
     *     tool: string, principal: array{type: string, id: string}, input: array<mixed>, fingerprint: string
     * }>>
     */
    private \WeakMap $pending;
    /** @var array{type: string, id: string}|null */
    private readonly ?array $principal;
    /** @var (\Closure(array<string, mixed>): (array{type: string, id: string}|null))|null */
    private readonly ?\Closure $principalResolver;
    /** @var (\Closure(array{toolName: string, toolInput: array<mixed>, invocationState: array<string, mixed>}): array<string, mixed>)|null */
    private readonly ?\Closure $contextEnricher;
    /** @var array{principalType: string, actions: list<string>, enrichedActions: list<string>} */
    private readonly array $metadata;
    private readonly bool $generated;
    private int $generation = 0;

    /**
     * @param string $policies Inline Dogwood policy or a .dw file path.
     * @param list<ToolSpec>|null $tools Tool specifications for action schema generation.
     * @param string|null $actionSchema Inline Cedar action schema or a .cedarschema file path.
     * @param list<array<string, mixed>> $entities
     * @param array{type: string, id: string}|null $principal
     * @param (callable(array<string, mixed>): (array{type: string, id: string}|null))|null $principalResolver
     * @param (callable(array{toolName: string, toolInput: array<mixed>, invocationState: array<string, mixed>}): array<string, mixed>)|null $contextEnricher
     */
    public function __construct(
        string $policies,
        ?array $tools = null,
        ?string $actionSchema = null,
        array $entities = [],
        ?string $namespace = null,
        ?array $principal = null,
        ?callable $principalResolver = null,
        ?callable $contextEnricher = null,
        private readonly OnError $onError = OnError::Throw,
        private readonly DogwoodEngine $engine = new DogwoodPythonEngine(),
    ) {
        if ($principal !== null && $principalResolver !== null) {
            throw new \InvalidArgumentException('Provide either a Dogwood principal or a resolver.');
        }
        if ($tools === null && $actionSchema === null) {
            throw new \InvalidArgumentException('Dogwood requires an action schema or tool specs.');
        }
        if ($actionSchema === null && $entities !== []) {
            throw new \InvalidArgumentException('Dogwood entities require an explicit action schema.');
        }
        if ($namespace !== null) {
            if ($actionSchema !== null) {
                throw new \InvalidArgumentException('An explicit Dogwood schema declares its own namespace.');
            }
            foreach (explode('::', $namespace) as $segment) {
                if (
                    preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $segment) !== 1 || str_starts_with($segment, '__cedar')
                    || in_array($segment, ['if', 'then', 'else', 'true', 'false', 'in', 'is', 'like', 'has'], true)
                ) {
                    throw new \InvalidArgumentException('Dogwood namespaces must consist of Cedar identifiers.');
                }
            }
        }
        $this->generated = $actionSchema === null;
        $this->metadata = $this->engine->initialize(
            self::load($policies, '.dw'),
            $actionSchema === null ? null : self::load($actionSchema, '.cedarschema'),
            $tools ?? [],
            $entities,
            $namespace,
            $contextEnricher !== null,
        );
        if ($this->generated && $principal !== null && $principal['type'] !== $this->metadata['principalType']) {
            throw new \InvalidArgumentException('The principal type must match the generated Dogwood schema.');
        }
        $this->principal = $principal ?? ($principalResolver === null ? ['type' => $this->metadata['principalType'], 'id' => 'anonymous'] : null);
        $this->principalResolver = $principalResolver === null ? null : \Closure::fromCallable($principalResolver);
        $this->contextEnricher = $contextEnricher === null ? null : \Closure::fromCallable($contextEnricher);
        $this->pending = new \WeakMap();
    }

    public function name(): string
    {
        return 'dogwood-authorization';
    }

    public function onError(): OnError
    {
        return $this->onError;
    }

    public function beforeToolCall(BeforeToolCallEvent $event): Proceed|Deny
    {
        $tool = $event->toolUse->name;
        if (!in_array($tool, $this->metadata['actions'], true)) {
            return new Deny(sprintf('Tool "%s" is missing from the Dogwood action schema.', $tool));
        }
        $state = $event->invocationState?->all() ?? [];
        $principal = $this->principalResolver === null ? $this->principal : ($this->principalResolver)($state);
        if ($principal === null || $principal['id'] === '' || $principal['type'] === '') {
            return new Deny('No valid Dogwood principal identity was found.');
        }
        if ($this->generated && $principal['type'] !== $this->metadata['principalType']) {
            return new Deny('The principal type does not match the generated Dogwood schema.');
        }
        $input = $event->toolUse->input ?? [];
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return new Deny('Dogwood tool input must be an object.');
        }
        $session = $this->contextEnricher !== null && in_array($tool, $this->metadata['enrichedActions'], true)
            ? ($this->contextEnricher)(['toolName' => $tool, 'toolInput' => $input, 'invocationState' => $state]) : null;
        $agent = $event->agent;
        $id = $event->toolUse->toolUseId;
        $generation = $this->generation;
        try {
            $fingerprint = hash('sha256', Json::encode([$tool, $principal, $input, $session]));
            if (($this->pending[$agent][$id]['fingerprint'] ?? null) === $fingerprint) {
                return new Proceed();
            }
            $pending = $this->pending[$agent] ?? [];
            unset($pending[$id]);
            $this->pending[$agent] = $pending;
            $denial = $this->engine->decide($tool, $principal, $input, $session);
        } catch (\Throwable $error) {
            return new Deny('Dogwood could not decide: ' . $error->getMessage());
        }
        if ($denial !== null) {
            return new Deny($denial);
        }
        if ($generation === $this->generation) {
            $pending = $this->pending[$agent] ?? [];
            $pending[$id] = ['tool' => $tool, 'principal' => $principal, 'input' => $input, 'fingerprint' => $fingerprint];
            $this->pending[$agent] = $pending;
        }

        return new Proceed();
    }

    public function afterToolCall(AfterToolCallEvent $event): Proceed
    {
        if ($event->error instanceof InterruptException) {
            return new Proceed();
        }
        $id = $event->toolUse->toolUseId;
        $pending = $this->pending[$event->agent] ?? [];
        $call = $pending[$id] ?? null;
        if ($call === null || $call['tool'] !== $event->toolUse->name) {
            return new Proceed();
        }
        unset($pending[$id]);
        $this->pending[$event->agent] = $pending;
        if ($event->cancelMessage === null) {
            try {
                $this->engine->record($call['tool'], $call['principal'], $call['input'], $event->error === null && $event->result->status === 'success');
            } catch (\Throwable) {
                // Recording the outcome cannot reverse a tool call that already executed.
            }
        }

        return new Proceed();
    }

    public function reset(): void
    {
        $this->generation++;
        $this->pending = new \WeakMap();
        $this->engine->reset();
    }

    private static function load(string $value, string $extension): string
    {
        $path = trim($value);
        if (!str_ends_with($path, $extension)) {
            return $value;
        }
        $text = is_file($path) ? @file_get_contents($path, length: 16 * 1024 * 1024 + 1) : false;
        if ($text === false || strlen($text) > 16 * 1024 * 1024) {
            throw new \InvalidArgumentException('Unable to read Dogwood input file: ' . $path);
        }

        return $text;
    }
}
