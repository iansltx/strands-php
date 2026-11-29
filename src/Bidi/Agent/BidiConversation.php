<?php

declare(strict_types=1);

namespace Strands\Bidi\Agent;

use Strands\Bidi\Types\BidiContentMetadata;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiReasoningBlockEvent;
use Strands\Bidi\Types\BidiReasoningDeltaEvent;
use Strands\Bidi\Types\BidiReasoningStartEvent;
use Strands\Bidi\Types\BidiReasoningStopEvent;
use Strands\Bidi\Types\BidiTextBlockEvent;
use Strands\Bidi\Types\BidiTextDeltaEvent;
use Strands\Bidi\Types\BidiTextStartEvent;
use Strands\Bidi\Types\BidiTextStopEvent;
use Strands\Bidi\Types\BidiTranscriptBlockEvent;
use Strands\Bidi\Types\BidiTranscriptDeltaEvent;
use Strands\Bidi\Types\BidiTranscriptStartEvent;
use Strands\Bidi\Types\BidiTranscriptStopEvent;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;

/** @internal */
final class BidiConversation
{
    /** @var array<string, array{trackingId: string, kind: string, role: Role, text: string}> */
    private array $blocks = [];

    public function __construct(private readonly BidiAgent $agent)
    {
    }

    public function process(BidiOutputEvent $event): ?BidiOutputEvent
    {
        if ($event instanceof BidiTextStartEvent || $event instanceof BidiReasoningStartEvent || $event instanceof BidiTranscriptStartEvent) {
            $kind = match (true) {
                $event instanceof BidiTranscriptStartEvent => 'transcript',
                $event instanceof BidiReasoningStartEvent => 'reasoning',
                default => 'text',
            };
            $role = $event instanceof BidiTranscriptStartEvent ? Role::from($event->role) : Role::Assistant;
            $this->open($event->contentId, $kind, $role);
        } elseif ($event instanceof BidiTextDeltaEvent || $event instanceof BidiReasoningDeltaEvent || $event instanceof BidiTranscriptDeltaEvent) {
            if (isset($this->blocks[$event->contentId])) {
                $this->blocks[$event->contentId]['text'] .= $event->delta;
            }
        } elseif ($event instanceof BidiTextStopEvent || $event instanceof BidiReasoningStopEvent || $event instanceof BidiTranscriptStopEvent) {
            return $this->finish($event->contentId);
        }

        return null;
    }

    public function closePending(bool $assistantOnly = false): void
    {
        foreach ($this->blocks as $id => $block) {
            if ($assistantOnly && $block['role'] !== Role::Assistant) {
                continue;
            }
            unset($this->blocks[$id]);
            $this->agent->updateMessage($this->message($block, 'incomplete'));
        }
    }

    private function open(string $id, string $kind, Role $role): void
    {
        if (isset($this->blocks[$id])) {
            return;
        }
        $this->blocks[$id] = ['trackingId' => bin2hex(random_bytes(16)), 'kind' => $kind, 'role' => $role, 'text' => ''];
        $this->agent->appendMessages($this->message($this->blocks[$id], 'pending'));
    }

    private function finish(string $id): ?BidiOutputEvent
    {
        $block = $this->blocks[$id] ?? null;
        if ($block === null) {
            return null;
        }
        unset($this->blocks[$id]);
        $this->agent->updateMessage($this->message($block, 'complete'));

        return match ($block['kind']) {
            'reasoning' => new BidiReasoningBlockEvent($block['text'], $id),
            'transcript' => new BidiTranscriptBlockEvent($block['text'], $block['role']->value, $id),
            default => new BidiTextBlockEvent($block['text'], $id),
        };
    }

    /** @param array{trackingId: string, kind: string, role: Role, text: string} $block */
    private function message(array $block, string $status): Message
    {
        $text = $status === 'incomplete' && $block['kind'] === 'transcript' ? '[Transcript unavailable.]' : $block['text'];
        $content = $block['kind'] === 'reasoning' ? new ReasoningBlock(text: $text) : new TextBlock($text);

        return new BidiContentMetadata($block['kind'], $status)->applyTo(new Message(
            $block['role'],
            [$content],
            trackingId: $block['trackingId'],
        ));
    }
}
