<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

use Strands\Experimental\Bidi\Types\BidiOutputEvent;

interface BidiTransport
{
    /** @param array<string, mixed> $context */
    public function connect(array $context): string;

    public function close(): void;

    /** @param array<string, mixed> $payload */
    public function send(array $payload): void;

    /** @return iterable<array<string, mixed>|BidiOutputEvent|\Throwable> */
    public function receive(): iterable;
}
