<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

use Strands\Messages\ToolUseBlock;

final readonly class BidiToolUseStreamEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'tool_use_stream';

    /** @var array<string, mixed> */
    public array $delta;

    /** @param array<string, mixed>|null $delta */
    public function __construct(
        public ToolUseBlock $currentToolUse,
        ?array $delta = null,
    ) {
        $this->delta = $delta ?? [
            'toolUse' => $this->currentToolUse->toArray()['toolUse'],
        ];
    }

    /** @return array{type: string, delta: array<string, mixed>, current_tool_use: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'delta' => $this->delta,
            'current_tool_use' => $this->currentToolUse->toArray()['toolUse'],
        ];
    }
}
