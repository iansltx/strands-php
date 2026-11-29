<?php

declare(strict_types=1);

namespace Strands\Models;

use Amp\CancelledException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Strands\Agent\CancellationSignal;
use Strands\Exceptions\ModelNetworkError;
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
        do {
            $head = ltrim(str_starts_with($this->prefix, $bom) ? substr($this->prefix, 3) : $this->prefix);
            if (array_any($fields, static fn (string $field): bool => str_starts_with($head, $field))) {
                return true;
            }
            if (!str_starts_with($bom, $head) && !array_any($fields, static fn (string $field): bool => str_starts_with($field, $head))) {
                return false;
            }
        } while ($this->extendPrefix());

        return false;
    }

    public function isAwsEventStream(): bool
    {
        if ($this->contentType === 'text/event-stream') {
            return false;
        }
        while (strlen($this->prefix) < 12 && $this->extendPrefix()) {
            // Read only enough to check the binary prelude.
        }

        return AwsEventStreamDecoder::hasPrelude($this->prefix)
            || AwsEventStreamDecoder::shouldDecode($this->prefix, $this->contentType);
    }

    public function isJsonLines(bool $detect = false): bool
    {
        if (in_array($this->contentType, ['application/x-ndjson', 'application/ndjson'], true)) {
            return true;
        }
        if ($detect && $this->contentType !== 'application/json') {
            do {
                $head = ltrim($this->prefix);
                $lineLength = strcspn($head, "\r\n");
                if ($lineLength < strlen($head)) {
                    return ProviderStreamDecoder::isSingleJsonDocument(substr($head, 0, $lineLength));
                }
            } while ($this->extendPrefix());
        }

        return false;
    }

    /** @return \Generator<int, string> */
    public function awsEvents(): \Generator
    {
        yield from AwsEventStreamDecoder::streamChunks($this->chunks(), $this->signal);
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function jsonLines(): \Generator
    {
        yield from ProviderStreamDecoder::streamJsonLines($this->chunks(), $this->signal);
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

    /** @return \Generator<int, string> */
    public function ssePayloads(): \Generator
    {
        foreach ($this->sseEvents() as $event) {
            yield $event['data'];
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

    private function extendPrefix(): bool
    {
        $chunk = $this->read();
        if ($chunk === null) {
            return false;
        }
        $this->prefix .= $chunk;

        return true;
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
        } catch (\RuntimeException $error) {
            throw new ModelNetworkError($error->getMessage(), 0, $error);
        }
        if ($buffer !== '') {
            return $buffer;
        }
        if (!$this->body->eof()) {
            throw new ModelNetworkError('The provider HTTP response stopped producing data.');
        }

        return null;
    }
}
