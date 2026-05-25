<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

use Strands\Experimental\Bidi\Types\BidiInputEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\ToolSpec;

final class ReplayBidiModel implements BidiModel
{
    /** @var list<BidiOutputEvent|\Throwable> */
    private array $events;

    /** @var list<BidiInputEvent|ToolResultBlock> */
    public array $sent = [];

    public int $startCalls = 0;

    public int $stopCalls = 0;

    public ?string $lastSystemPrompt = null;

    /** @var list<ToolSpec> */
    public array $lastTools = [];

    /** @var list<Message> */
    public array $lastMessages = [];

    /** @var array<string, mixed> */
    public array $lastStartOptions = [];

    /**
     * @param list<BidiOutputEvent|\Throwable> $events
     * @param array<string, mixed> $config
     */
    public function __construct(
        array $events = [],
        private readonly array $config = [
            "audio" => [
                "input_rate" => 16000,
                "output_rate" => 24000,
                "channels" => 1,
                "format" => "pcm",
            ],
        ],
    ) {
        $this->events = array_values($events);
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return $this->config;
    }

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
    ): void {
        ++$this->startCalls;
        $this->lastSystemPrompt = $systemPrompt;
        $this->lastTools = $tools;
        $this->lastMessages = $messages;
        $this->lastStartOptions = $options;
    }

    public function stop(): void
    {
        ++$this->stopCalls;
    }

    /** @return iterable<BidiOutputEvent|\Throwable> */
    public function receive(): iterable
    {
        foreach ($this->events as $event) {
            yield $event;
        }
    }

    public function send(BidiInputEvent|ToolResultBlock $content): void
    {
        $this->sent[] = $content;
    }

    public function push(BidiOutputEvent|\Throwable $event): void
    {
        $this->events[] = $event;
    }
}
