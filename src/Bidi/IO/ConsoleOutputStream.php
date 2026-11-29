<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\Cancellation;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Types\BidiConnectionRestartEvent;
use Strands\Bidi\Types\BidiConnectionStopEvent;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiReasoningDeltaEvent;
use Strands\Bidi\Types\BidiReasoningStartEvent;
use Strands\Bidi\Types\BidiReasoningStopEvent;
use Strands\Bidi\Types\BidiTextDeltaEvent;
use Strands\Bidi\Types\BidiTextStartEvent;
use Strands\Bidi\Types\BidiTextStopEvent;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Bidi\Types\BidiTranscriptDeltaEvent;
use Strands\Bidi\Types\BidiTranscriptStartEvent;
use Strands\Bidi\Types\BidiTranscriptStopEvent;
use Strands\Messages\ToolUseBlock;

/** @internal Projects the typed Bidi output events onto the shared terminal display. */
final class ConsoleOutputStream implements OutputStream
{
    private bool $started = false;

    public function __construct(private readonly ConsoleDisplay $display, private readonly ConsoleIOConfig $config)
    {
    }

    public function start(BidiAgent $agent): void
    {
        if ($this->started) {
            throw new \LogicException('Console output is already running.');
        }
        $this->started = true;
        $this->display->start();
    }

    public function write(BidiOutputEvent $event, Cancellation $cancellation): void
    {
        if (!$this->started) {
            throw new \LogicException('Start console output before writing.');
        }
        $cancellation->throwIfRequested();
        if ($event instanceof BidiTextStartEvent && $this->config->showText) {
            $this->display->startBlock($event->contentId, 'Assistant');
        } elseif ($event instanceof BidiReasoningStartEvent && $this->config->showReasoning) {
            $this->display->startBlock($event->contentId, 'Reasoning');
        } elseif ($event instanceof BidiTranscriptStartEvent && $this->config->showTranscript) {
            $this->display->startBlock($event->contentId, $event->role === 'user' ? 'You' : 'Assistant');
        } elseif ($event instanceof BidiToolUseBlocksEvent && $this->config->showTools && $event->toolUses !== []) {
            $names = array_map(static fn (ToolUseBlock $tool): string => $tool->name, $event->toolUses);
            $this->display->startBlock($event->toolUses[0]->toolUseId, 'Tools', implode(', ', $names), true);
        } elseif ($event instanceof BidiTextDeltaEvent || $event instanceof BidiReasoningDeltaEvent || $event instanceof BidiTranscriptDeltaEvent) {
            $this->display->append($event->contentId, $event->delta);
        } elseif ($event instanceof BidiTextStopEvent || $event instanceof BidiReasoningStopEvent || $event instanceof BidiTranscriptStopEvent) {
            $this->display->finish($event->contentId);
        } elseif ($event instanceof BidiConnectionRestartEvent || $event instanceof BidiConnectionStopEvent) {
            $this->display->finishAll();
        }
    }

    public function stop(): void
    {
        if ($this->started) {
            $this->started = false;
            $this->display->stop();
        }
    }
}
