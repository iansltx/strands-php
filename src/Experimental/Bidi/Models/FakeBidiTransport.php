<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

use Strands\Experimental\Bidi\Types\BidiOutputEvent;

final class FakeBidiTransport implements BidiTransport
{
    /** @var list<array<string, mixed>> */
    public array $connections = [];

    /** @var list<array<string, mixed>> */
    public array $sent = [];

    private bool $connected = false;

    /** @var list<array<string, mixed>|BidiOutputEvent|\Throwable> */
    private array $events;

    /**
     * @param list<array<string, mixed>|BidiOutputEvent|\Throwable> $events
     */
    public function __construct(
        array $events = [],
        private readonly string $connectionId = "fake-bidi-connection",
    ) {
        $this->events = array_values($events);
    }

    /** @param array<string, mixed> $context */
    public function connect(array $context): string
    {
        $this->connected = true;
        $this->connections[] = $context;

        return $this->connectionId;
    }

    public function close(): void
    {
        $this->connected = false;
    }

    /** @param array<string, mixed> $payload */
    public function send(array $payload): void
    {
        if (!$this->connected) {
            throw new \RuntimeException(
                "transport not connected | call connect before sending",
            );
        }

        $this->sent[] = $payload;
    }

    /** @return iterable<array<string, mixed>|BidiOutputEvent|\Throwable> */
    public function receive(): iterable
    {
        if (!$this->connected) {
            throw new \RuntimeException(
                "transport not connected | call connect before receiving",
            );
        }

        foreach ($this->events as $event) {
            yield $event;
        }
    }

    /** @param array<string, mixed>|BidiOutputEvent|\Throwable $event */
    public function push(array|BidiOutputEvent|\Throwable $event): void
    {
        $this->events[] = $event;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }
}
