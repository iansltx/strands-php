<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

use Strands\Messages\Message;

final readonly class BidiToolResultMessageEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'tool_result_message';

    public function __construct(public Message $message)
    {
    }

    /** @return array{type: string, message: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'message' => $this->message->toArray(),
        ];
    }
}
