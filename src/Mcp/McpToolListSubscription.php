<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Amp\DeferredFuture;

use function Amp\async;

/** @internal Receives and coalesces SEP-2575 tool-list change notifications. */
final class McpToolListSubscription
{
    public const string METHOD = 'subscriptions/listen';

    public const string CHANGED = 'notifications/tools/list_changed';

    private const string ACKNOWLEDGED = 'notifications/subscriptions/acknowledged';

    public readonly McpCancellationToken $cancellation;

    /** @var DeferredFuture<null> */
    private readonly DeferredFuture $ready;

    private bool $honored = false;
    private bool $dispatching = false;

    /** @var array<string, mixed>|null */
    private ?array $pending = null;

    /** @param \Closure(array<string, mixed>): void $onChange */
    public function __construct(private readonly \Closure $onChange)
    {
        $this->cancellation = new McpCancellationToken();
        $this->ready = new DeferredFuture();
    }

    public function awaitReady(): void
    {
        $this->ready->getFuture()->await();
    }

    public function finish(?\Throwable $error = null): void
    {
        if ($this->ready->isComplete()) {
            return;
        }
        if ($error === null) {
            // A final result without an acknowledgement is a gracefully closed subscription.
            $this->ready->complete();
        } else {
            $this->ready->getFuture()->ignore();
            $this->ready->error($error);
        }
    }

    /** @param array<string, mixed> $params */
    public static function subscriptionId(array $params): int|string|null
    {
        $metadata = $params['_meta'] ?? null;
        $id = is_array($metadata) ? ($metadata['io.modelcontextprotocol/subscriptionId'] ?? null) : null;

        return is_int($id) || is_string($id) ? $id : null;
    }

    /** @param array<string, mixed> $params */
    public function receive(int $id, string $method, array $params, McpResponseDeadline $deadline): void
    {
        if (self::subscriptionId($params) !== $id || $this->cancellation->isCancelled()) {
            return;
        }
        if ($method === self::ACKNOWLEDGED && !$this->ready->isComplete()) {
            $notifications = $params['notifications'] ?? null;
            $this->honored = is_array($notifications) && ($notifications['toolsListChanged'] ?? false) === true;
            $deadline->acknowledgeSubscription();
            $this->ready->complete();
        } elseif ($this->honored && $method === self::CHANGED) {
            $this->queueChange($params);
        }
    }

    /** @param array<string, mixed> $params */
    private function queueChange(array $params): void
    {
        $this->pending = $params;
        if ($this->dispatching) {
            return;
        }
        $this->dispatching = true;
        async(function (): void {
            try {
                while ($this->pending !== null && !$this->cancellation->isCancelled()) {
                    $params = $this->pending;
                    $this->pending = null;
                    ($this->onChange)($params);
                }
            } finally {
                $this->dispatching = false;
                $this->pending = null;
            }
        })->ignore();
    }
}
