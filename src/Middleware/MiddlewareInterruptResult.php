<?php

declare(strict_types=1);

namespace Strands\Middleware;

use Strands\Interrupt\Interrupt;

/**
 * Value returned by a middleware ``interrupt()`` when the agent resumes.
 *
 * Wrapping the response (rather than returning it bare) mirrors the TypeScript SDK and
 * leaves room to add fields later without breaking callers.
 */
final readonly class MiddlewareInterruptResult
{
    public function __construct(public mixed $response)
    {
    }
}
