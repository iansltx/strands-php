<?php

declare(strict_types=1);

namespace Strands\Models;

/** @internal One CRC-validated AWS event stream frame. */
final readonly class AwsEventStreamFrame
{
    public const int MAX_PAYLOAD_BYTES = 24 * 1024 * 1024;
    public const int MAX_HEADER_BYTES = 128 * 1024;

    /** @param array<string, bool|int|string> $headers */
    public function __construct(public array $headers, public string $payload)
    {
    }
}
