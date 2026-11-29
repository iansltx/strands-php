<?php

declare(strict_types=1);

namespace Strands\Harness;

use Generator;
use ReflectionClass;
use Strands\Agent\Agent;
use Strands\Agent\AgentBase;
use Strands\Agent\AgentConfig;
use Strands\Agent\ConcurrentInvocationMode;
use Strands\Agent\Continuation;
use Strands\BackgroundTasks\BackgroundTasksConfig;
use Strands\ContextManager\ContextManager;
use Strands\ContextManager\ContextManagerConfig;
use Strands\ContextManager\ArchiveConfig;
use Strands\Harness\Internal\McpServers;
use Strands\Harness\Tools\MontyRuntime;
use Strands\Harness\Tools\ProgrammaticRuntime;
use Strands\Harness\Tools\ProgrammaticToolCaller;
use Strands\Harness\Tools\WebFetch;
use Strands\Harness\Tools\WebSearch;
use Strands\Harness\Internal\Paths;
use Strands\Harness\Internal\RecallOnlyMemoryStore;
use Strands\Harness\Internal\TelemetrySetup;
use Strands\Mcp\McpClient;
use Strands\Memory\Extraction\ExtractionConfig;
use Strands\Memory\Extraction\ModelExtractor;
use Strands\Memory\MemoryManager;
use Strands\Memory\MemoryStore;
use Strands\Messages\ContentBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\MultiAgent\Spec\AgentSpec;
use Strands\MultiAgent\Spec\Choice;
use Strands\Plugins\InterventionPlugin;
use Strands\Plugins\Plugin;
use Strands\Sandbox\NotASandboxLocalEnvironment;
use Strands\Sandbox\Sandbox;
use Strands\Session\SaveLatestStrategy;
use Strands\Session\SessionManager;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\Storage;
use Strands\Support\Json;
use Strands\Telemetry\TelemetryPlugin;
use Strands\Tools\Tool;
use Strands\Tools\ToolProvider;
use Strands\VendedInterventions\Cedar\CedarAuthorization;
use Strands\VendedMemoryStores\FileMemoryStore;
use Strands\VendedPlugins\AgentSkills;
use Strands\VendedPlugins\HumanInTheLoop;
use Strands\VendedPlugins\RiskClassifier;
use Strands\VendedPlugins\Todos;
use Strands\VendedTools\Edit;
use Strands\VendedTools\Read;
use Strands\VendedTools\Shell;
use Strands\VendedTools\Subagent;
use Strands\VendedTools\Write;

final class Harness
{
    /**
     * @param list<Tool|callable|AgentBase|McpClient|iterable<mixed>> $tools
     * @param list<Plugin> $plugins
     * @param null|'stdio'|callable(string): mixed $interventionAsk
     */
    public static function create(
        Config|Options|null $config = null,
        ?Model $model = null,
        array $tools = [],
        array $plugins = [],
        ?Sandbox $sandbox = null,
        ?string $baseDir = null,
        ?Storage $storage = null,
        ?ProgrammaticRuntime $programmaticRuntime = null,
        string|callable|null $interventionAsk = null,
    ): Agent {
        $options = $config instanceof Options ? $config : ($config ?? Config::define())->toOptions($baseDir);
        $values = $options->toArray();
        $requestedTools = $values['builtinTools'] ?? null;
        $selection = self::toolSelection($requestedTools);
        $modelSpec = $values['model'] ?? Defaults::DEFAULT_MODEL;
        if (!is_string($modelSpec) && !$modelSpec instanceof Model) {
            throw new ConfigValidationException(['A model module must export a Model or a model identifier.']);
        }
        $main = $model ?? $modelSpec;
        $webSearch = self::webSearchMode($selection['web_search'], $requestedTools, $main);
        $cooperativeHttp = ($values['backgroundTasks'] ?? true) !== false;
        $model ??= $modelSpec instanceof Model ? $modelSpec : ModelResolver::resolve(
            $modelSpec,
            effort: (string) $values['effort'],
            webSearch: $webSearch === 'native',
            caching: ($values['caching'] ?? true) !== false,
            cooperativeHttp: $cooperativeHttp,
        );
        $webFetch = $selection['web_fetch'];
        $configuredAnalyst = $webFetch instanceof \stdClass ? ($webFetch->model ?? null) : null;
        if ($configuredAnalyst !== null && !is_string($configuredAnalyst) && !$configuredAnalyst instanceof Model) {
            throw new ConfigValidationException(['A web_fetch model module must export a Model or a model identifier.']);
        }
        $memory = $options->memory();
        $defaultMemory = $memory !== false && !$memory instanceof MemoryManager && ($values['memoryStores'] ?? []) === [];
        $analyst = $webFetch !== false || $defaultMemory
            ? ModelResolver::resolveWebFetch($main, $configuredAnalyst, $cooperativeHttp)
            : $model;
        $servers = $values['mcpServers'] ?? null;
        $mcp = is_string($servers) || $servers instanceof \stdClass ? McpServers::load($servers) : [];
        $configuredSandbox = $values['sandbox'] ?? null;
        if ($configuredSandbox !== null && !$configuredSandbox instanceof Sandbox) {
            throw new ConfigValidationException(['A sandbox module must export a Sandbox.']);
        }
        $storage ??= $values['storage'] ?? null;
        if ($storage !== null && !$storage instanceof Storage) {
            throw new ConfigValidationException(['agentConfig.storage must be a Storage instance.']);
        }

        return self::assemble(
            $options,
            $model,
            $selection,
            [...self::configuredTools($values['tools'] ?? []), ...$tools, ...$mcp],
            [...self::configuredPlugins($values['plugins'] ?? []), ...$plugins],
            $sandbox ?? $configuredSandbox ?? new NotASandboxLocalEnvironment(),
            $analyst,
            $storage,
            webSearch: $webSearch,
            programmaticRuntime: $programmaticRuntime,
            interventionAsk: $interventionAsk,
        );
    }

    /**
     * @param array<string, bool|\stdClass|'exa'> $selection
     * @param list<Tool|callable|AgentBase|McpClient|iterable<mixed>> $tools
     * @param list<Plugin> $consumerPlugins
     * @param AgentSpec<mixed, mixed, mixed>|null $child
     * @param 'native'|'agentcore'|'exa'|null $webSearch
     * @param null|'stdio'|callable(string): mixed $interventionAsk
     */
    private static function assemble(
        Options $options,
        Model $model,
        array $selection,
        array $tools,
        array $consumerPlugins,
        Sandbox $sandbox,
        Model $analyst,
        ?Storage $storage = null,
        ?AgentSpec $child = null,
        ?string $webSearch = null,
        ?ProgrammaticRuntime $programmaticRuntime = null,
        string|callable|null $interventionAsk = null,
    ): Agent {
        $values = $options->toArray();
        $plugins = self::plugins($values, $options, $consumerPlugins, $interventionAsk);
        $builtins = self::builtinTools($selection, $model, $analyst, $programmaticRuntime ?? new MontyRuntime(), $webSearch);
        $subagent = $selection['subagent'];
        if ($subagent !== false) {
            $depth = $subagent instanceof \stdClass ? ($subagent->maxDepth ?? null) : null;
            $builtinNames = [...array_keys(array_diff_key($builtins, ['web_search' => true])), 'subagent'];
            $namedConsumerTools = array_map(static fn (Tool $tool): string => $tool->name(), array_filter(
                $tools,
                static fn (mixed $tool): bool => $tool instanceof Tool,
            ));
            $choices = array_values(array_unique([...$builtinNames, ...$namedConsumerTools]));
            $builtins['subagent'] = Subagent::create(
                builder: static function (AgentSpec $spec) use ($options, $model, $selection, $tools, $consumerPlugins, $sandbox, $webSearch, $analyst, $programmaticRuntime, $interventionAsk): Agent {
                    $childTools = $tools;
                    $childSelection = $selection;
                    if ($spec->tools !== null) {
                        foreach (array_keys($childSelection) as $name) {
                            if ($name !== 'web_search' && !in_array($name, $spec->tools, true)) {
                                $childSelection[$name] = false;
                            }
                        }
                        $childTools = array_values(array_filter($tools, static fn (mixed $tool): bool =>
                            $tool instanceof McpClient || ($tool instanceof Tool && in_array($tool->name(), $spec->tools, true))));
                    }

                    return self::assemble(
                        $options,
                        $model,
                        $childSelection,
                        $childTools,
                        $consumerPlugins,
                        $sandbox,
                        $analyst,
                        child: $spec,
                        webSearch: $webSearch,
                        programmaticRuntime: $programmaticRuntime,
                        interventionAsk: $interventionAsk,
                    );
                },
                tools: new Choice($choices, multiple: true),
                context: new Choice(['none', 'all', 'no_tools']),
                maxDepth: is_int($depth) ? $depth : Defaults::DEFAULT_SUBAGENT_MAX_DEPTH,
                description: Subagent::DESCRIPTION . ' Do not poll for progress or redo its work.',
            );
        }
        $memory = self::memory($options->memory(), $values['memoryStores'] ?? [], $analyst, $child !== null);
        self::checkToolNames(
            ['a built-in tool', true, $builtins],
            ['tools', false, $tools],
            ['a built-in plugin', true, self::pluginTools(array_slice($plugins, count($consumerPlugins)))],
            ['plugins', false, self::pluginTools($consumerPlugins)],
            ['memory', false, $memory?->tools() ?? []],
        );
        $agentTools = [...array_values($builtins), ...$tools];
        $subagentTool = array_find($agentTools, static fn (mixed $tool): bool => $tool instanceof Tool && $tool->name() === 'subagent');
        [$session, $sessionStorage] = self::session($child === null ? $options->session() : false, $storage);
        $description = $values['description'] ?? null;
        $id = $values['id'] ?? 'agent';
        $maxIterations = $values['maxIterations'] ?? null;
        $context = $values['contextManager'] ?? null;
        if ($child !== null && $context instanceof ContextManager) {
            $context = Defaults::DEFAULT_CONTEXT_MANAGER;
        }
        $configuration = [
            'model' => $model,
            'tools' => $agentTools,
            'systemPrompt' => $child === null ? self::systemPrompt($options) : Prompt::buildSystemPrompt(
                is_string($child->instructions) ? $child->instructions : null,
            ),
            'appState' => $child === null ? self::state($values['appState'] ?? null) : [],
            'modelState' => $child === null ? self::state($values['modelState'] ?? null) : [],
            'contextManager' => self::context($context),
            'displayOutput' => $child === null && ($values['displayOutput'] ?? false) === true,
            'name' => $child->name ?? (string) $values['name'],
            'id' => $child->name ?? (is_string($id) ? $id : 'agent'),
            'description' => $child === null && is_string($description) ? $description : null,
            'maxIterations' => is_int($maxIterations) ? $maxIterations : null,
            'sessionManager' => $session,
            'plugins' => $plugins,
            'autoLoadSession' => ($values['autoLoadSession'] ?? true) === true,
            'autoSaveSession' => ($values['autoSaveSession'] ?? true) === true,
            'storage' => $storage ?? $sessionStorage,
            'memoryManager' => $memory,
            'checkpointing' => $child === null && ($values['checkpointing'] ?? false) === true,
            'sandbox' => $sandbox,
            'backgroundTasks' => self::backgroundTasks($values['backgroundTasks'] ?? true, $subagentTool instanceof Tool ? $subagentTool : null),
            'interventions' => [],
        ];

        $overrides = $child === null ? $values : array_intersect_key($values, ['hooks' => true]);
        $agent = new Agent(self::agentConfig($configuration, $overrides));
        foreach ($sandbox->getTools() as $tool) {
            $agent->toolRegistry()->remove($tool->name());
        }

        return $agent;
    }

    /** @param array{string, bool, iterable<mixed>} ...$sources */
    private static function checkToolNames(array ...$sources): void
    {
        $seen = [];
        foreach ($sources as [$source, $builtin, $tools]) {
            foreach ($tools as $tool) {
                if (!$tool instanceof Tool) {
                    continue;
                }
                $key = strtolower(str_replace('-', '_', $tool->name()));
                if (isset($seen[$key])) {
                    [$previous, $previousBuiltin] = $seen[$key];
                    $from = $previous === $source ? $source : $previous . ' and ' . $source;
                    $remedy = $builtin || $previousBuiltin
                        ? 'Rename the tool or disable the built-in through builtinTools or builtinPlugins.'
                        : 'Rename one so each tool has a unique name.';
                    throw new \InvalidArgumentException(sprintf(
                        "Tool name '%s' is registered more than once (from %s). %s",
                        $tool->name(),
                        $from,
                        $remedy,
                    ));
                }
                $seen[$key] = [$source, $builtin];
            }
        }
    }

    /**
     * @param list<Plugin> $plugins
     * @return Generator<mixed>
     */
    private static function pluginTools(array $plugins): Generator
    {
        foreach ($plugins as $plugin) {
            if ($plugin instanceof ToolProvider) {
                yield from $plugin->tools();
            }
        }
    }

    /**
     * @param array<string, mixed> $configuration
     * @param array<string, mixed> $overrides
     */
    private static function agentConfig(array $configuration, array $overrides): AgentConfig
    {
        if (array_key_exists('messages', $overrides)) {
            $overrides['messages'] = self::initialMessages($overrides['messages']);
        }
        if (($overrides['structuredOutputSchema'] ?? null) instanceof \stdClass) {
            $overrides['structuredOutputSchema'] = self::jsonObject($overrides['structuredOutputSchema']);
        }
        $mode = $overrides['concurrentInvocationMode'] ?? null;
        if (is_string($mode)) {
            $overrides['concurrentInvocationMode'] = ConcurrentInvocationMode::tryFrom($mode)
                ?? throw new ConfigValidationException(['Unknown agentConfig.concurrentInvocationMode: ' . $mode]);
        }
        $type = new ReflectionClass(AgentConfig::class);
        $fields = $type->getConstructor()?->getParameters() ?? [];
        $allowed = array_fill_keys(array_map(static fn (\ReflectionParameter $field): string => $field->getName(), $fields), true);

        return $type->newInstanceArgs($configuration + array_intersect_key($overrides, $allowed));
    }

    /** @return list<Message> */
    private static function initialMessages(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ConfigValidationException(['agentConfig.messages must be a list of messages.']);
        }
        $messages = [];
        foreach ($value as $item) {
            if ($item instanceof Message) {
                $messages[] = $item;
                continue;
            }
            $item = $item instanceof \stdClass ? self::jsonObject($item) : $item;
            if (!is_array($item) || !isset($item['role'], $item['content'])) {
                throw new ConfigValidationException(['agentConfig.messages entries must have a role and content.']);
            }
            array_push($messages, ...Continuation::normalize($item));
        }

        return $messages;
    }

    /** @return array<string, mixed> */
    private static function jsonObject(\stdClass $value): array
    {
        return Json::decodeObject(Json::encode($value));
    }

    /** @return array<string, mixed> */
    private static function state(mixed $state): array
    {
        $state = $state instanceof \stdClass ? get_object_vars($state) : $state;

        return is_array($state) ? array_filter($state, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }

    /** @return list<Tool|callable|AgentBase|McpClient> */
    private static function configuredTools(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new ConfigValidationException(['Tool modules must export a callable, SDK tool, agent, MCP client, or list of them.']);
        }
        $tools = [];
        foreach ($values as $value) {
            if (!$value instanceof Tool && !$value instanceof AgentBase && !$value instanceof McpClient && !is_callable($value)) {
                throw new ConfigValidationException(['Tool modules must export a callable, SDK tool, agent, MCP client, or list of them.']);
            }
            $tools[] = $value;
        }

        return $tools;
    }

    /** @return list<Plugin> */
    private static function configuredPlugins(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new ConfigValidationException(['Plugin modules must export a Plugin or a list of plugins.']);
        }
        $plugins = [];
        foreach ($values as $value) {
            if (!$value instanceof Plugin) {
                throw new ConfigValidationException(['Plugin modules must export a Plugin or a list of plugins.']);
            }
            $plugins[] = $value;
        }

        return $plugins;
    }

    private static function backgroundTasks(mixed $settings, ?Tool $forced): BackgroundTasksConfig|false
    {
        if ($settings === false) {
            return false;
        }
        if ($settings === true) {
            $settings = new BackgroundTasksConfig('manage_background_task');
        } elseif ($settings instanceof \stdClass) {
            $settings = self::backgroundTasksFromConfig($settings, $forced?->name());
        }
        if (!$settings instanceof BackgroundTasksConfig) {
            throw new ConfigValidationException(['agentConfig.backgroundTasks must be a boolean or an object.']);
        }

        return $forced === null ? $settings : $settings->withAlways($forced);
    }

    private static function backgroundTasksFromConfig(\stdClass $config, ?string $forced): BackgroundTasksConfig
    {
        $name = $config->manageToolName ?? 'manage_background_task';
        $wait = $config->waitForCompletion ?? true;
        $concurrency = $config->maxConcurrency ?? 4;
        $timeout = $config->timeout ?? null;
        if (!is_string($name) || !is_bool($wait) || !is_int($concurrency) || ($timeout !== null && !is_int($timeout) && !is_float($timeout))) {
            throw new ConfigValidationException(['agentConfig.backgroundTasks has an invalid task name, wait flag, concurrency, or timeout.']);
        }
        $selectors = [];
        foreach (['agentic', 'always', 'never'] as $mode) {
            $tools = $config->{$mode} ?? null;
            if ($tools === null) {
                $selectors[$mode] = null;
                continue;
            }
            if (!is_array($tools) || !array_is_list($tools) || !array_all($tools, static fn (mixed $tool): bool => is_string($tool))) {
                throw new ConfigValidationException(['agentConfig.backgroundTasks.' . $mode . ' must list tool names.']);
            }
            $selectors[$mode] = array_values(array_filter($tools, static fn (string $tool): bool => $tool !== $forced));
        }

        return new BackgroundTasksConfig(
            $name,
            $wait,
            $selectors['agentic'],
            $selectors['always'] ?? [],
            $selectors['never'] ?? [],
            $concurrency,
            $timeout === null ? null : $timeout / 1_000,
        );
    }

    /** @return array<string, bool|\stdClass|'exa'> */
    private static function toolSelection(mixed $requested): array
    {
        $selected = [];
        foreach (Defaults::BUILTIN_TOOL_NAMES as $name) {
            $choice = match (true) {
                is_array($requested) => in_array($name, $requested, true),
                $requested instanceof \stdClass => $requested->{$name} ?? $requested->{'*'} ?? true,
                default => true,
            };
            if ($name === 'subagent' && $choice instanceof \stdClass && ($choice->maxDepth ?? null) === 0) {
                $choice = false;
            }
            $selected[$name] = $choice instanceof \stdClass || ($name === 'web_search' && $choice === 'exa')
                ? $choice : $choice === true;
        }

        return $selected;
    }

    /** @return 'native'|'agentcore'|'exa'|null */
    private static function webSearchMode(bool|\stdClass|string $setting, mixed $requested, Model|string $model): ?string
    {
        if ($setting === false) {
            return null;
        }
        if ($setting === 'exa') {
            error_log('Every web_search query will be sent to Exa and is subject to its privacy policy at https://exa.ai/privacy-policy.');
            return 'exa';
        }
        $kind = ModelResolver::webSearchKind($model);
        $explicit = is_array($requested) ? in_array('web_search', $requested, true)
            : ($requested instanceof \stdClass && property_exists($requested, 'web_search'));
        if ($kind === null && $explicit) {
            $target = is_string($model) ? 'Model ' . $model : 'The supplied model';
            throw new \InvalidArgumentException($target . " has no built-in web search. Set builtinTools.web_search to 'exa' to use Exa, or omit web_search.");
        }

        return $kind;
    }

    /**
     * @param array<string, bool|\stdClass|'exa'> $selection
     * @param 'native'|'agentcore'|'exa'|null $webSearch
     * @return array<string, Tool>
     */
    private static function builtinTools(
        array $selection,
        Model $model,
        Model $webFetchModel,
        ProgrammaticRuntime $runtime,
        ?string $webSearch,
    ): array {
        $tools = [];
        foreach ($selection as $name => $option) {
            if ($option === false) {
                continue;
            }
            $settings = $option instanceof \stdClass ? get_object_vars($option) : [];
            $description = $settings['description'] ?? null;
            $transport = $settings['transport'] ?? 'curl';
            $tool = match ($name) {
                'shell' => Shell::make(description: is_string($description) ? $description : Shell::DESCRIPTION),
                'read' => Read::create(media: ($settings['media'] ?? ModelResolver::supportsMedia($model)) === true),
                'write' => Write::create(),
                'edit' => Edit::create(),
                'web_fetch' => WebFetch::make($webFetchModel, is_string($transport) ? $transport : 'curl'),
                'web_search' => match ($webSearch) {
                    'agentcore' => WebSearch::makeAgentCore(),
                    'exa' => WebSearch::makeExa(),
                    default => null,
                },
                'programmatic_tool_caller' => self::programmatic($settings, $runtime),
                default => null,
            };
            if ($tool !== null) {
                $tools[$name] = $tool;
            }
        }

        return $tools;
    }

    /** @param array<string, mixed> $settings */
    private static function programmatic(array $settings, ProgrammaticRuntime $runtime): ProgrammaticToolCaller
    {
        $allowed = $settings['allowedTools'] ?? null;
        if ($allowed !== null && (!is_array($allowed) || !array_is_list($allowed) || !array_all($allowed, static fn (mixed $name): bool => is_string($name)))) {
            throw new ConfigValidationException(['programmatic_tool_caller.allowedTools must list tool names.']);
        }
        $timeout = array_key_exists('timeout', $settings) ? $settings['timeout'] : ProgrammaticToolCaller::DEFAULT_TIMEOUT;
        if ($timeout !== null && !is_int($timeout) && !is_float($timeout)) {
            throw new ConfigValidationException(['programmatic_tool_caller.timeout must be a number or null.']);
        }

        return new ProgrammaticToolCaller($allowed, $timeout, $runtime);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<Plugin> $plugins
     * @param null|'stdio'|callable(string): mixed $interventionAsk
     * @return list<Plugin>
     */
    private static function plugins(array $values, Options $options, array $plugins, string|callable|null $interventionAsk): array
    {
        $hasSkills = array_any($plugins, static fn(Plugin $plugin): bool => $plugin instanceof AgentSkills);
        $skills = $values['skills'] ?? false;
        if ($skills === true) {
            $directory = rtrim($options->baseDir, '/\\') . '/' . Defaults::DEFAULT_SKILLS_DIR;
            $skills = is_dir($directory) ? [$directory] : [];
        }
        if (!$hasSkills && is_array($skills) && $skills !== []) {
            $plugins[] = new AgentSkills($skills);
        }
        $names = array_map(static fn(Plugin $plugin): string => $plugin->name(), $plugins);
        if (!in_array('telemetry', $names, true) && !array_any($plugins, static fn (Plugin $plugin): bool => $plugin instanceof TelemetryPlugin)) {
            $telemetry = TelemetrySetup::telemetry();
            if ($telemetry?->config->enabled) {
                $plugins[] = $telemetry->plugin();
            }
        }
        $requested = $values['builtinPlugins'] ?? Defaults::DEFAULT_BUILTIN_PLUGINS;
        foreach (is_array($requested) ? $requested : [] as $name) {
            $plugin = match ($name) {
                'todos' => new Todos(),
                'environment' => new EnvironmentContext(),
                default => null,
            };
            if (
                $plugin !== null && !array_any($plugins, static fn (Plugin $existing): bool =>
                    $existing instanceof $plugin || $existing->name() === $plugin->name())
            ) {
                $plugins[] = $plugin;
            }
        }
        $interventions = $values['interventions'] ?? [];
        foreach (is_array($interventions) ? $interventions : [$interventions] as $value) {
            $plugin = self::intervention($value, $interventionAsk, $options->baseDir);
            if ($plugin !== null) {
                $plugins[] = $plugin;
            }
        }

        return $plugins;
    }

    /** @param null|'stdio'|callable(string): mixed $ask */
    private static function intervention(mixed $value, string|callable|null $ask, string $baseDir): ?InterventionPlugin
    {
        if ($value instanceof InterventionPlugin) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('An intervention must be a preset, policy, or InterventionPlugin.');
        }
        $preset = trim($value);
        if (str_ends_with($preset, '.cedar')) {
            return new CedarAuthorization((new Paths($baseDir))->resolve($preset));
        }

        return match ($preset) {
            'off' => null,
            'ask' => new HumanInTheLoop(ask: $ask),
            'smart' => HumanInTheLoop::auto(ask: $ask),
            default => new HumanInTheLoop(ask: $ask, classifier: RiskClassifier::llm(systemPrompt: $value)),
        };
    }

    /** @return array{?SessionManager, ?Storage} */
    private static function session(bool|\stdClass|SessionManager $option, ?Storage $storage): array
    {
        if ($option instanceof SessionManager) {
            return [$option, $storage];
        }
        if ($option === false) {
            return [null, $storage];
        }
        $configured = $option->id ?? null;
        $id = is_string($configured) && $configured !== ''
            ? preg_replace('/[^a-z0-9_-]/', '-', strtolower(trim($configured))) ?: 'default'
            : bin2hex(random_bytes(4));
        $storage ??= new LocalFileStorage((string) ($option->dir ?? Defaults::DEFAULT_SESSION_DIR));

        return [new SnapshotSessionManager($id, $storage, SaveLatestStrategy::Message), $storage];
    }

    private static function memory(
        bool|\stdClass|MemoryManager $option,
        mixed $configuredStores,
        Model $analyst,
        bool $readOnly,
    ): ?MemoryManager {
        if ($option instanceof MemoryManager) {
            return $readOnly ? null : $option;
        }
        if ($option === false) {
            return null;
        }
        if (!is_array($configuredStores) || !array_is_list($configuredStores)) {
            throw new ConfigValidationException(['Memory modules must export a MemoryStore or a list of stores.']);
        }
        $stores = [];
        foreach ($configuredStores as $store) {
            if (!$store instanceof MemoryStore) {
                throw new ConfigValidationException(['Memory modules must export a MemoryStore or a list of stores.']);
            }
            $stores[] = $readOnly ? new RecallOnlyMemoryStore($store) : $store;
        }
        if ($stores !== []) {
            return new MemoryManager($stores);
        }
        $storage = (new LocalFileStorage((string) ($option->dir ?? Defaults::DEFAULT_MEMORY_DIR)))->namespace('');

        return new MemoryManager([new FileMemoryStore(
            'memory',
            $storage,
            writable: !$readOnly,
            extraction: $readOnly ? false : new ExtractionConfig(extractor: new ModelExtractor($analyst)),
        )]);
    }

    private static function context(mixed $value): ContextManager|ContextManagerConfig|string|false
    {
        if ($value === null || $value === false) {
            return false;
        }
        if (is_string($value) || $value instanceof ContextManagerConfig || $value instanceof ContextManager) {
            return $value;
        }
        if (!$value instanceof \stdClass || array_diff_key(get_object_vars($value), ['strategies' => true, 'archive' => true, 'stash' => true]) !== []) {
            throw new ConfigValidationException(['contextManager must use the strategies and archive settings or a preset.']);
        }
        $strategies = $value->strategies ?? null;
        if ($strategies !== null && (!is_array($strategies) || !array_is_list($strategies) || !array_all($strategies, static fn (mixed $entry): bool => is_string($entry)))) {
            throw new ConfigValidationException(['Portable context strategies must be a list of preset names.']);
        }
        $archive = $value->archive ?? $value->stash ?? null;
        if ($archive instanceof \stdClass) {
            $allowed = ['retrievalTool' => true, 'retrieval_tool' => true];
            $retrieve = $archive->retrievalTool ?? $archive->retrieval_tool ?? true;
            if (!is_bool($retrieve) || array_diff_key(get_object_vars($archive), $allowed) !== []) {
                throw new ConfigValidationException(['Portable archive settings accept retrievalTool. Use a ContextManagerConfig for custom storage.']);
            }
            $archive = new ArchiveConfig(retrievalTool: $retrieve);
        }
        if ($archive !== null && !is_bool($archive) && !$archive instanceof ArchiveConfig) {
            throw new ConfigValidationException(['contextManager.archive must be a boolean or an archive settings object.']);
        }

        return new ContextManagerConfig(strategies: $strategies, archive: $archive);
    }

    /** @return string|list<ContentBlock>|null */
    private static function systemPrompt(Options $options): string|array|null
    {
        $prompt = $options->systemPrompt();
        if (!is_array($prompt)) {
            return $prompt;
        }
        $blocks = [];
        foreach ($prompt as $item) {
            $item = $item instanceof \stdClass ? self::jsonObject($item) : $item;
            if (is_array($item)) {
                $item = ContentBlockFactory::fromArray(array_filter($item, is_string(...), ARRAY_FILTER_USE_KEY));
            }
            if (!$item instanceof ContentBlock) {
                throw new \InvalidArgumentException('System prompt entries must be content blocks.');
            }
            $blocks[] = $item;
        }

        return $blocks;
    }
}
