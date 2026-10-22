<?php

declare(strict_types=1);

namespace Strands\Sandbox;

final readonly class StreamChunk
{
    public function __construct(public string $data, public StreamType $streamType = StreamType::Stdout)
    {
    }

    public function type(): string
    {
        return 'streamChunk';
    }
}
