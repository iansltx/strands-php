<?php

declare(strict_types=1);

namespace Strands\Decisions;

final readonly class Question
{
    public const string UNCERTAIN = 'uncertain';

    /** @var 'boolean'|non-empty-list<string> */
    public string|array $choices;

    /** @param string|array<mixed> $choices */
    public function __construct(
        public string $question,
        string|array $choices = 'boolean',
        public bool $uncertainty = true,
        public ?float $minConfidence = null,
    ) {
        if (trim($question) === '') {
            throw new \InvalidArgumentException('The question must be a non-empty string.');
        }
        if (is_string($choices) && $choices !== 'boolean') {
            throw new \InvalidArgumentException('Choices must be boolean or a list of strings.');
        }
        if (is_array($choices)) {
            if ($choices === [] || !array_is_list($choices) || !array_all($choices, static fn (mixed $choice): bool => is_string($choice) && $choice !== '')) {
                throw new \InvalidArgumentException('Choices must be a non-empty list of non-empty strings.');
            }
            if (count($choices) !== count(array_unique($choices)) || in_array(self::UNCERTAIN, $choices, true)) {
                throw new \InvalidArgumentException('Choices must be unique and cannot include the reserved value uncertain.');
            }
        }
        if ($minConfidence !== null && (!is_finite($minConfidence) || $minConfidence < 0.0 || $minConfidence > 1.0)) {
            throw new \InvalidArgumentException('The minimum confidence must be between 0 and 1.');
        }
        $this->choices = $choices;
    }

    /** @return non-empty-list<string> */
    public function answerValues(): array
    {
        $values = $this->choices === 'boolean' ? ['true', 'false'] : $this->choices;
        if ($this->uncertainty) {
            $values[] = self::UNCERTAIN;
        }

        return $values;
    }

    public function accepts(bool|string|Uncertain $answer): bool
    {
        if ($answer instanceof Uncertain) {
            return $this->uncertainty;
        }

        return $this->choices === 'boolean' ? is_bool($answer) : in_array($answer, $this->choices, true);
    }
}
