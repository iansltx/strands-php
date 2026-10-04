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
use Strands\MultiAgent\ExecutionSupport;

/**
 * Agent that echoes the size of the conversation history it sees per turn, mirroring the upstream
 * `_make_stub_agent` ECHO probe used to verify per-context isolation and continuity.
 *
 * Each invoke appends one user turn, answers, then counts the assistant turn into the history, so
 * turn n sees `(n - 1) * 2 + seeded` messages plus the fresh user message.
 */
final class A2AEchoAgent implements AgentBase
{
    /** @var list<string> */
    public array $responses = [];

    private int $historySize = 0;

    /** @param int $seededMessages messages seeded like Agent(messages: [...]) before the first turn */
    public function __construct(
        private readonly string $agentId,
        int $seededMessages = 0,
    ) {
        $this->historySize = $seededMessages;
    }

    public function id(): string
    {
        return $this->agentId;
    }

    public function name(): string
    {
        return $this->agentId;
    }

    public function description(): string
    {
        return "Echoes history size per turn.";
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function invoke(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): AgentResult {
        $this->historySize++;
        $visible = $this->historySize;
        $this->historySize++;
        $text = $this->echo($visible, $input);
        $this->responses[] = $text;

        $assistant = Message::assistant($text);

        return new AgentResult(
            lastMessage: $assistant,
            stopReason: StopReason::EndTurn,
            messages: [$assistant],
        );
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, AgentResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        yield from [];

        return $this->invoke($input, $options);
    }

    /** @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input */
    private function echo(int $visible, string|ContentBlock|array $input): string
    {
        $text = is_string($input) ? $input : ExecutionSupport::inputToText($input);

        return sprintf("ECHO[%d]: %s", $visible, $text);
    }
}
