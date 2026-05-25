<?php

declare(strict_types=1);

namespace Strands\Handlers;

use Strands\Agent\AgentEvent;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelContentBlockStartEvent;

final class PrintingCallbackHandler implements CallbackHandler
{
    private int $toolCount = 0;

    /** @var \Closure(string): void */
    private \Closure $write;

    /** @param callable(string): void|null $writer */
    public function __construct(
        private readonly bool $verboseToolUse = true,
        ?callable $writer = null,
    ) {
        $this->write = \Closure::fromCallable(
            $writer ?? static function (string $text): void {
                echo $text;
            },
        );
    }

    public function __invoke(object $event): void
    {
        if ($event instanceof ModelContentBlockDeltaEvent) {
            $this->handleModelDelta($event);
            return;
        }

        if ($event instanceof ModelContentBlockStartEvent) {
            $this->handleContentBlockStart($event);
            return;
        }

        if ($event instanceof AgentEvent && $event->type === 'toolResult') {
            $this->writeLine('');
        }
    }

    private function handleModelDelta(ModelContentBlockDeltaEvent $event): void
    {
        $type = $event->delta['type'] ?? null;
        $text = match ($type) {
            'textDelta' => $event->delta['text'] ?? '',
            'reasoningContentDelta' => $event->delta['text'] ?? '',
            default => '',
        };

        if (is_string($text) && $text !== '') {
            $this->writeText($text);
        }
    }

    private function handleContentBlockStart(ModelContentBlockStartEvent $event): void
    {
        $start = $event->start;
        if (!is_array($start) || ($start['type'] ?? null) !== 'toolUseStart') {
            return;
        }

        $this->toolCount++;
        if (!$this->verboseToolUse) {
            return;
        }

        $name = isset($start['name']) ? (string) $start['name'] : 'tool';
        $this->writeLine(sprintf("\nTool #%d: %s", $this->toolCount, $name));
    }

    private function writeText(string $text): void
    {
        $write = $this->write;
        $write($text);
    }

    private function writeLine(string $text): void
    {
        $write = $this->write;
        $write($text . "\n");
    }
}
