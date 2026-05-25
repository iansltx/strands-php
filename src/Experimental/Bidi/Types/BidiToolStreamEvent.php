<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

use Strands\Messages\ToolUseBlock;

final readonly class BidiToolStreamEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'tool_stream';

    public function __construct(
        public ToolUseBlock $toolUse,
        public mixed $data,
    ) {
    }

    /** @return array{type: string, tool_stream_event: array{tool_use: array<string, mixed>, data: mixed}} */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'tool_stream_event' => [
                'tool_use' => $this->toolUse->toArray()['toolUse'],
                'data' => $this->data,
            ],
        ];
    }
}
