<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Amp\Cancellation;
use Strands\Messages\Message;
use Strands\Tools\ToolSpec;

interface RestartableBidiModel extends BidiModel
{
    public function connectionConfig(): ConnectionConfig;

    /**
     * @param list<ToolSpec> $tools
     * @param list<Message> $messages
     */
    public function restart(?string $systemPrompt, array $tools, array $messages, ?Cancellation $cancellation = null): void;
}
