<?php

declare(strict_types=1);

namespace Strands\MultiAgent\Spec;

/**
 * A model selection from developer-supplied names, optionally allowing multiple picks.
 *
 * @template-covariant TValue = mixed
 */
final readonly class Choice
{
    /** @param list<string|Option<TValue>> $options */
    public function __construct(
        public array $options,
        public bool $multiple = false,
    ) {
    }

    /** @return list<Option<TValue|string>> */
    public function normalized(): array
    {
        $options = [];
        foreach ($this->options as $entry) {
            if ($entry instanceof Option) {
                $options[] = $entry->value === UnsetValue::Value
                    ? new Option($entry->name, $entry->name, $entry->description)
                    : $entry;
            } else {
                $name = (string) $entry;
                $options[] = new Option($name, $name);
            }
        }

        return $options;
    }

    /** @return TValue|string */
    public function valueFor(string $name): mixed
    {
        foreach ($this->normalized() as $option) {
            if ($option->name === $name) {
                return $option->value === UnsetValue::Value ? $option->name : $option->value;
            }
        }

        return $name;
    }
}
