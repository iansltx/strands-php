<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\IO;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\Types\BidiTextInputEvent;

final class BidiTextInput implements BidiInput
{
    /** @var list<string> */
    private array $lines;

    private int $cursor = 0;

    /** @param list<string> $lines */
    public function __construct(array $lines = [], private readonly string $role = 'user')
    {
        $this->lines = array_values($lines);
    }

    public function start(BidiAgent $agent): void
    {
    }

    public function stop(): void
    {
    }

    public function read(): ?BidiTextInputEvent
    {
        if (!array_key_exists($this->cursor, $this->lines)) {
            return null;
        }

        $line = trim($this->lines[$this->cursor]);
        ++$this->cursor;

        return new BidiTextInputEvent($line, $this->role);
    }

    public function push(string $line): void
    {
        $this->lines[] = $line;
    }
}
