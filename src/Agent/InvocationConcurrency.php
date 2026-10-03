<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Exceptions\IdempotencyAbortedException;

final class InvocationConcurrency
{
    private bool $lockHeld = false;

    private bool $slotOccupied = false;

    private mixed $inflightToken = null;

    private ?InflightInvocation $inflight = null;

    public function __construct(private readonly ConcurrentInvocationMode $mode)
    {
    }

    public function mode(): ConcurrentInvocationMode
    {
        return $this->mode;
    }

    public function begin(mixed $idempotencyToken): InvocationBegin
    {
        [$waitingOn, $registeredToken] = $this->checkIdempotency($idempotencyToken);
        if ($waitingOn instanceof InflightInvocation) {
            return new InvocationBegin($waitingOn, null, false);
        }

        $lockAcquired = true;
        if ($this->mode === ConcurrentInvocationMode::Throw) {
            $lockAcquired = $this->tryAcquireLock();
        }

        return new InvocationBegin(null, $registeredToken, $lockAcquired);
    }

    public function complete(
        mixed $registeredToken,
        ?AgentResult $result = null,
        ?\Throwable $error = null,
    ): void {
        if ($registeredToken === null || !$this->slotOccupied || $this->inflightToken !== $registeredToken) {
            return;
        }

        $inflight = $this->inflight;
        $this->slotOccupied = false;
        $this->inflightToken = null;
        $this->inflight = null;
        if (!$inflight instanceof InflightInvocation) {
            return;
        }

        if ($error !== null) {
            $inflight->settle(null, $error);
        } elseif ($result !== null) {
            $inflight->settle($result, null);
        } else {
            $inflight->settle(null, new IdempotencyAbortedException(
                'Primary invocation was aborted before producing a result.',
            ));
        }
    }

    public function tryAcquireLock(): bool
    {
        if ($this->lockHeld) {
            return false;
        }

        $this->lockHeld = true;

        return true;
    }

    public function releaseLock(): void
    {
        $this->lockHeld = false;
    }

    /** @return array{0: ?InflightInvocation, 1: mixed} */
    private function checkIdempotency(mixed $idempotencyToken): array
    {
        if ($idempotencyToken === null || $this->mode !== ConcurrentInvocationMode::Throw) {
            return [null, null];
        }

        if ($this->slotOccupied && $this->inflightToken === $idempotencyToken) {
            return [$this->inflight, null];
        }
        if ($this->slotOccupied) {
            return [null, null];
        }

        $this->inflight = new InflightInvocation();
        $this->inflightToken = $idempotencyToken;
        $this->slotOccupied = true;

        return [null, $idempotencyToken];
    }
}
