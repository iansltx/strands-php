<?php

declare(strict_types=1);

namespace Strands\A2A;

use Generator;
use Strands\Agent\AgentResult;
use Strands\Interrupt\Interrupt;

/**
 * Capability contract an agent fulfills so the A2A layer can drive the interrupt round trip.
 *
 * `Strands\Agent\Agent` already satisfies every member; this interface lets the A2A executor stay
 * type-safe against the shared `AgentBase` API while resuming parked interrupts without inheriting
 * from the agent, and gives adapters and test doubles a narrow surface to implement.
 */
interface InterruptResumable
{
    public function isInterrupted(): bool;

    /** @return list<Interrupt> */
    public function interrupts(): array;

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     */
    public function resume(array $responses): AgentResult;

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     * @return Generator<int, object, mixed, AgentResult>
     */
    public function streamResume(array $responses): Generator;
}
