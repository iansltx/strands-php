<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\IO;

final class BidiAudioBuffer
{
    /** @var list<string> */
    private array $chunks = [];

    private string $data = '';

    public function __construct(private readonly ?int $size = null)
    {
        if ($this->size !== null && $this->size < 1) {
            throw new \InvalidArgumentException('Audio buffer size must be positive.');
        }
    }

    public function put(string $chunk): void
    {
        if ($this->size !== null && count($this->chunks) >= $this->size) {
            array_shift($this->chunks);
        }

        $this->chunks[] = $chunk;
    }

    public function get(?int $byteCount = null): string
    {
        if ($byteCount === null) {
            $this->data .= array_shift($this->chunks) ?? '';
            $byteCount = strlen($this->data);
        }

        if ($byteCount < 0) {
            throw new \InvalidArgumentException('Audio byte count cannot be negative.');
        }

        while (strlen($this->data) < $byteCount && $this->chunks !== []) {
            $this->data .= array_shift($this->chunks);
        }

        if (strlen($this->data) < $byteCount) {
            $this->data .= str_repeat("\0", $byteCount - strlen($this->data));
        }

        $result = substr($this->data, 0, $byteCount);
        $this->data = substr($this->data, $byteCount);

        return $result;
    }

    public function clear(): void
    {
        $this->chunks = [];
        $this->data = '';
    }

    public function isEmpty(): bool
    {
        return $this->chunks === [] && $this->data === '';
    }
}
