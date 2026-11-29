<?php

/**
 * Derived from harness-py/config.py and harness-ts/config.ts at 823eabffa (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Harness;

use Amp\Future;
use Strands\Agent\Agent;
use Strands\BackgroundTasks\BackgroundTasksConfig;
use Strands\ContextManager\ContextManager;
use Strands\ContextManager\ContextManagerConfig;
use Strands\Harness\Internal\Paths;
use Strands\Memory\MemoryManager;
use Strands\Plugins\InterventionPlugin;
use Strands\Session\SessionManager;

/**
 * Immutable harness options with paths resolved against a base directory.
 *
 * Conversion follows TS baseDir semantics for default session/memory paths and single skill paths;
 * http:// skill URLs are also preserved, as in Python. SDK passthrough is carried in agentConfig.
 */
final readonly class Options
{
    /** @param array<string, mixed> $values */
    private function __construct(private array $values, public string $baseDir)
    {
    }

    /**
     * @param array<string, string>|null $environment
     * @param (callable(\stdClass, string): mixed)|null $moduleResolver
     */
    public static function fromConfig(
        Config $config,
        ?string $baseDir = null,
        ?array $environment = null,
        ?callable $moduleResolver = null,
    ): self {
        $data = $config->jsonSerialize();
        if ($moduleResolver === null) {
            self::rejectReferences($data);
        }
        $paths = new Paths($baseDir, $environment);
        $options = get_object_vars($data->agentConfig);
        if ($moduleResolver !== null) {
            foreach (get_object_vars($data->agentConfigModules) as $key => $reference) {
                $options[$key] = $moduleResolver($reference, $paths->baseDir());
            }
        }
        foreach (['name', 'model', 'effort', 'contextManager'] as $key) {
            $options[$key] = $data->{$key};
        }
        foreach (['description', 'instructions'] as $key) {
            if ($data->{$key} !== '') {
                $options[$key] = $data->{$key};
            }
        }
        // The materialized portable default must NOT become an explicit request for native search.
        if ($data->builtinTools !== Defaults::DEFAULT_BUILTIN_TOOLS) {
            $options['builtinTools'] = $data->builtinTools;
        }
        if ($data->caching === false) {
            $options['caching'] = false;
        }
        if ($data->builtinPlugins !== Defaults::DEFAULT_BUILTIN_PLUGINS) {
            $options['builtinPlugins'] = $data->builtinPlugins;
        }
        foreach (['session' => Defaults::DEFAULT_SESSION_DIR, 'memory' => Defaults::DEFAULT_MEMORY_DIR] as $key => $dir) {
            if ($data->{$key} === false) {
                $options[$key] = false;
            } else {
                $settings = $data->{$key} === true ? new \stdClass() : $data->{$key};
                $settings->dir = $paths->resolve($settings->dir ?? $dir);
                $options[$key] = $settings;
            }
        }
        $skills = $data->skills;
        $options['skills'] = is_bool($skills) ? $skills : array_map(
            static fn(string $source): string => str_starts_with($source, 'https://') || str_starts_with($source, 'http://')
                ? $source : $paths->resolve($source),
            is_string($skills) ? [$skills] : $skills,
        );
        $interventions = $data->interventions === null ? []
            : (is_string($data->interventions) ? [$data->interventions] : $data->interventions);
        if ($interventions !== []) {
            $interventions = array_map(
                static fn(string $value): string => str_ends_with(trim($value), '.cedar')
                    ? $paths->resolve(trim($value)) : $value,
                $interventions,
            );
        }
        if ($moduleResolver !== null) {
            self::resolveRuntimeModules($options, $data, $paths, $moduleResolver);
            array_push($interventions, ...self::loadModules($data->interventionModules, $paths, $moduleResolver));
        }
        if ($interventions !== []) {
            $options['interventions'] = count($interventions) === 1 ? $interventions[0] : $interventions;
        }
        $mcpServers = self::mcpServers($data->mcpServers, $paths);
        if ($mcpServers !== null) {
            $options['mcpServers'] = $mcpServers;
        }

        return new self($options, $paths->baseDir());
    }

    /**
     * @param array<string, mixed> $options
     * @param callable(\stdClass, string): mixed $resolve
     */
    private static function resolveRuntimeModules(array &$options, \stdClass $data, Paths $paths, callable $resolve): void
    {
        $base = $paths->baseDir();
        if ($data->modelModule !== null) {
            $options['model'] = $resolve($data->modelModule, $base) ?? $options['model'];
        }
        if ($data->sandbox !== null) {
            $options['sandbox'] = $resolve($data->sandbox, $base);
        }
        $tools = self::loadModules($data->tools, $paths, $resolve);
        foreach (self::loadModules($data->subagents, $paths, $resolve, invoke: true) as $agent) {
            if (!$agent instanceof Agent) {
                throw new \InvalidArgumentException('Subagent modules must export agents or agent factories.');
            }
            $tools[] = $agent->asTool();
        }
        if ($tools !== []) {
            $options['tools'] = $tools;
        }
        $plugins = self::loadModules($data->plugins, $paths, $resolve);
        if ($plugins !== []) {
            $options['plugins'] = $plugins;
        }
        if ($data->memory !== false) {
            $stores = self::loadModules($data->memoryStores, $paths, $resolve);
            if ($stores !== []) {
                $options['memoryStores'] = $stores;
            }
        }
        $builtins = $options['builtinTools'] ?? null;
        if (
            $builtins instanceof \stdClass && ($builtins->web_fetch ?? null) instanceof \stdClass &&
            ($builtins->web_fetch->model ?? null) instanceof \stdClass
        ) {
            $builtins->web_fetch->model = $resolve($builtins->web_fetch->model, $base);
        }
    }

    /**
     * @param list<\stdClass> $references
     * @param callable(\stdClass, string): mixed $resolve
     * @return list<mixed>
     */
    private static function loadModules(array $references, Paths $paths, callable $resolve, bool $invoke = false): array
    {
        $values = [];
        foreach ($references as $reference) {
            $value = $resolve($reference, $paths->baseDir());
            if ($invoke && is_callable($value)) {
                $value = $value();
                if ($value instanceof Future) {
                    $value = $value->await();
                }
            }
            array_push($values, ...(is_array($value) && array_is_list($value) ? $value : [$value]));
        }

        return $values;
    }

    /**
     * Explicit SDK overrides win over the portable definition; null is not omission. Manager null
     * retains the factory's sugar fallback, whereas an explicit null systemPrompt disables the prompt.
     *
     * @param string|list<mixed>|null|UnsetValue $systemPrompt Raw SDK content blocks may be supplied.
     * @param string|InterventionPlugin|list<string|InterventionPlugin>|null|UnsetValue $interventions
     */
    public function withOverrides(
        string|array|null|UnsetValue $systemPrompt = UnsetValue::Value,
        SessionManager|null|UnsetValue $sessionManager = UnsetValue::Value,
        MemoryManager|null|UnsetValue $memoryManager = UnsetValue::Value,
        BackgroundTasksConfig|bool|UnsetValue $backgroundTasks = UnsetValue::Value,
        string|InterventionPlugin|array|null|UnsetValue $interventions = UnsetValue::Value,
        ContextManager|ContextManagerConfig|string|false|null|UnsetValue $contextManager = UnsetValue::Value,
    ): self {
        if (is_array($systemPrompt) && !array_is_list($systemPrompt)) {
            throw new \InvalidArgumentException('systemPrompt must be a string, a list of content blocks, or null.');
        }
        $values = $this->toArray();
        $overrides = [
            'systemPrompt' => $systemPrompt,
            'sessionManager' => $sessionManager,
            'memoryManager' => $memoryManager,
            'backgroundTasks' => $backgroundTasks,
            'interventions' => $interventions,
            'contextManager' => $contextManager,
        ];
        foreach ($overrides as $key => $value) {
            if ($value !== UnsetValue::Value) {
                $values[$key] = self::copy($value);
            }
        }

        return new self($values, $this->baseDir);
    }

    /** @return string|list<mixed>|null A supplied SDK prompt beats the harness contract/instructions. */
    public function systemPrompt(): string|array|null
    {
        if (!array_key_exists('systemPrompt', $this->values)) {
            $instructions = $this->values['instructions'] ?? null;
            if ($instructions !== null && !is_string($instructions)) {
                throw new \InvalidArgumentException('instructions must be a string.');
            }
            return Prompt::buildSystemPrompt($instructions);
        }
        $value = $this->values['systemPrompt'];
        if ($value === null || is_string($value)) {
            return $value;
        }
        if (is_array($value) && array_is_list($value)) {
            return array_map(self::copy(...), $value);
        }
        throw new \InvalidArgumentException('systemPrompt must be a string, a list of content blocks, or null.');
    }

    /** Inspect precedence without building a session manager. */
    public function session(): bool|\stdClass|SessionManager
    {
        $manager = $this->values['sessionManager'] ?? null;
        if ($manager !== null) {
            if (!$manager instanceof SessionManager) {
                throw new \LogicException('sessionManager requires a SessionManager instance; JSON is not an executable manager.');
            }
            return $manager;
        }

        $value = $this->values['session'];
        return $value instanceof \stdClass ? self::copyObject($value) : $value;
    }

    /** Inspect precedence without building a memory manager. */
    public function memory(): bool|\stdClass|MemoryManager
    {
        $manager = $this->values['memoryManager'] ?? null;
        if ($manager !== null) {
            if (!$manager instanceof MemoryManager) {
                throw new \LogicException('memoryManager requires a MemoryManager instance; JSON is not an executable manager.');
            }
            return $manager;
        }

        $value = $this->values['memory'];
        return $value instanceof \stdClass ? self::copyObject($value) : $value;
    }

    /** @return array<string, mixed> Data is copied; explicitly supplied SDK object identities are retained. */
    public function toArray(): array
    {
        $values = $this->values;
        foreach ($values as $key => $value) {
            $values[$key] = self::copy($value);
        }

        return $values;
    }

    private static function rejectReferences(\stdClass $data): void
    {
        foreach (['tools', 'subagents', 'plugins', 'memoryStores', 'interventionModules'] as $key) {
            foreach ($data->{$key} as $index => $reference) {
                self::rejectReference($reference, $key . '[' . $index . ']');
            }
        }
        foreach (['modelModule', 'sandbox'] as $key) {
            if ($data->{$key} !== null) {
                self::rejectReference($data->{$key}, $key);
            }
        }
        foreach ($data->agentConfigModules as $key => $reference) {
            self::rejectReference($reference, 'agentConfigModules.' . $key);
        }
        $builtins = $data->builtinTools;
        if ($builtins instanceof \stdClass && ($builtins->web_fetch ?? null) instanceof \stdClass) {
            if (($builtins->web_fetch->model ?? null) instanceof \stdClass) {
                self::rejectReference($builtins->web_fetch->model, 'builtinTools.web_fetch.model');
            }
        }
    }

    private static function rejectReference(\stdClass $reference, string $path): never
    {
        $module = $reference->module;
        $language = $reference->language ?? null;
        if ($language === 'python' || (is_string($module) && preg_match('/\.py$/i', $module) === 1)) {
            $language = 'Python';
        } elseif ($language === 'typescript' || (is_string($module) && preg_match('/\.(?:js|jsx|mjs|cjs|ts|tsx)$/i', $module) === 1)) {
            $language = 'TypeScript';
        }
        $message = $language === null ? 'Executable module loading is not supported by the pure PHP harness layer'
            : 'Cannot load ' . $language . ' modules in the PHP runtime';
        throw new \LogicException($message . ' (' . $path . ': ' . $module . ').');
    }

    private static function mcpServers(string|\stdClass $servers, Paths $paths): string|\stdClass|null
    {
        if (is_string($servers)) {
            return $paths->resolve($servers);
        }
        if (property_exists($servers, 'mcpServers')) {
            if (!$servers->mcpServers instanceof \stdClass) {
                throw new \InvalidArgumentException('mcpServers must contain a server map.');
            }
            $servers = $servers->mcpServers;
        }
        if (get_object_vars($servers) === []) {
            return null;
        }
        foreach (get_object_vars($servers) as $server) {
            if ($server instanceof \stdClass && is_string($server->command ?? null)) {
                $server->cwd = is_string($server->cwd ?? null) ? $paths->resolve($server->cwd) : $paths->baseDir();
            }
        }

        return self::expandEnvironment($servers, $paths);
    }

    private static function expandEnvironment(mixed $value, Paths $paths): mixed
    {
        if (is_string($value)) {
            return preg_replace_callback('/\$\{(?:env:)?([A-Za-z_][A-Za-z0-9_]*)\}/', static function (array $match) use ($paths): string {
                $resolved = $paths->environment($match[1]);
                if ($resolved === null) {
                    throw new \InvalidArgumentException('Environment variable "' . $match[1] . '" is not set.');
                }
                return $resolved;
            }, $value);
        }
        if ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $key => $field) {
                $value->{$key} = self::expandEnvironment($field, $paths);
            }
        } elseif (is_array($value)) {
            foreach ($value as $key => $field) {
                $value[$key] = self::expandEnvironment($field, $paths);
            }
        }

        return $value;
    }

    private static function copy(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 128) {
            throw new \InvalidArgumentException('Harness options contain cyclic or excessively nested data.');
        }
        if ($value instanceof \stdClass) {
            return self::copyObject($value, $depth);
        }
        if (is_array($value)) {
            foreach ($value as $key => $field) {
                $value[$key] = self::copy($field, $depth + 1);
            }
        }

        return $value;
    }

    private static function copyObject(\stdClass $value, int $depth = 0): \stdClass
    {
        $result = new \stdClass();
        foreach (get_object_vars($value) as $key => $field) {
            $result->{$key} = self::copy($field, $depth + 1);
        }

        return $result;
    }
}
