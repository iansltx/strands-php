<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Strands\Telemetry\CurrentContext;

use function Amp\async;
use function Amp\delay;

/** @internal Rebuilds a dropped remote MCP session for callers that opt in. */
trait McpConnectionRecovery
{
    /** @var Future<null>|null */
    private ?Future $recovery = null;
    private ?DeferredCancellation $recoveryStop = null;
    private ?float $recoveryFailedAt = null;

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function requestToolRound(array $params, McpRequestOptions $options): array
    {
        $generation = $this->connectionGeneration;
        try {
            return $this->request('tools/call', $params, $options);
        } catch (McpConnectionLostException $error) {
            if (!$this->config->autoReconnect || $this->transport instanceof StdioMcpTransport) {
                throw $error;
            }
            $this->recoverAfterLoss($generation, $options->cancellation, $error);
            return $this->request('tools/call', $params, $options);
        }
    }

    private function recoverAfterLoss(int $generation, ?McpCancellationToken $cancellation, McpConnectionLostException $error): void
    {
        if ($cancellation?->isCancelled()) {
            throw new McpRequestCancelledException('The MCP request was cancelled.', previous: $error);
        }
        if ($this->recovery === null) {
            if ($this->closed || $this->initializeResult === null) {
                throw $error;
            }
            if ($generation !== $this->connectionGeneration) {
                return;
            }
            $this->startRecovery();
        }
        $this->joinRecovery($cancellation);
    }

    private function joinRecovery(?McpCancellationToken $cancellation): void
    {
        if ($this->recovery === null && !$this->closed && $this->config->autoReconnect && $this->recoveryFailedAt !== null) {
            $this->startRecovery();
        }
        if ($this->recovery !== null) {
            $this->waitForRecovery($this->recovery, $cancellation);
        }
    }

    private function startRecovery(): void
    {
        $source = $this->recoveryStop = new DeferredCancellation();
        $context = CurrentContext::current();
        $this->recovery = async(function () use ($context, $source): null {
            try {
                CurrentContext::run($context, fn () => $this->restoreConnection($source));
                return null;
            } finally {
                if ($this->recoveryStop === $source) {
                    $this->recoveryStop = null;
                    $this->recovery = null;
                }
            }
        })->ignore();
    }

    /** @param Future<null> $recovery */
    private function waitForRecovery(Future $recovery, ?McpCancellationToken $cancellation): void
    {
        $waiting = new McpResponseDeadline(new McpRequestOptions($this->config->startupTimeoutSeconds * 1_000, cancellation: $cancellation));
        $stop = $waiting->cancellation();
        try {
            $recovery->await($stop);
            $stop->throwIfRequested();
            if ($cancellation?->isCancelled()) {
                throw new McpRequestCancelledException('The MCP request was cancelled while reconnecting.');
            }
        } catch (CancelledException $error) {
            if ($cancellation?->isCancelled()) {
                throw new McpRequestCancelledException('The MCP request was cancelled while reconnecting.', previous: $error);
            }
            throw new McpConnectionException(
                $stop->isRequested() ? 'Timed out waiting for the MCP connection to recover.' : 'The MCP client was disconnected.',
                previous: $error,
            );
        } finally {
            $waiting->close();
        }
    }

    private function restoreConnection(DeferredCancellation $source): void
    {
        $stop = $source->getCancellation();
        $started = $this->taskRuntime->now();
        $deadline = $started + $this->config->startupTimeoutSeconds;
        $attempts = $this->recoveryFailedAt !== null && $started - $this->recoveryFailedAt < 5.0 ? 1 : 4;
        $backoff = 0.5;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $stop->throwIfRequested();
            try {
                $this->resetConnection();
                $stop->throwIfRequested();
                $this->initializeSession($deadline);
                $stop->throwIfRequested();
                $this->recoveryFailedAt = null;
                return;
            } catch (\Throwable $error) {
                $stop->throwIfRequested();
                if ($attempt === $attempts || $this->taskRuntime->now() + $backoff >= $deadline) {
                    $this->recoveryFailedAt = $this->taskRuntime->now();
                    throw new McpConnectionException('Unable to recover the MCP connection.', previous: $error);
                }
                delay($backoff, cancellation: $stop);
                $backoff *= 2;
            }
        }
    }

    private function abortRecovery(): void
    {
        $this->recoveryStop?->cancel();
        $this->recoveryStop = null;
        $this->recovery = null;
        $this->recoveryFailedAt = null;
    }
}
