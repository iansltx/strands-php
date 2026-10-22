<?php

declare(strict_types=1);

namespace Strands\MultiAgent\Spec;

/**
 * Model-facing properties, not a complete tool schema: the caller owns name/task/required.
 *
 * @phpstan-type SchemaProperty array{type: 'string', enum?: list<string>, description: string}|array{type: 'array', items: array{type: 'string', enum: list<string>}, description: string}
 */
final readonly class AgentSpecSchema
{
    public const array AXIS_DESCRIPTIONS = [
        'agent_type' => 'Role to assign this agent.',
        'instructions' => "A system prompt defining this agent's role.",
        'tools' => 'Subset of tools to grant this agent. Fewer is safer; it cannot exceed your own. '
            . 'Omit to grant all inherited tools.',
        'model' => "Which model this agent runs on. Omit to inherit the parent's model.",
    ];

    /**
     * @param array<array-key, Preset> $presets
     * @param Fixed<mixed>|Inherit|Open|Choice<mixed>|null $instructions
     * @param Fixed<mixed>|Inherit|Open|Choice<mixed>|null $tools
     * @param Fixed<mixed>|Inherit|Open|Choice<mixed>|null $model
     */
    public function __construct(
        public array $presets = [],
        public ?string $defaultPreset = null,
        public Fixed|Inherit|Open|Choice|null $instructions = null,
        public Fixed|Inherit|Open|Choice|null $tools = null,
        public Fixed|Inherit|Open|Choice|null $model = null,
    ) {
    }

    /** @return array<string, SchemaProperty> */
    public function toSchemaProperties(): array
    {
        $presetOptions = [];
        foreach ($this->presets as $name => $preset) {
            $presetOptions[] = new Option((string) $name, description: $preset->describe());
        }
        $axes = [
            'agent_type' => $presetOptions === [] ? null : new Choice($presetOptions),
            'instructions' => $this->instructions,
            'tools' => $this->tools,
            'model' => $this->model,
        ];

        $properties = [];
        foreach ($axes as $key => $axis) {
            $description = self::AXIS_DESCRIPTIONS[$key];
            if ($key === 'agent_type' && $this->defaultPreset !== null) {
                $description .= ' Omit to use the default (' . self::quotedPresetName($this->defaultPreset) . ').';
            }
            if ($axis instanceof Open) {
                $properties[$key] = ['type' => 'string', 'description' => $description];
                continue;
            }
            if (!$axis instanceof Choice) {
                continue;
            }

            $options = $axis->normalized();
            if ($options === []) {
                throw new \InvalidArgumentException(
                    "$key=Choice([]) offers no options; use Fixed(...), or omit $key to use its default.",
                );
            }
            if ($key === 'tools' && !$axis->multiple) {
                throw new \InvalidArgumentException(
                    'tools=Choice(...) must be multiple=true; a child agent selects a subset of tools.',
                );
            }

            $values = [];
            $lines = [];
            foreach ($options as $option) {
                $values[] = $option->name;
                if ($option->description !== '') {
                    $lines[] = '- ' . $option->name . ': ' . $option->description;
                }
            }
            if ($lines !== []) {
                $description .= "\nOptions:\n" . implode("\n", $lines);
            }
            $properties[$key] = $axis->multiple
                ? ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $values], 'description' => $description]
                : ['type' => 'string', 'enum' => $values, 'description' => $description];
        }

        return $properties;
    }

    /** Match Python's repr in the model-facing default-role hint without requiring mbstring. */
    private static function quotedPresetName(string $name): string
    {
        $quote = str_contains($name, "'") && !str_contains($name, '"') ? '"' : "'";
        $escaped = str_replace(['\\', $quote], ['\\\\', '\\' . $quote], $name);
        $escaped = preg_replace_callback('/[\p{C}\p{Z}]/u', static function (array $match): string {
            $character = $match[0];
            if ($character === ' ') {
                return $character;
            }
            if (strlen($character) === 1) {
                return match ($character) {
                    "\t" => '\\t',
                    "\n" => '\\n',
                    "\r" => '\\r',
                    default => sprintf('\\x%02x', ord($character)),
                };
            }

            $encoded = json_encode($character, JSON_THROW_ON_ERROR);
            $codepoint = (int) hexdec(substr($encoded, 3, 4));
            if (strlen($encoded) === 14) {
                $codepoint = (($codepoint - 0xd800) << 10) + (int) hexdec(substr($encoded, 9, 4)) - 0xdc00 + 0x10000;
            }

            return match (true) {
                $codepoint <= 0xff => sprintf('\\x%02x', $codepoint),
                $codepoint <= 0xffff => sprintf('\\u%04x', $codepoint),
                default => sprintf('\\U%08x', $codepoint),
            };
        }, $escaped);
        if ($escaped === null) {
            throw new \InvalidArgumentException('Preset names must be valid UTF-8.');
        }

        return $quote . $escaped . $quote;
    }
}
