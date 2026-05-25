<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\IO;

final readonly class BidiTextIO
{
    /**
     * @param list<string> $inputLines
     * @param callable(string): void|null $writer
     */
    public function __construct(private array $inputLines = [], private mixed $writer = null)
    {
    }

    public function input(): BidiTextInput
    {
        return new BidiTextInput($this->inputLines);
    }

    public function output(): BidiTextOutput
    {
        return new BidiTextOutput($this->writer);
    }
}
