<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

use Strands\Experimental\Bidi\Types\BidiOutputEvent;

abstract class AbstractProviderBidiTransport implements BidiTransport
{
    private ?\Closure $connectHandler;

    private ?\Closure $closeHandler;

    private ?\Closure $sendHandler;

    private ?\Closure $receiveHandler;

    /**
     * @param (callable(array<string, mixed>): string)|null $connect
     * @param (callable(): void)|null $close
     * @param (callable(array<string, mixed>): void)|null $send
     * @param (callable(): iterable<array<string, mixed>|BidiOutputEvent|\Throwable>)|null $receive
     */
    public function __construct(
        ?callable $connect = null,
        ?callable $close = null,
        ?callable $send = null,
        ?callable $receive = null,
    ) {
        $this->connectHandler = $connect === null
            ? null
            : \Closure::fromCallable($connect);
        $this->closeHandler = $close === null
            ? null
            : \Closure::fromCallable($close);
        $this->sendHandler = $send === null
            ? null
            : \Closure::fromCallable($send);
        $this->receiveHandler = $receive === null
            ? null
            : \Closure::fromCallable($receive);
    }

    /** @param array<string, mixed> $context */
    public function connect(array $context): string
    {
        if ($this->connectHandler === null) {
            throw new \RuntimeException($this->missingClientMessage('connect'));
        }

        $connectionId = ($this->connectHandler)($context);
        if (!is_string($connectionId) || $connectionId === '') {
            throw new \RuntimeException(
                sprintf('%s transport connect handler must return a non-empty connection id.', $this->providerLabel()),
            );
        }

        return $connectionId;
    }

    public function close(): void
    {
        if ($this->closeHandler === null) {
            return;
        }

        ($this->closeHandler)();
    }

    /** @param array<string, mixed> $payload */
    public function send(array $payload): void
    {
        if ($this->sendHandler === null) {
            throw new \RuntimeException($this->missingClientMessage('send'));
        }

        ($this->sendHandler)($payload);
    }

    /** @return iterable<array<string, mixed>|BidiOutputEvent|\Throwable> */
    public function receive(): iterable
    {
        if ($this->receiveHandler === null) {
            throw new \RuntimeException($this->missingClientMessage('receive'));
        }

        $events = ($this->receiveHandler)();
        if (!is_iterable($events)) {
            throw new \RuntimeException(
                sprintf('%s transport receive handler must return an iterable.', $this->providerLabel()),
            );
        }

        foreach ($events as $event) {
            if (
                is_array($event) ||
                $event instanceof BidiOutputEvent ||
                $event instanceof \Throwable
            ) {
                yield $event;
                continue;
            }

            throw new \RuntimeException(
                sprintf('%s transport yielded an unsupported event.', $this->providerLabel()),
            );
        }
    }

    abstract protected function providerLabel(): string;

    private function missingClientMessage(string $operation): string
    {
        return sprintf(
            '%s transport cannot %s without an injected realtime client handler.',
            $this->providerLabel(),
            $operation,
        );
    }
}
