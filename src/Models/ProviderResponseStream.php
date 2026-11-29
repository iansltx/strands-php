<?php

declare(strict_types=1);

namespace Strands\Models;

use Amp\CancelledException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Strands\Agent\CancellationSignal;
use Strands\Runtime\CancellationBridge;
use Strands\Support\ServerSentEvents;

/** @internal Reads a streaming response while retaining any bytes used to identify its format. */
final class ProviderResponseStream
{
    private readonly StreamInterface $body;
    private readonly string $contentType;
    private readonly ?CancellationBridge $bridge;
    private string $prefix = '';

    public function __construct(ResponseInterface $response, private readonly ?CancellationSignal $signal = null)
    {
        $this->body = $response->getBody();
        $this->contentType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));
        $this->bridge = $signal !== null && $this->body instanceof CooperativeResponseBody
            ? new CancellationBridge($signal) : null;
    }

    public function isSse(): bool
    {
        if ($this->contentType === 'text/event-stream') {
            return true;
        }

        $fields = ['event:', 'data:', 'id:', 'retry:', ':'];
        $bom = "\xef\xbb\xbf";
        while (($chunk = $this->read()) !== null) {
            $this->prefix .= $chunk;
            $head = ltrim(str_starts_with($this->prefix, $bom) ? substr($this->prefix, 3) : $this->prefix);
            if (array_any($fields, static fn (string $field): bool => str_starts_with($head, $field))) {
                return true;
            }
            if (!str_starts_with($bom, $head) && !array_any($fields, static fn (string $field): bool => str_starts_with($field, $head))) {
                return false;
            }
        }

        return false;
    }

    /** @return \Generator<int, array{event: ?string, data: string}> */
    public function sseEvents(): \Generator
    {
        foreach (ServerSentEvents::events($this->chunks()) as $event) {
            if ($this->signal?->isCancelled()) {
                return;
            }
            $payload = trim($event['data']);
            if ($payload !== '') {
                yield ['event' => $event['event'] === '' ? null : $event['event'], 'data' => $payload];
            }
        }
    }

    public function contents(): string
    {
        $body = '';
        foreach ($this->chunks() as $chunk) {
            $body .= $chunk;
        }

        return $body;
    }

    /** @return \Generator<int, string> */
    public function chunks(): \Generator
    {
        if ($this->prefix !== '') {
            $prefix = $this->prefix;
            $this->prefix = '';
            yield $prefix;
        }
        while (($chunk = $this->read()) !== null) {
            yield $chunk;
        }
    }

    public function close(): void
    {
        try {
            $this->body->close();
        } finally {
            $this->bridge?->close();
        }
    }

    private function read(): ?string
    {
        if ($this->signal?->isCancelled()) {
            return null;
        }
        try {
            $buffer = $this->body instanceof CooperativeResponseBody
                ? $this->body->readWithCancellation(8192, $this->bridge?->cancellation())
                : $this->body->read(8192);
        } catch (CancelledException $error) {
            if ($this->signal?->isCancelled()) {
                return null;
            }
            throw $error;
        }
        if ($buffer !== '') {
            return $buffer;
        }
        if (!$this->body->eof()) {
            throw new \RuntimeException('The provider HTTP response stopped producing data.');
        }

        return null;
    }
}
