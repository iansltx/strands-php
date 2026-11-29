<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Amp\Cancellation;
use Psr\Http\Message\RequestInterface;

interface JsonTransport
{
    public function connect(RequestInterface $request, ?Cancellation $cancellation = null): void;

    /** @param array<string, mixed> $event */
    public function send(array $event): void;

    /** @return array<string, mixed>|null A null event indicates a closed connection. */
    public function receive(?Cancellation $cancellation = null): ?array;

    public function close(): void;
}
