<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\IO;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\Types\BidiConnectionCloseEvent;
use Strands\Experimental\Bidi\Types\BidiInterruptionEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiTranscriptStreamEvent;

final class BidiTextOutput implements BidiOutput
{
    /** @var list<BidiOutputEvent> */
    private array $events = [];

    /** @var list<string> */
    private array $lines = [];

    /** @param callable(string): void|null $writer */
    public function __construct(private mixed $writer = null)
    {
        if ($this->writer !== null && !is_callable($this->writer)) {
            throw new \InvalidArgumentException('Text output writer must be callable.');
        }
    }

    public function start(BidiAgent $agent): void
    {
    }

    public function stop(): void
    {
    }

    public function write(BidiOutputEvent $event): void
    {
        $this->events[] = $event;
        $line = $this->lineFor($event);
        if ($line === null) {
            return;
        }

        $this->lines[] = $line;
        if (is_callable($this->writer)) {
            ($this->writer)($line);
        }
    }

    /** @return list<BidiOutputEvent> */
    public function events(): array
    {
        return $this->events;
    }

    /** @return list<string> */
    public function lines(): array
    {
        return $this->lines;
    }

    private function lineFor(BidiOutputEvent $event): ?string
    {
        if ($event instanceof BidiTranscriptStreamEvent) {
            return $event->isFinal ? $event->text : 'Preview: ' . $event->text;
        }

        if ($event instanceof BidiInterruptionEvent) {
            return 'interrupted';
        }

        if ($event instanceof BidiConnectionCloseEvent && $event->reason === 'user_request') {
            return 'user requested connection close using the stop tool.';
        }

        return null;
    }
}
