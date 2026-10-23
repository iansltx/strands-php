<?php

/**
 * Derived from harness-py/config.py and harness-ts/config.ts at 823eabffa (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Harness\Internal;

use Strands\Harness\ConfigValidationException;
use Strands\Harness\Defaults;

/** @internal Explicit portable harness schema; never imports code or creates runtime objects. */
final class ConfigValidator
{
    /** @var list<string> */
    private array $issues = [];

    public function normalize(mixed $value): \stdClass
    {
        $defaults = get_object_vars(Defaults::config());
        $input = get_object_vars($this->object($value, 'agent config'));
        $unknown = array_diff(array_keys($input), array_keys($defaults));
        if ($unknown !== []) {
            sort($unknown, SORT_STRING);
            trigger_error('Ignoring unknown agent config keys: ' . implode(', ', $unknown) . '.', E_USER_WARNING);
        }
        $fields = array_replace($defaults, array_intersect_key($input, $defaults));
        $result = new \stdClass();
        foreach ($fields as $key => $field) {
            $key = (string) $key;

            $result->{$key} = match ($key) {
                'name', 'model' => $this->text($field, $key),
                'description', 'instructions' => $this->text($field, $key, false),
                'effort' => $this->oneOf($field, $key, Defaults::EFFORT_LEVELS),
                'caching' => $this->boolean($field, $key),
                'modelModule' => $field === null ? null : $this->reference($field, $key, 'model'),
                'sandbox' => $field === null ? null : $this->reference($field, $key, 'sandbox'),
                'tools' => $this->references($field, $key, 'tool'),
                'subagents' => $this->references($field, $key, 'subagent'),
                'plugins' => $this->references($field, $key, 'plugin'),
                'memoryStores' => $this->references($field, $key, 'memory-store'),
                'interventionModules' => $this->references($field, $key, 'intervention'),
                'agentConfigModules' => $this->referenceRecord($field, $key),
                'builtinTools' => $this->builtinTools($field),
                'builtinPlugins' => $this->strings($field, $key, true, Defaults::BUILTIN_PLUGIN_NAMES),
                'contextManager' => $this->contextManager($field),
                'session' => $this->directoryOption($field, $key, ['id', 'dir']),
                'memory' => $this->directoryOption($field, $key, ['dir']),
                'skills' => is_bool($field) ? $field : (is_string($field)
                    ? $this->text($field, $key) : $this->strings($field, $key, true)),
                'interventions' => $field === null ? null : (is_string($field)
                    ? $this->text($field, $key) : $this->strings($field, $key)),
                'mcpServers' => is_string($field) ? $this->text($field, $key) : $this->jsonObject($field, $key),
                'agentConfig' => $this->jsonObject($field, $key),
                'dependencies' => $this->dependencies($field),
                default => throw new \LogicException('Unimplemented portable config field: ' . $key),
            };
        }
        if ($this->issues !== []) {
            throw new ConfigValidationException($this->issues);
        }

        return $result;
    }

    /** @param list<string>|null $allowed */
    private function object(mixed $value, string $path, ?array $allowed = null): \stdClass
    {
        if (is_array($value) && !array_is_list($value)) {
            $value = (object) $value;
        }
        if (!$value instanceof \stdClass) {
            $this->issue($path, 'must be an object (use stdClass for an empty object).');
            return new \stdClass();
        }
        if ($allowed !== null) {
            $unknown = array_diff(array_keys(get_object_vars($value)), $allowed);
            if ($unknown !== []) {
                sort($unknown);
                $this->issue($path, 'has unknown keys: ' . implode(', ', $unknown) . '. Allowed: '
                    . implode(', ', $allowed) . '.');
            }
        }

        return $value;
    }

    private function text(mixed $value, string $path, bool $nonBlank = true): string
    {
        if (!is_string($value) || ($nonBlank && preg_match('/(*UCP)\S/u', $value) !== 1)) {
            $this->issue($path, $nonBlank ? 'must be a non-empty string.' : 'must be a string.');
            return '';
        }

        return $value;
    }

    private function boolean(mixed $value, string $path): bool
    {
        if (!is_bool($value)) {
            $this->issue($path, 'must be a boolean.');
            return false;
        }

        return $value;
    }

    /** @param list<string> $allowed */
    private function oneOf(mixed $value, string $path, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $this->issue($path, 'must be one of: ' . implode(', ', $allowed) . '.');
            return '';
        }

        return $value;
    }

    /**
     * @param list<string>|null $allowed
     * @return list<string>
     */
    private function strings(mixed $value, string $path, bool $unique = false, ?array $allowed = null): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->issue($path, 'must be an array of non-empty strings.');
            return [];
        }
        $result = [];
        foreach ($value as $index => $entry) {
            $result[] = $allowed === null ? $this->text($entry, $path . '[' . $index . ']')
                : $this->oneOf($entry, $path . '[' . $index . ']', $allowed);
        }
        if ($unique && count(array_unique($result)) !== count($result)) {
            $this->issue($path, 'must not contain duplicates.');
        }

        return $result;
    }

    private function reference(mixed $value, string $path, string $kind): \stdClass
    {
        $input = $this->object($value, $path);
        $result = (object) ['kind' => $kind, 'module' => $this->text($input->module ?? null, $path . '.module')];
        if (property_exists($input, 'kind') && $input->kind !== $kind) {
            $this->issue($path . '.kind', 'must be ' . json_encode($kind) . '.');
        }
        foreach (get_object_vars($input) as $key => $field) {
            if ($key === 'kind' || $key === 'module') {
                continue;
            }
            $result->{$key} = match ($key) {
                'export', 'dependency' => $this->text($field, $path . '.' . $key),
                'language' => $this->oneOf($field, $path . '.' . $key, Defaults::MODULE_LANGUAGES),
                'files' => $this->strings($field, $path . '.' . $key),
                default => $this->jsonValue($field, $path . '.' . $key),
            };
        }

        return $result;
    }

    /** @return list<\stdClass> */
    private function references(mixed $value, string $path, string $kind): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->issue($path, 'must be an array of ' . $kind . ' module references.');
            return [];
        }
        $result = [];
        foreach ($value as $index => $reference) {
            $result[] = $this->reference($reference, $path . '[' . $index . ']', $kind);
        }

        return $result;
    }

    private function referenceRecord(mixed $value, string $path): \stdClass
    {
        $result = new \stdClass();
        foreach (get_object_vars($this->object($value, $path)) as $key => $reference) {
            $this->text((string) $key, $path . ' key');
            $result->{$key} = $this->reference($reference, $path . '.' . $key, 'agent-config');
        }

        return $result;
    }

    /** @return list<string>|\stdClass */
    private function builtinTools(mixed $value): array|\stdClass
    {
        if (is_array($value) && array_is_list($value)) {
            return $this->strings($value, 'builtinTools', true, Defaults::BUILTIN_TOOL_NAMES);
        }
        $result = new \stdClass();
        foreach (get_object_vars($this->object($value, 'builtinTools', ['*', ...Defaults::BUILTIN_TOOL_NAMES])) as $name => $setting) {
            $path = 'builtinTools.' . $name;
            if ($name === '*' || is_bool($setting)) {
                $result->{$name} = $this->boolean($setting, $path);
            } elseif ($name === 'web_search') {
                if ($setting !== 'exa') {
                    $this->issue($path, "must be a boolean or 'exa'.");
                }
                $result->{$name} = $setting;
            } elseif (array_key_exists($name, Defaults::BUILTIN_TOOL_CONFIG_KEYS)) {
                $result->{$name} = $this->toolConfig($setting, $name, $path);
            } elseif (in_array($name, Defaults::BUILTIN_TOOL_NAMES, true)) {
                $this->issue($path, 'takes no config; pass true or false.');
            }
        }

        return $result;
    }

    private function toolConfig(mixed $value, string $name, string $path): \stdClass
    {
        $result = new \stdClass();
        foreach (get_object_vars($this->object($value, $path, Defaults::BUILTIN_TOOL_CONFIG_KEYS[$name])) as $key => $field) {
            $fieldPath = $path . '.' . $key;
            $result->{$key} = match ($key) {
                'media' => $this->boolean($field, $fieldPath),
                'description' => $this->text($field, $fieldPath),
                'transport' => $this->oneOf($field, $fieldPath, ['curl', 'direct']),
                'model' => is_string($field) ? $this->text($field, $fieldPath)
                    : $this->reference($field, $fieldPath, 'model'),
                'allowedTools' => $field === null ? null : $this->strings($field, $fieldPath),
                'timeout' => $this->timeout($field, $fieldPath),
                'maxDepth' => $this->depth($field, $fieldPath),
                default => null,
            };
        }

        return $result;
    }

    private function timeout(mixed $value, string $path): int|float|null
    {
        if ($value === null || ((is_int($value) || is_float($value)) && is_finite((float) $value) && $value > 0)) {
            return $value;
        }
        $this->issue($path, 'must be a positive number or null.');
        return null;
    }

    private function depth(mixed $value, string $path): int
    {
        if (!is_int($value) || $value < 0) {
            $this->issue($path, 'must be a non-negative integer.');
            return 0;
        }

        return $value;
    }

    private function contextManager(mixed $value): string|false|\stdClass
    {
        if ($value === false) {
            return false;
        }
        if ($value instanceof \stdClass || (is_array($value) && !array_is_list($value))) {
            // Python's portable schema accepts a custom JSON context pipeline; TS only accepts presets.
            return $this->jsonObject($value, 'contextManager');
        }
        $strategy = $this->oneOf($value, 'contextManager', ['auto', 'agentic', 'off']);

        return $strategy === 'off' ? false : $strategy;
    }

    /** @param list<string> $keys */
    private function directoryOption(mixed $value, string $path, array $keys): bool|\stdClass
    {
        if (is_bool($value)) {
            return $value;
        }
        $result = new \stdClass();
        foreach (get_object_vars($this->object($value, $path, $keys)) as $key => $field) {
            $result->{$key} = $this->text($field, $path . '.' . $key);
        }

        return $result;
    }

    private function dependencies(mixed $value): \stdClass
    {
        $input = $this->object($value, 'dependencies', ['typescript', 'python']);
        $typescript = $this->object($input->typescript ?? new \stdClass(), 'dependencies.typescript');
        if (property_exists($input, 'typescript') && $input->typescript === null) {
            $this->issue('dependencies.typescript', 'must be an object.');
        }
        $packages = new \stdClass();
        foreach (get_object_vars($typescript) as $key => $version) {
            $this->text((string) $key, 'dependencies.typescript key');
            $packages->{$key} = $this->text($version, 'dependencies.typescript.' . $key);
        }
        $python = property_exists($input, 'python') ? $input->python : [];
        $requirements = $this->strings($python, 'dependencies.python', true);
        foreach ($requirements as $index => $requirement) {
            if (str_contains($requirement, "\n") || str_contains($requirement, "\r")) {
                $this->issue('dependencies.python[' . $index . ']', 'must not contain line breaks.');
            }
        }

        return (object) ['typescript' => $packages, 'python' => $requirements];
    }

    private function jsonObject(mixed $value, string $path, int $depth = 0): \stdClass
    {
        $result = new \stdClass();
        foreach (get_object_vars($this->object($value, $path)) as $key => $field) {
            $result->{$key} = $this->jsonValue($field, $path . '.' . $key, $depth + 1);
        }

        return $result;
    }

    private function jsonValue(mixed $value, string $path, int $depth = 0): mixed
    {
        if ($depth > 128) {
            $this->issue($path, 'exceeds the JSON nesting limit (or contains a cycle).');
            return null;
        }
        if ($value === null || is_string($value) || is_bool($value) || is_int($value)) {
            return $value;
        }
        if (is_float($value) && is_finite($value)) {
            return $value;
        }
        if ($value instanceof \stdClass || (is_array($value) && !array_is_list($value))) {
            return $this->jsonObject($value, $path, $depth);
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $index => $field) {
                $result[] = $this->jsonValue($field, $path . '[' . $index . ']', $depth + 1);
            }
            return $result;
        }
        $this->issue($path, 'must contain only finite JSON-compatible values.');
        return null;
    }

    private function issue(string $path, string $message): void
    {
        $this->issues[] = $path . ' ' . $message;
    }
}
