<?php

declare(strict_types=1);

namespace Strands\Models;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Psr\Http\Message\StreamInterface;

/** @internal Presents a cooperative HTTP body to existing PSR response consumers. */
final class CooperativeResponseBody implements StreamInterface
{
    private string $pending = '';
    private int $position = 0;
    private bool $ended = false;

    public function __construct(
        private readonly ReadableStream $body,
        private ?DeferredCancellation $transfer = null,
        private ?Cancellation $requestSignal = null,
    ) {
    }

    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (\Exception) {
            return '';
        }
    }

    public function close(): void
    {
        $this->pending = '';
        $this->ended = true;
        $this->body->close();
        $this->transfer?->cancel();
        $this->transfer = null;
        $this->requestSignal = null;
    }

    public function detach(): mixed
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->ended && $this->pending === '';
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('The HTTP response body is not seekable.');
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('The HTTP response body is read-only.');
    }

    public function isReadable(): bool
    {
        return !$this->eof();
    }

    public function read(int $length): string
    {
        return $this->readWithCancellation($length);
    }

    public function readWithCancellation(int $length, ?Cancellation $cancellation = null): string
    {
        if ($length < 0) {
            throw new \InvalidArgumentException('The read length must be nonnegative.');
        }
        if ($length === 0 || $this->eof()) {
            return '';
        }
        if ($this->requestSignal !== null) {
            $cancellation = $cancellation === null ? $this->requestSignal : new CompositeCancellation($this->requestSignal, $cancellation);
        }
        while ($this->pending === '' && !$this->ended) {
            $chunk = $this->body->read($cancellation);
            $this->pending = $chunk ?? '';
            $this->ended = $chunk === null;
        }
        if ($this->ended) {
            $this->transfer = null;
            $this->requestSignal = null;
        }
        $result = substr($this->pending, 0, $length);
        $this->pending = substr($this->pending, strlen($result));
        $this->position += strlen($result);

        return $result;
    }

    public function getContents(): string
    {
        $data = '';
        while (!$this->eof()) {
            $data .= $this->read(65_536);
        }

        return $data;
    }

    /** @return array<string, mixed>|null */
    public function getMetadata(?string $key = null): ?array
    {
        return $key === null ? [] : null;
    }
}
