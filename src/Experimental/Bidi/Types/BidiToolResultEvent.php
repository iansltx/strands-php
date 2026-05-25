<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

use Strands\Messages\ToolResultBlock;

final readonly class BidiToolResultEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'tool_result';

    public function __construct(
        public ToolResultBlock $toolResult,
        public ?\Throwable $exception = null,
    ) {
    }

    /** @return array{type: string, tool_result: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'tool_result' => $this->toolResult->toArray()['toolResult'],
        ];
    }
}
