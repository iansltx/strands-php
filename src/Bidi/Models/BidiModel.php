<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Amp\Cancellation;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Messages\Message;
use Strands\Tools\ToolSpec;

interface BidiModel
{
    public function modelId(): string;

    /**
     * @param list<ToolSpec> $tools
     * @param list<Message> $messages
     */
    public function start(
        ?string $systemPrompt = null,
        array $tools = [],
        array $messages = [],
        ?Cancellation $cancellation = null,
    ): void;

    public function send(BidiMessage|AudioDelta $content): void;

    /** @return iterable<BidiOutputEvent> */
    public function receive(?Cancellation $cancellation = null): iterable;

    public function stop(): void;
}
