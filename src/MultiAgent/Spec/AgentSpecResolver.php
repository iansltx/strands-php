<?php

declare(strict_types=1);

namespace Strands\MultiAgent\Spec;

/**
 * Pure authority-axis resolution; it does not inspect or create a parent/child Agent.
 *
 * @phpstan-import-type SchemaProperty from AgentSpecSchema
 */
final readonly class AgentSpecResolver
{
    /** @var Choice<mixed>|Fixed<mixed>|Inherit */
    public Choice|Fixed|Inherit $tools;

    /** @var Inherit|Choice<mixed>|Fixed<mixed> */
    public Inherit|Choice|Fixed $model;

    /**
     * @param Open|Choice<mixed>|Fixed<mixed> $instructions
     * @param array<array-key, Preset> $presets
     * @param Choice<mixed>|Fixed<mixed>|Inherit|null $tools
     * @param Inherit|Choice<mixed>|Fixed<mixed>|null $model
     */
    public function __construct(
        public Open|Choice|Fixed $instructions,
        public array $presets = [],
        public ?string $defaultPreset = null,
        Choice|Fixed|Inherit|null $tools = null,
        Inherit|Choice|Fixed|null $model = null,
    ) {
        $this->tools = $tools ?? new Inherit();
        $this->model = $model ?? new Inherit();
    }

    /** @return array<string, SchemaProperty> */
    public function toSchemaProperties(): array
    {
        return new AgentSpecSchema(
            presets: $this->presets,
            defaultPreset: $this->defaultPreset,
            instructions: $this->instructions,
            tools: $this->tools,
            model: $this->model,
        )->toSchemaProperties();
    }

    /**
     * Resolve untrusted model arguments in order. Missing and explicit null are distinct.
     *
     * @return list<AgentSpec<mixed, mixed, mixed>>
     */
    public function resolve(mixed $modelInputs): array
    {
        if (!is_array($modelInputs) || !array_is_list($modelInputs)) {
            throw new \InvalidArgumentException('agents must be a list, got ' . get_debug_type($modelInputs));
        }

        $seenNames = [];
        $specs = [];
        foreach ($modelInputs as $index => $input) {
            if ($input instanceof \stdClass) {
                $input = get_object_vars($input);
            } elseif (!is_array($input) || ($input !== [] && array_is_list($input))) {
                throw new \InvalidArgumentException("Agent at index $index must be an object or associative array");
            }

            $rawName = $input['name'] ?? null;
            $name = is_string($rawName) ? preg_replace('/^[\s\x1c-\x1f]+|[\s\x1c-\x1f]+$/u', '', $rawName) : null;
            if ($name === null || $name === '') {
                throw new \InvalidArgumentException("Agent at index $index must have a non-empty 'name' string");
            }
            if (isset($seenNames[$name])) {
                throw new \InvalidArgumentException("Duplicate agent name '$name' at index $index");
            }
            $seenNames[$name] = true;

            $requestedType = $input['agent_type'] ?? null;
            $knownPreset = is_string($requestedType) && array_key_exists($requestedType, $this->presets);
            if ($requestedType !== null && !$knownPreset) {
                $valid = array_map(strval(...), array_keys($this->presets));
                sort($valid, SORT_STRING);
                throw new \InvalidArgumentException(
                    'Unknown agent_type ' . var_export($requestedType, true)
                    . '; valid values: ' . implode(', ', $valid) . '.',
                );
            }
            $adHocInstructions = ($this->instructions instanceof Open || $this->instructions instanceof Choice)
                && array_key_exists('instructions', $input);
            $agentType = $knownPreset ? $requestedType : ($adHocInstructions ? null : $this->defaultPreset);
            // Unlike PHP truthiness, both upstream languages consider the name "0" non-empty.
            $preset = $agentType !== null && $agentType !== '' ? ($this->presets[$agentType] ?? null) : null;

            $instructions = $this->resolveScalar(
                self::supplied($input, 'instructions'),
                $this->instructions,
                $preset?->instructions,
            );
            $model = $this->resolveScalar(self::supplied($input, 'model'), $this->model, $preset?->model);

            $specs[] = new AgentSpec(
                name: $name,
                agentType: $agentType,
                instructions: $instructions,
                tools: $this->resolveList(self::supplied($input, 'tools'), $preset?->tools),
                model: $model,
            );
        }

        return $specs;
    }

    /** @param array<array-key, mixed> $input */
    private static function supplied(array $input, string $key): mixed
    {
        return array_key_exists($key, $input) ? $input[$key] : UnsetValue::Value;
    }

    /** @param Open|Choice<mixed>|Fixed<mixed>|Inherit $axis */
    private function resolveScalar(mixed $value, Open|Choice|Fixed|Inherit $axis, mixed $preset = null): mixed
    {
        if ($value !== UnsetValue::Value) {
            if ($axis instanceof Open) {
                return $value;
            }
            if ($axis instanceof Choice && is_string($value)) {
                foreach ($axis->normalized() as $option) {
                    if ($option->name === $value) {
                        return $option->value;
                    }
                }
            }
        }
        if ($preset !== null) {
            return $preset;
        }

        return $axis instanceof Fixed ? $axis->value : null;
    }

    /**
     * @param list<string>|null $preset
     * @return list<mixed>|null
     */
    private function resolveList(mixed $value, ?array $preset): ?array
    {
        $axis = $this->tools;
        $allowed = $axis instanceof Choice
            ? array_map(static fn(Option $option): string => $option->name, $axis->normalized())
            : null;

        if ($value !== UnsetValue::Value && $axis instanceof Choice && $allowed !== null) {
            $requested = is_string($value) ? [$value] : (is_array($value) && array_is_list($value) ? $value : []);
            $resolved = [];
            foreach ($requested as $name) {
                if (is_string($name) && in_array($name, $allowed, true)) {
                    $resolved[] = $axis->valueFor($name);
                }
            }
            return $resolved;
        }
        if ($preset !== null) {
            if ($axis instanceof Choice && $allowed !== null) {
                $allowedValues = array_map($axis->valueFor(...), $allowed);
                return array_values(array_filter(
                    $preset,
                    static fn(string $name): bool => in_array($name, $allowedValues, true),
                ));
            }
            return $preset;
        }
        if ($axis instanceof Choice && $axis->multiple && $allowed !== null) {
            return array_map($axis->valueFor(...), $allowed);
        }
        if ($axis instanceof Fixed && $axis->value !== null) {
            if (is_array($axis->value)) {
                return array_is_list($axis->value) ? $axis->value : array_keys($axis->value);
            }
            if ($axis->value instanceof \Traversable) {
                return array_values(iterator_to_array($axis->value));
            }
            if (is_string($axis->value)) {
                $characters = preg_split('//u', $axis->value, -1, PREG_SPLIT_NO_EMPTY);
                if ($characters !== false) {
                    return $characters;
                }
            }
            throw new \TypeError('Fixed tools must be iterable or null.');
        }

        return null;
    }
}
