<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Tools;

use Strands\Tools\FunctionTool;

final class StopConversationTool
{
    public static function create(): FunctionTool
    {
        return new FunctionTool(
            name: 'stop_conversation',
            description: 'Stop the bidirectional conversation gracefully. Use only when the user says "stop conversation" exactly.',
            inputSchema: ['type' => 'object'],
            handler: static fn(): string => 'Ending conversation',
        );
    }
}
