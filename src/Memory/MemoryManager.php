<?php

declare(strict_types=1);

namespace Strands\Memory;

use Strands\Agent\Agent;
use Strands\Hooks\MessageAddedEvent;
use Strands\Injection\InjectionContext;
use Strands\Injection\InjectionTrigger;
use Strands\Injection\MessageInjection;
use Strands\Memory\Extraction\ExtractionBinding;
use Strands\Memory\Extraction\ExtractionCoordinator;
use Strands\Memory\Extraction\ExtractionResolver;
use Strands\Memory\Extraction\ExtractionTriggerContext;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Messages\Role;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Telemetry\MemorySpans;
use Strands\Telemetry\Telemetry;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolProvider;
use Strands\VendedPlugins\ContextInjector;

final class MemoryManager implements Plugin, RuntimePlugin, ToolProvider
{
    /** @var array<string, MemoryStore> */
    private array $stores = [];

    private readonly Telemetry $telemetry;
    private readonly MemoryInjectionConfig|false $injection;

    /** @var list<ExtractionBinding> */
    private readonly array $extractionStores;

    private ?ExtractionCoordinator $coordinator = null;

    /**
     * @param list<MemoryStore> $stores
     */
    public function __construct(
        array $stores,
        private readonly MemoryToolConfig|bool $searchTool = true,
        private readonly MemoryToolConfig|bool $addTool = false,
        MemoryInjectionConfig|bool $injection = true,
        ?Telemetry $telemetry = null,
    ) {
        if ($stores === []) {
            throw new \InvalidArgumentException('Memory manager requires at least one store.');
        }
        foreach ($stores as $store) {
            $config = $store->config();
            if (isset($this->stores[$config->name])) {
                throw new \InvalidArgumentException('Duplicate memory store: ' . $config->name);
            }
            if (
                $config->writable
                && !$store instanceof WritableMemoryStore
                && !$store instanceof AddMessagesMemoryStore
            ) {
                throw new \InvalidArgumentException('Writable memory store has no write sink: ' . $config->name);
            }
            $this->stores[$config->name] = $store;
        }
        $this->extractionStores = $this->resolveExtractionStores($stores);
        $this->telemetry = $telemetry ?? Telemetry::current();
        $this->injection = $injection === true ? new MemoryInjectionConfig() : $injection;
        if ($addTool !== false) {
            $scope = $addTool instanceof MemoryToolConfig ? $addTool->stores : null;
            $this->targets($scope, true);
        }
    }

    public function name(): string
    {
        return 'strands:memory-manager';
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    public function initialize(Agent $agent): void
    {
        foreach ($this->stores as $store) {
            if ($store instanceof MemoryStoreLifecycle) {
                $store->initialize();
            }
        }
        foreach ($this->tools() as $tool) {
            $agent->toolRegistry()->add($tool);
        }
        $this->initExtraction($agent);
        if ($this->injection !== false) {
            $config = $this->injection;
            (new ContextInjector($this->provideContext(...), $this->name() . ':injection', $config->trigger))->initialize($agent);
        }
    }

    public function flush(): void
    {
        $this->coordinator?->flush();
        $errors = [];
        foreach ($this->stores as $store) {
            if (!$store instanceof FlushableMemoryStore) {
                continue;
            }
            try {
                $store->flush();
            } catch (\Throwable $error) {
                $errors[] = $error;
            }
        }
        if ($errors !== []) {
            throw new AggregateMemoryException($errors);
        }
    }

    /** @return list<MemoryEntry> */
    public function search(string $query, ?MemorySearchOptions $options = null): array
    {
        $options ??= new MemorySearchOptions();
        $targets = $this->targets($options->stores);
        $spans = new MemorySpans($this->telemetry);
        $span = $spans->startMemorySearchSpan($query, array_keys($targets), $options->maxSearchResults);
        $entries = [];
        $failures = 0;
        try {
            foreach ($targets as $name => $store) {
                try {
                    $results = $store->search($query, new SearchOptions(
                        $options->maxSearchResults ?? $store->config()->maxSearchResults ?? 3,
                    ));
                    foreach ($results as $entry) {
                        $entries[] = new MemoryEntry($entry->content, $name, $entry->metadata);
                    }
                } catch (\Throwable) {
                    $failures++;
                }
            }

            return $entries;
        } finally {
            $spans->endMemorySearchSpan($span, $entries, $failures);
        }
    }

    public function add(string $content, ?MemoryAddOptions $options = null): void
    {
        $targets = $this->targets($options?->stores, true);
        $spans = new MemorySpans($this->telemetry);
        $span = $spans->startMemoryAddSpan($content, array_keys($targets));
        $errors = [];
        $aggregate = null;
        try {
            foreach ($targets as $store) {
                if (!$store instanceof WritableMemoryStore) {
                    continue;
                }
                try {
                    $store->add($content, $options?->metadata);
                } catch (\Throwable $error) {
                    $errors[] = $error;
                }
            }
            if ($errors !== []) {
                $aggregate = new AggregateMemoryException($errors);
                throw $aggregate;
            }
        } finally {
            $spans->endMemoryAddSpan($span, count($errors), $aggregate);
        }
    }

    /** @return list<Tool> */
    public function tools(): array
    {
        $tools = [];
        $storeSchema = ['type' => 'array', 'items' => ['type' => 'string']];
        if ($this->searchTool !== false) {
            $config = $this->searchTool instanceof MemoryToolConfig ? $this->searchTool : new MemoryToolConfig();
            $tools[] = new FunctionTool(
                $config->name ?? 'search_memory',
                $config->description ?? 'Search long-term memory for facts, preferences, and context.',
                ['type' => 'object', 'required' => ['query'], 'properties' => [
                    'query' => ['type' => 'string'],
                    'max_search_results' => ['type' => 'integer'],
                    'stores' => $storeSchema,
                ]],
                function (array $input) use ($config): array {
                    $query = $input['query'] ?? '';
                    $limit = $input['max_search_results'] ?? null;
                    if (!is_string($query) || ($limit !== null && !is_int($limit))) {
                        throw new \InvalidArgumentException('Invalid memory search parameters.');
                    }
                    $stores = $this->toolTargets($input, $config->stores);

                    return array_map(
                        static fn(MemoryEntry $entry): array => $entry->jsonSerialize(),
                        $this->search($query, new MemorySearchOptions($limit, $stores))
                    );
                }
            );
        }
        if ($this->addTool !== false) {
            $config = $this->addTool instanceof MemoryToolConfig ? $this->addTool : new MemoryToolConfig();
            $tools[] = new FunctionTool(
                $config->name ?? 'add_memory',
                $config->description ?? 'Add facts, preferences, or decisions to long-term memory.',
                ['type' => 'object', 'required' => ['entries'], 'properties' => [
                    'entries' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'stores' => $storeSchema,
                ]],
                function (array $input) use ($config): array {
                    $entries = $input['entries'] ?? [];
                    if (!is_array($entries) || $entries === []) {
                        throw new \InvalidArgumentException('Memory add tool requires at least one entry.');
                    }
                    $stores = $this->toolTargets($input, $config->stores);
                    $errors = [];
                    foreach ($entries as $entry) {
                        if (!is_string($entry)) {
                            throw new \InvalidArgumentException('Memory entries must be strings.');
                        }
                        try {
                            $this->add($entry, new MemoryAddOptions($stores));
                        } catch (AggregateMemoryException $error) {
                            array_push($errors, ...$error->errors);
                        }
                    }
                    if ($errors !== []) {
                        throw new AggregateMemoryException($errors);
                    }

                    return ['stored' => count($entries)];
                }
            );
        }
        foreach ($this->stores as $store) {
            if ($store instanceof ToolProvider) {
                foreach ($store->tools() as $tool) {
                    if ($tool instanceof Tool) {
                        $tools[] = $tool;
                    }
                }
            }
        }

        return $tools;
    }

    /**
     * @param list<string>|null $names
     * @return array<string, MemoryStore>
     */
    private function targets(?array $names, bool $writable = false): array
    {
        $names ??= array_keys(array_filter(
            $this->stores,
            static fn(MemoryStore $store): bool => !$writable || $store->config()->writable
        ));
        $targets = [];
        foreach ($names as $name) {
            $store = $this->stores[$name] ?? null;
            if ($store === null || ($writable && !$store->config()->writable)) {
                throw new \InvalidArgumentException('Unknown or unavailable memory store: ' . $name);
            }
            $targets[$name] = $store;
        }
        if ($writable && $targets === []) {
            throw new \InvalidArgumentException('No writable memory store matched.');
        }

        return $targets;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $scope
     * @return list<string>|null
     */
    private function toolTargets(array $input, ?array $scope): ?array
    {
        $requested = $input['stores'] ?? null;
        if ($requested === null || $requested === []) {
            return $scope;
        }
        if (!is_array($requested) || !array_is_list($requested)) {
            throw new \InvalidArgumentException('Memory stores must be a list of names.');
        }
        $names = [];
        foreach ($requested as $name) {
            if (!is_string($name) || ($scope !== null && !in_array($name, $scope, true))) {
                throw new \InvalidArgumentException('Memory store is outside the tool scope.');
            }
            $names[] = $name;
        }

        return $names;
    }

    /**
     * Resolve each store's extraction setting, validating the shapes the
     * coordinator needs to wire (writable, triggers, and the matching write
     * sinks).
     *
     * @param list<MemoryStore> $stores
     * @return list<ExtractionBinding>
     */
    private function resolveExtractionStores(array $stores): array
    {
        $bindings = [];
        foreach ($stores as $store) {
            $config = $store->config();
            $resolved = ExtractionResolver::resolve($config->extraction, $store);
            if ($resolved === null) {
                continue;
            }
            if (!$config->writable) {
                throw new \InvalidArgumentException(
                    "MemoryManager: store '{$config->name}' has extraction config but is not writable",
                );
            }
            if ($resolved->triggers === []) {
                throw new \InvalidArgumentException(
                    "MemoryManager: store '{$config->name}' has extraction config but no triggers",
                );
            }
            // Each extraction shape needs its matching write sink. An extractor
            // produces discrete entries written via add; without an extractor the
            // raw message batch goes to addMessages.
            if ($resolved->extractor !== null && !$store instanceof WritableMemoryStore) {
                throw new \InvalidArgumentException(
                    "MemoryManager: store '{$config->name}' has an extractor but no add method "
                        . '(extracted entries are written via add)',
                );
            }
            if ($resolved->extractor === null && !$store instanceof AddMessagesMemoryStore) {
                throw new \InvalidArgumentException(
                    "MemoryManager: store '{$config->name}' has extraction config without an extractor "
                        . 'but no add_messages method',
                );
            }
            $bindings[] = new ExtractionBinding($store, $resolved);
        }

        return $bindings;
    }

    /**
     * Wire background extraction for stores configured with extraction. Buffers
     * every message the agent produces and attaches each store's triggers. A
     * no-op when no store uses extraction.
     */
    private function initExtraction(Agent $agent): void
    {
        if ($this->extractionStores === []) {
            return;
        }

        $coordinator = new ExtractionCoordinator($this->extractionStores, $agent->auxModel());
        $this->coordinator = $coordinator;

        // Buffer every message so extraction has its own copy to save from.
        $agent->addHook(MessageAddedEvent::class, static function (object $event) use ($coordinator): void {
            if ($event instanceof MessageAddedEvent) {
                $coordinator->record($event->message);
            }
        });

        foreach ($this->extractionStores as $binding) {
            $triggerContext = new ExtractionTriggerContext(
                $agent,
                $this->makeFire($coordinator, $binding->store),
            );
            foreach ($binding->config->triggers as $trigger) {
                $trigger->attach($triggerContext);
            }
        }
    }

    private function provideContext(InjectionContext $context): ?string
    {
        $config = $this->injection;
        if ($config === false) {
            return null;
        }
        $spans = new MemorySpans($this->telemetry);
        $span = $spans->startMemoryInjectSpan($config->maxEntries);
        $entries = [];
        $injected = false;
        $formatError = false;
        try {
            if ($config->query !== null) {
                $query = ($config->query)($context);
            } else {
                $role = MessageInjection::shouldInject($context, InjectionTrigger::UserTurn) ? Role::User : Role::Assistant;
                $query = null;
                foreach (array_reverse($context->messages) as $message) {
                    if ($message->role === $role) {
                        $query = trim($message->text());
                        break;
                    }
                }
            }
            if ($query === null || trim($query) === '') {
                return null;
            }
            $entries = array_slice($this->search($query, new MemorySearchOptions($config->maxEntries)), 0, $config->maxEntries);
            if ($entries === []) {
                return null;
            }
            if ($config->format !== null) {
                try {
                    $formatted = ($config->format)($entries);
                    $injected = $formatted !== null && $formatted !== '';
                    return $formatted;
                } catch (\Throwable $error) {
                    $formatError = true;
                    throw $error;
                }
            }
            $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $lines = array_map(static fn(MemoryEntry $entry): string => '<entry source="' .
            $escape($entry->storeName ?? '') . '">' . $escape($entry->content) . '</entry>', $entries);

            $injected = true;
            return "<memory>\n" . implode("\n", $lines) . "\n</memory>";
        } finally {
            $spans->endMemoryInjectSpan($span, $injected, count($entries), $formatError);
        }
    }

    /** @return \Closure(?AfterInvocationEvent=): void */
    private function makeFire(ExtractionCoordinator $coordinator, MemoryStore $store): \Closure
    {
        return static function (?AfterInvocationEvent $event = null) use ($coordinator, $store): void {
            $coordinator->schedule($store, $event?->invocationContext, $event?->telemetryContext);
        };
    }

    /** @internal Drain scheduled plugin writes when returning from a synchronous invocation. */
    public function awaitScheduledExtraction(): void
    {
        $this->coordinator?->awaitScheduled();
    }
}
