<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures\A2A;

use Generator;
use Strands\Agent\AgentBase;
use Strands\Agent\AgentResult;
use Strands\Agent\InvokeOptions;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelStreamEvent;

final class A2AProtocolFakeAgent implements AgentBase
{
    /** @var list<string|ContentBlock|list<ContentBlock|array<string, mixed>>> */
    public array $inputs = [];

    /** @param list<ModelStreamEvent> $events */
    public function __construct(
        private readonly string $agentId,
        private readonly array $events,
    ) {
    }

    public function id(): string
    {
        return $this->agentId;
    }

    public function name(): string
    {
        return $this->agentId;
    }

    public function description(): ?string
    {
        return null;
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function invoke(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): AgentResult {
        $this->inputs[] = $input;

        return $this->result($input, $options);
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, AgentResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        $this->inputs[] = $input;
        foreach ($this->events as $event) {
            yield $event;
        }

        return $this->result($input, $options);
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    private function result(
        string|ContentBlock|array $input,
        ?InvokeOptions $options,
    ): AgentResult {
        $assistant = Message::assistant($this->textFromEvents());

        return new AgentResult(
            lastMessage: $assistant,
            stopReason: StopReason::EndTurn,
            messages: [Message::user($input), $assistant],
            invocationState: $options?->invocationState ?? [],
        );
    }

    private function textFromEvents(): string
    {
        $text = '';
        foreach ($this->events as $event) {
            if (!$event instanceof ModelContentBlockDeltaEvent) {
                continue;
            }

            if (($event->delta['type'] ?? null) === 'textDelta') {
                $text .= (string) ($event->delta['text'] ?? '');
            }
        }

        return $text;
    }
}
