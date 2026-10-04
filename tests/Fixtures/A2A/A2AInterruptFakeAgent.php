<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures\A2A;

use Generator;
use Strands\A2A\InterruptResumable;
use Strands\Agent\AgentBase;
use Strands\Agent\AgentResult;
use Strands\Agent\InvokeOptions;
use Strands\Interrupt\Interrupt;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\ModelContentBlockDeltaEvent;

/**
 * Deterministic double for the A2A interrupt round trip: records the interrupt responses it is
 * resumed with, parks configured interrupts, and answers conversational invokes with scripted
 * results.
 */
final class A2AInterruptFakeAgent implements AgentBase, InterruptResumable
{
    public const RESUMED_TEXT = "resumed-ok";

    /** @var list<list<array{interruptId: string, response: mixed}>> */
    public array $resumes = [];

    /** @var list<string|ContentBlock|list<ContentBlock|array<string, mixed>>> */
    public array $invocations = [];

    /** @var array<string, Interrupt> */
    private array $parked = [];

    private string $conversationalText = "done";

    /** @var bool whether the next conversational invocation answers with stop reason Interrupt */
    private bool $conversationalInterrupts = false;

    /** @var list<Interrupt> interrupts reported on conversational results (result.interrupts) */
    private array $advertised = [];

    /** @param list<Interrupt> $parked interrupts parked before the first invocation */
    public function __construct(array $parked = [])
    {
        $this->park($parked);
    }

    /**
     * Park interrupts on the agent so `isInterrupted()` reflects them and responses can bind.
     *
     * @param list<Interrupt> $interrupts
     */
    public function park(array $interrupts): void
    {
        foreach ($interrupts as $interrupt) {
            $this->parked[$interrupt->id] = $interrupt;
        }
    }

    public function unpark(): void
    {
        $this->parked = [];
    }

    /** Answers the next conversational invocation with stop reason Interrupt. */
    public function interruptOnConversational(): self
    {
        $this->conversationalInterrupts = true;

        return $this;
    }

    /**
     * Interrupts the next conversational result reports on `result.interrupts` (upstream feeds
     * these straight into the agent result, independently of any parked state).
     *
     * @param list<Interrupt> $interrupts
     */
    public function advertises(array $interrupts): self
    {
        $this->advertised = array_values($interrupts);

        return $this;
    }

    public function id(): string
    {
        return "interrupt-fake";
    }

    public function name(): string
    {
        return "Interrupt Fake";
    }

    public function description(): ?string
    {
        return null;
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function invoke(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): AgentResult {
        $this->invocations[] = $input;

        return $this->conversationalResult();
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, AgentResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        $this->invocations[] = $input;
        yield new ModelContentBlockDeltaEvent([
            "type" => "textDelta",
            "text" => $this->conversationalText,
        ]);

        return $this->conversationalResult();
    }

    public function isInterrupted(): bool
    {
        return $this->parked !== [];
    }

    /** @return list<Interrupt> */
    public function interrupts(): array
    {
        return array_values($this->parked);
    }

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     */
    public function resume(array $responses): AgentResult
    {
        $this->resumes[] = $this->normalize($responses);
        $this->parked = [];

        return new AgentResult(
            lastMessage: Message::assistant(self::RESUMED_TEXT),
            stopReason: StopReason::EndTurn,
            messages: [Message::assistant(self::RESUMED_TEXT)],
        );
    }

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     * @return Generator<int, object, mixed, AgentResult>
     */
    public function streamResume(array $responses): Generator
    {
        $result = $this->resume($responses);
        yield new ModelContentBlockDeltaEvent([
            "type" => "textDelta",
            "text" => self::RESUMED_TEXT,
        ]);

        return $result;
    }

    private function conversationalResult(): AgentResult
    {
        $assistant = Message::assistant($this->conversationalText);

        return new AgentResult(
            lastMessage: $assistant,
            stopReason: $this->conversationalInterrupts
                ? StopReason::Interrupt
                : StopReason::EndTurn,
            messages: [$assistant],
            interrupts: $this->advertised,
        );
    }

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     * @return list<array{interruptId: string, response: mixed}>
     */
    private function normalize(array $responses): array
    {
        /** @var list<array{interruptId: string, response: mixed}> $normalized */
        $normalized = [];
        if (!array_is_list($responses)) {
            // interrupt id => response map form
            foreach ($responses as $interruptId => $response) {
                if (is_string($interruptId)) {
                    $normalized[] = [
                        "interruptId" => $interruptId,
                        "response" => $response,
                    ];
                }
            }

            return $normalized;
        }

        foreach ($responses as $response) {
            if (
                is_array($response) &&
                is_string($response["interruptId"] ?? null) &&
                array_key_exists("response", $response)
            ) {
                /** @var array{interruptId: string, response: mixed} $response */
                $normalized[] = [
                    "interruptId" => $response["interruptId"],
                    "response" => $response["response"],
                ];
            }
        }

        return $normalized;
    }
}
