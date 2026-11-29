<?php

declare(strict_types=1);

namespace Strands\Experimental;

use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Models\BedrockModel;
use Strands\Models\Model;
use Strands\Support\Json;
use Strands\Tools\ToolLoader;

final class AgentConfigLoader
{
    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            '$schema' => "http://json-schema.org/draft-07/schema#",
            "title" => "Agent Configuration",
            "description" => "Configuration schema for creating agents",
            "type" => "object",
            "properties" => [
                "name" => ["type" => ["string", "null"], "default" => null],
                "model" => ["type" => ["string", "null"], "default" => null],
                "prompt" => ["type" => ["string", "null"], "default" => null],
                "tools" => [
                    "type" => "array",
                    "items" => ["type" => "string"],
                    "default" => [],
                ],
            ],
            "additionalProperties" => false,
        ];
    }

    /**
     * @param string|array<string, mixed> $config
     */
    public function load(string|array $config): AgentConfigDefinition
    {
        if (is_string($config)) {
            return AgentConfigDefinition::fromArray(
                $this->readConfigFile($config),
            );
        }

        return AgentConfigDefinition::fromArray($config);
    }

    /**
     * @param list<mixed> $tools
     * @param array<string, mixed> $overrides
     */
    public function toAgentConfig(
        AgentConfigDefinition $definition,
        Model $model,
        array $tools = [],
        array $overrides = [],
    ): AgentConfig {
        $maxIterations = $this->override($overrides, 'maxIterations', null);
        return new AgentConfig(
            model: $model,
            tools: $tools,
            systemPrompt: $this->override(
                $overrides,
                "systemPrompt",
                $definition->prompt,
            ),
            displayOutput: (bool) $this->override(
                $overrides,
                "displayOutput",
                false,
            ),
            name: (string) $this->override(
                $overrides,
                "name",
                $definition->name ?? "Strands Agent",
            ),
            id: (string) $this->override($overrides, "id", "agent"),
            description: $this->nullableStringOverride(
                $overrides,
                "description",
            ),
            maxIterations: $maxIterations === null ? null : (int) $maxIterations,
        );
    }

    /**
     * @param string|array<string, mixed> $config
     * @param Model|callable(?string): Model|null $model
     * @param callable(string): mixed|null $toolResolver
     * @param array<string, mixed> $overrides
     */
    public function createAgent(
        string|array $config,
        Model|callable|null $model = null,
        ?callable $toolResolver = null,
        array $overrides = [],
    ): Agent {
        $definition = $this->load($config);
        $resolvedModel = $this->resolveModel($definition, $model);

        return new Agent(
            $this->toAgentConfig(
                $definition,
                $resolvedModel,
                $this->resolveTools($definition, $toolResolver),
                $overrides,
            ),
        );
    }

    /** @return array<string, mixed> */
    private function readConfigFile(string $path): array
    {
        $filePath = str_starts_with($path, "file://")
            ? substr($path, 7)
            : $path;
        if (!is_file($filePath)) {
            throw new \RuntimeException(
                sprintf("Configuration file not found: %s", $filePath),
            );
        }

        $contents = file_get_contents($filePath);
        if ($contents === false) {
            throw new \RuntimeException(
                sprintf("Configuration file could not be read: %s", $filePath),
            );
        }

        return Json::decodeObject($contents);
    }

    /** @param array<string, mixed> $overrides */
    private function override(
        array $overrides,
        string $key,
        mixed $default,
    ): mixed {
        return array_key_exists($key, $overrides) ? $overrides[$key] : $default;
    }

    /** @param array<string, mixed> $overrides */
    private function nullableStringOverride(
        array $overrides,
        string $key,
    ): ?string {
        $value = $this->override($overrides, $key, null);
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new \InvalidArgumentException(
                sprintf('Override "%s" must be a string or null.', $key),
            );
        }

        return $value;
    }

    /**
     * @param Model|callable(?string): Model|null $model
     */
    private function resolveModel(
        AgentConfigDefinition $definition,
        Model|callable|null $model,
    ): Model {
        if ($model instanceof Model) {
            return $model;
        }

        if ($model === null) {
            return $definition->model === null
                ? new BedrockModel()
                : new BedrockModel($definition->model);
        }

        $resolvedModel = $model($definition->model);
        if (!$resolvedModel instanceof Model) {
            throw new \InvalidArgumentException(
                "Agent config model resolver must return a Model instance.",
            );
        }

        return $resolvedModel;
    }

    /**
     * @param callable(string): mixed|null $toolResolver
     * @return list<mixed>
     */
    private function resolveTools(
        AgentConfigDefinition $definition,
        ?callable $toolResolver,
    ): array {
        if ($definition->tools === []) {
            return [];
        }

        $tools = [];
        foreach ($definition->tools as $toolName) {
            if ($toolResolver !== null) {
                $tools[] = $toolResolver($toolName);
                continue;
            }

            foreach (ToolLoader::loadToolsFromString($toolName) as $tool) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }
}
