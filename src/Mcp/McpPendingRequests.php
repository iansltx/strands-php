<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Amp\DeferredFuture;
use Amp\Future;

use function Amp\async;

/** @internal Routes replies and progress from shared stdio and SSE receive streams. */
final class McpPendingRequests
{
    /**
     * @var array<int, array{
     *     reply: DeferredFuture<array<string, mixed>>,
     *     deadline: McpResponseDeadline,
     *     token: int|string|null,
     *     onProgress: (\Closure(array<string, mixed>): void)|null,
     *     subscription: ?McpToolListSubscription
     * }>
     */
    private array $requests = [];

    /** @return Future<array<string, mixed>> */
    public function open(int $id, McpResponseDeadline $deadline, mixed $token, McpRequestOptions $options): Future
    {
        $reply = new DeferredFuture();
        $this->requests[$id] = [
            'reply' => $reply,
            'deadline' => $deadline,
            'token' => is_int($token) || is_string($token) ? $token : null,
            'onProgress' => $options->onProgress,
            'subscription' => $options->toolListSubscription,
        ];

        return $reply->getFuture();
    }

    /** @param array<string, mixed> $params */
    public function subscriptionNotification(string $method, array $params): bool
    {
        $id = McpToolListSubscription::subscriptionId($params);
        if ($id === null) {
            return false;
        }
        $pending = is_int($id) ? ($this->requests[$id] ?? null) : null;
        if ($pending !== null && !$pending['reply']->isComplete()) {
            $pending['subscription']?->receive($id, $method, $params, $pending['deadline']);
        }

        return true;
    }

    public function remove(int $id): void
    {
        unset($this->requests[$id]);
    }

    /** @param array<string, mixed> $message */
    public function resolve(array $message): void
    {
        $id = $message['id'] ?? null;
        $reply = is_int($id) ? ($this->requests[$id]['reply'] ?? null) : null;
        if ($reply !== null && !$reply->isComplete()) {
            $reply->complete($message);
        }
    }

    /** @param array<string, mixed> $params */
    public function progress(array $params): bool
    {
        $token = $params['progressToken'] ?? null;
        $value = $params['progress'] ?? null;
        if (!(is_int($token) || is_string($token)) || !(is_int($value) || is_float($value))) {
            return false;
        }
        foreach ($this->requests as $pending) {
            if ($pending['token'] !== $token || $pending['reply']->isComplete()) {
                continue;
            }
            $pending['deadline']->progress();
            $callback = $pending['onProgress'];
            if ($callback !== null) {
                async(static fn () => $callback($params))->ignore();

                return true;
            }

            break;
        }

        return false;
    }

    public function fail(McpConnectionException $error): void
    {
        foreach ($this->requests as $pending) {
            $reply = $pending['reply'];
            if (!$reply->isComplete()) {
                $reply->getFuture()->ignore();
                $reply->error($error);
            }
        }
        $this->requests = [];
    }
}
