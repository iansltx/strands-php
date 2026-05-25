<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Support\Json;

final class Steering
{
    /** @var list<SteeringRule> */
    private array $rules;

    /** @var array<string, mixed> */
    private array $context;

    /**
     * @param list<SteeringRule> $rules
     * @param array<string, mixed> $context
     */
    public function __construct(
        array $rules = [],
        array $context = [],
        private readonly string $title = 'Steering guidance',
    ) {
        if ($this->title === '') {
            throw new \InvalidArgumentException('Steering title cannot be empty.');
        }

        foreach ($rules as $rule) {
            if (!$rule instanceof SteeringRule) {
                throw new \InvalidArgumentException(
                    'Steering rules must be SteeringRule instances.',
                );
            }
        }

        $this->rules = array_values($rules);
        $this->context = $context;
    }

    public function addRule(SteeringRule $rule): void
    {
        $this->rules[] = $rule;
    }

    public function setContext(string $name, mixed $value): void
    {
        if ($name === '') {
            throw new \InvalidArgumentException(
                'Steering context names cannot be empty.',
            );
        }

        $this->context[$name] = $value;
    }

    /** @return list<SteeringRule> */
    public function rules(): array
    {
        return $this->rules;
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return $this->context;
    }

    public function guidance(): string
    {
        $sections = [$this->title];

        if ($this->rules !== []) {
            $sections[] = implode(
                "\n",
                array_map(
                    static fn(SteeringRule $rule): string => $rule->render(),
                    $this->rules,
                ),
            );
        }

        if ($this->context !== []) {
            $lines = ['Context:'];
            foreach ($this->context as $name => $value) {
                $lines[] = sprintf('- %s: %s', $name, Json::stringify($value));
            }
            $sections[] = implode("\n", $lines);
        }

        return implode("\n\n", $sections);
    }

    public function systemPrompt(?string $basePrompt = null): string
    {
        $sections = [];
        if ($basePrompt !== null && trim($basePrompt) !== '') {
            $sections[] = trim($basePrompt);
        }
        $sections[] = $this->guidance();

        return implode("\n\n", $sections);
    }
}
