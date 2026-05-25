<?php

declare(strict_types=1);

namespace Strands\Tools;

use Strands\Agent\Agent;
use Strands\Agent\AgentBase;
use Strands\Agent\InvokeOptions;

final class ToolRegistry
{
    /** @var array<string, Tool> */
    private array $tools = [];

    /** @var array<string, Tool> */
    private array $dynamicTools = [];

    /** @var list<object> */
    private array $providers = [];

    /** @var array<int, list<string>> */
    private array $providerToolNames = [];

    /** @var array<string, string> */
    private array $toolFilePaths = [];

    private string $registryId;

    /** @param iterable<mixed> $tools */
    public function __construct(iterable $tools = [])
    {
        $this->registryId = str_replace(
            ".",
            "",
            uniqid("tool-registry-", true),
        );
        foreach ($tools as $tool) {
            $this->add($tool);
        }
    }

    public function registryId(): string
    {
        return $this->registryId;
    }

    public function add(mixed $tool): void
    {
        $this->addAndCollectNames($tool);
    }

    public function registerTool(
        Tool $tool,
        bool $dynamic = false,
        ?string $sourcePath = null,
    ): void {
        $this->tools[$tool->name()] = $tool;

        if ($dynamic) {
            $this->dynamicTools[$tool->name()] = $tool;
        } else {
            unset($this->dynamicTools[$tool->name()]);
        }

        if ($sourcePath !== null) {
            $resolvedPath = realpath($sourcePath) ?: $sourcePath;
            $this->toolFilePaths[$tool->name()] = $resolvedPath;
        }
    }

    public function registerDynamicTool(
        Tool $tool,
        ?string $sourcePath = null,
    ): void {
        if (isset($this->tools[$tool->name()])) {
            throw new \InvalidArgumentException(
                sprintf("Tool '%s' already exists.", $tool->name()),
            );
        }

        $this->registerTool($tool, true, $sourcePath);
    }

    public function replace(Tool $newTool): void
    {
        $toolName = $newTool->name();
        if (!isset($this->tools[$toolName])) {
            throw new \InvalidArgumentException(
                sprintf(
                    "Cannot replace tool '%s' - tool does not exist.",
                    $toolName,
                ),
            );
        }

        $wasDynamic = isset($this->dynamicTools[$toolName]);
        $sourcePath = $this->toolFilePaths[$toolName] ?? null;
        $this->registerTool($newTool, $wasDynamic, $sourcePath);
    }

    public function remove(string $name): void
    {
        unset(
            $this->tools[$name],
            $this->dynamicTools[$name],
            $this->toolFilePaths[$name],
        );
    }

    public function get(string $name): ?Tool
    {
        if (isset($this->tools[$name])) {
            return $this->tools[$name];
        }

        foreach ($this->tools as $toolName => $tool) {
            if (strcasecmp($toolName, $name) === 0) {
                return $tool;
            }
        }

        return null;
    }

    /** @return list<Tool> */
    public function all(): array
    {
        return array_values($this->tools);
    }

    /** @return array<string, Tool> */
    public function dynamicTools(): array
    {
        return $this->dynamicTools;
    }

    public function addProvider(object $provider): void
    {
        if (!$this->isToolProvider($provider)) {
            throw new \InvalidArgumentException(
                "Tool providers must implement ToolProvider or expose a tools() or loadTools() method.",
            );
        }

        $this->providers[] = $provider;
        $this->addProviderConsumer($provider);

        $providerId = spl_object_id($provider);
        $toolNames = [];
        foreach ($this->providerTools($provider) as $providedTool) {
            foreach ($this->addAndCollectNames($providedTool) as $toolName) {
                $toolNames[] = $toolName;
            }
        }

        $this->providerToolNames[$providerId] = array_values(
            array_unique($toolNames),
        );
    }

    public function removeProvider(
        object $provider,
        bool $removeTools = true,
    ): void {
        $providerId = spl_object_id($provider);
        $this->providers = array_values(
            array_filter(
                $this->providers,
                static fn(
                    object $registeredProvider,
                ): bool => $registeredProvider !== $provider,
            ),
        );

        if ($removeTools) {
            foreach ($this->providerToolNames[$providerId] ?? [] as $toolName) {
                $this->remove($toolName);
            }
        }
        unset($this->providerToolNames[$providerId]);

        $this->removeProviderConsumer($provider);
    }

    public function cleanup(): void
    {
        $exceptions = [];
        foreach ($this->providers as $provider) {
            try {
                $this->removeProviderConsumer($provider);
            } catch (\Throwable $exception) {
                $exceptions[] = $exception;
            }
        }

        $this->providers = [];
        $this->providerToolNames = [];

        if ($exceptions !== []) {
            throw $exceptions[0];
        }
    }

    /** @return list<object> */
    public function providers(): array
    {
        return $this->providers;
    }

    /** @return list<ToolSpec> */
    public function specs(): array
    {
        return array_map(
            static fn(Tool $tool): ToolSpec => $tool->spec(),
            $this->all(),
        );
    }

    /** @return list<ToolSpec> */
    public function getAllToolSpecs(): array
    {
        return $this->specs();
    }

    /**
     * @param ToolSpec|array<string, mixed> $toolSpec
     * @return array<string, mixed>
     */
    public function validateToolSpec(ToolSpec|array $toolSpec): array
    {
        return SchemaValidator::validateToolSpec($toolSpec);
    }

    /** @return array<string, array<string, mixed>> */
    public function getAllToolsConfig(): array
    {
        $toolConfig = [];
        foreach ($this->tools as $toolName => $tool) {
            $toolConfig[$toolName] = SchemaValidator::validateToolSpec(
                $tool->spec(),
            );
        }

        foreach ($this->dynamicTools as $toolName => $tool) {
            if (!isset($toolConfig[$toolName])) {
                $toolConfig[$toolName] = SchemaValidator::validateToolSpec(
                    $tool->spec(),
                );
            }
        }

        return $toolConfig;
    }

    public function loadToolFromFilepath(
        string $toolName,
        string $toolPath,
    ): void {
        $tools = ToolLoader::loadToolsFromFilePath($toolPath, $toolName);
        foreach ($tools as $tool) {
            $this->registerTool($tool, true, $toolPath);
        }
    }

    public function reloadTool(string $toolName, ?string $toolPath = null): void
    {
        $resolvedPath = $toolPath ?? ($this->toolFilePaths[$toolName] ?? null);
        if ($resolvedPath === null) {
            $discoveredTools = $this->discoverToolFiles();
            $resolvedPath = $discoveredTools[$toolName] ?? null;
        }

        if ($resolvedPath === null) {
            throw new \RuntimeException(
                sprintf("No tool file found for: %s", $toolName),
            );
        }

        $loadedTools = ToolLoader::loadToolsFromFilePath($resolvedPath);
        foreach ($loadedTools as $tool) {
            $this->registerTool($tool, true, $resolvedPath);
        }
    }

    /**
     * Discover and optionally load PHP tools from the current working directory's tools/ directory.
     *
     * @param list<string>|null $directories
     * @return list<string> Loaded tool names.
     */
    public function initializeTools(
        bool $loadToolsFromDirectory = false,
        ?array $directories = null,
    ): array {
        if (!$loadToolsFromDirectory) {
            return [];
        }

        $loadedToolNames = [];
        foreach ($this->discoverToolFiles($directories) as $toolPath) {
            foreach (ToolLoader::loadToolsFromFilePath($toolPath) as $tool) {
                $this->registerTool($tool, true, $toolPath);
                $loadedToolNames[] = $tool->name();
            }
        }

        return array_values(array_unique($loadedToolNames));
    }

    /** @return list<string> */
    public function getToolDirectories(?string $workingDirectory = null): array
    {
        $cwd = $workingDirectory ?? getcwd();
        if ($cwd === false) {
            return [];
        }

        $toolsDirectory = $cwd . DIRECTORY_SEPARATOR . "tools";
        $realPath = realpath($toolsDirectory);
        if ($realPath === false || !is_dir($realPath)) {
            return [];
        }

        return [$realPath];
    }

    /** @return list<string> */
    public function getToolsDirs(): array
    {
        return $this->getToolDirectories();
    }

    /**
     * @param list<string>|null $directories
     * @return array<string, string>
     */
    public function discoverToolFiles(?array $directories = null): array
    {
        $toolFiles = [];
        foreach ($directories ?? $this->getToolDirectories() as $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            $paths =
                glob(
                    rtrim($directory, DIRECTORY_SEPARATOR) .
                        DIRECTORY_SEPARATOR .
                        "*.php",
                ) ?:
                [];
            foreach ($paths as $path) {
                if (!is_file($path) || str_starts_with(basename($path), "__")) {
                    continue;
                }

                $toolName = pathinfo($path, PATHINFO_FILENAME);
                if ($toolName === "") {
                    continue;
                }

                $toolFiles[$toolName] = realpath($path) ?: $path;
            }
        }

        ksort($toolFiles);

        return $toolFiles;
    }

    /** @return array<string, string> */
    public function discoverToolModules(): array
    {
        return $this->discoverToolFiles();
    }

    /** @return list<string> */
    private function addAndCollectNames(mixed $tool): array
    {
        if (is_iterable($tool) && !is_callable($tool)) {
            $toolNames = [];
            foreach ($tool as $nestedTool) {
                foreach ($this->addAndCollectNames($nestedTool) as $toolName) {
                    $toolNames[] = $toolName;
                }
            }

            return $toolNames;
        }

        if (is_string($tool) && !is_callable($tool)) {
            $toolNames = [];
            $sourcePath = $this->sourcePathForToolString($tool);
            foreach (ToolLoader::loadToolsFromString($tool) as $loadedTool) {
                $this->registerTool($loadedTool, true, $sourcePath);
                $toolNames[] = $loadedTool->name();
            }

            return $toolNames;
        }

        if ($this->isToolProvider($tool)) {
            $this->addProvider($tool);

            return $this->providerToolNames[spl_object_id($tool)] ?? [];
        }

        $normalizedTool = $this->normalize($tool);
        $this->registerTool($normalizedTool);

        return [$normalizedTool->name()];
    }

    private function sourcePathForToolString(string $toolString): ?string
    {
        $path = ToolLoader::expandPath($toolString);
        if (is_file($path)) {
            return ToolLoader::resolveFilePath($path);
        }

        if (
            str_contains($toolString, ":") &&
            !str_contains($toolString, "::")
        ) {
            [$source] = explode(":", $toolString, 2);
            $sourcePath = ToolLoader::expandPath($source);
            if (is_file($sourcePath)) {
                return ToolLoader::resolveFilePath($sourcePath);
            }
        }

        return null;
    }

    private function normalize(mixed $tool): Tool
    {
        if ($tool instanceof Tool) {
            return $tool;
        }

        if ($tool instanceof Agent) {
            return $tool->asTool();
        }

        if ($tool instanceof AgentBase) {
            return $this->agentTool($tool);
        }

        if (is_callable($tool)) {
            return FunctionTool::fromCallable($tool);
        }

        throw new \InvalidArgumentException(
            "ToolRegistry entries must be Tool instances, agent-like executors, ToolProviders, callables, loadable strings, provider-like objects, or nested iterables of those values.",
        );
    }

    private function isToolProvider(mixed $tool): bool
    {
        return is_object($tool) &&
            !$tool instanceof Tool &&
            !$tool instanceof AgentBase &&
            !is_callable($tool) &&
            (is_callable([$tool, "loadTools"]) ||
                is_callable([$tool, "tools"]));
    }

    private function agentTool(AgentBase $agent): Tool
    {
        $toolName = strtolower(
            (string) preg_replace("/[^a-zA-Z0-9_-]+/", "_", $agent->name()),
        );
        $toolName = trim($toolName, "_");
        if ($toolName === "") {
            $toolName = "agent";
        }

        return new FunctionTool(
            name: $toolName,
            description: $agent->description() ??
                "Invoke the child Strands agent.",
            inputSchema: [
                "type" => "object",
                "required" => ["input"],
                "properties" => ["input" => ["type" => "string"]],
            ],
            handler: static function (
                array $input,
                ToolContext $context
            ) use (
                $agent,
            ): string {
                $result = $agent->invoke(
                    (string) $input["input"],
                    new InvokeOptions(
                        invocationState: $context->invocationState->all(),
                    ),
                );
                $context->invocationState->replace($result->invocationState);

                return $result->text();
            },
        );
    }

    /** @return iterable<mixed> */
    private function providerTools(object $provider): iterable
    {
        if ($provider instanceof ToolProviderLifecycle) {
            return $provider->loadTools();
        }

        $loadToolsCallable = [$provider, "loadTools"];
        if (is_callable($loadToolsCallable)) {
            $tools = \Closure::fromCallable($loadToolsCallable)();
            if (!is_iterable($tools)) {
                throw new \InvalidArgumentException(
                    "Tool providers must return an iterable from loadTools().",
                );
            }

            return $tools;
        }

        if ($provider instanceof ToolProvider) {
            return $provider->tools();
        }

        $toolsCallable = [$provider, "tools"];
        if (!is_callable($toolsCallable)) {
            throw new \InvalidArgumentException(
                "Tool providers must expose a callable tools() or loadTools() method.",
            );
        }

        $tools = \Closure::fromCallable($toolsCallable)();
        if (!is_iterable($tools)) {
            throw new \InvalidArgumentException(
                "Tool providers must return an iterable from tools().",
            );
        }

        return $tools;
    }

    private function addProviderConsumer(object $provider): void
    {
        $callable = [$provider, "addConsumer"];
        if (is_callable($callable)) {
            \Closure::fromCallable($callable)($this->registryId);
        }
    }

    private function removeProviderConsumer(object $provider): void
    {
        $callable = [$provider, "removeConsumer"];
        if (is_callable($callable)) {
            \Closure::fromCallable($callable)($this->registryId);
        }
    }
}
