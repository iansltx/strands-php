<?php

declare(strict_types=1);

namespace Strands\A2A;

/**
 * JSON-RPC "invalid params" violation raised by A2A request validation.
 *
 * Mirrors upstream a2a's InvalidParamsError: malformed or out-of-contract request payloads are
 * rejected before the agent runs, so a rejected interrupt resume leaves the parked interrupt
 * untouched.
 */
final class InvalidParamsException extends \InvalidArgumentException
{
}
