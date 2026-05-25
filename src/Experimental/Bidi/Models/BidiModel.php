<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

use Strands\Experimental\Bidi\Types\BidiInputEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\ToolSpec;

interface BidiModel
{
    /** @return array<string, mixed> */
    public function config(): array;

    /**
     * @param list<ToolSpec> $tools
     * @param list<Message> $messages
     * @param array<string, mixed> $options
     */
    public function start(
        ?string $systemPrompt = null,
        array $tools = [],
        array $messages = [],
        array $options = [],
    ): void;

    public function stop(): void;

    /** @return iterable<BidiOutputEvent|\Throwable> */
    public function receive(): iterable;

    public function send(BidiInputEvent|ToolResultBlock $content): void;
}
