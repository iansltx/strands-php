<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use InvalidArgumentException;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;

/**
 * Tool for pausing the agent loop and surfacing a message to the user.
 *
 * Provides make() (a factory for customized handoff tools) and default() (the
 * default instance). The tool shims onto the SDK's interrupt primitive via
 * ToolContext::interrupt, throwing InterruptException on the first invocation
 * and halting the agent loop with stop reason "interrupt". The message is
 * surfaced as the interrupt's reason field in AgentResult::interrupts; the agent
 * resumes when the caller passes back an interrupt response, and the human's
 * reply is returned as the tool result.
 *
 * The raised interrupt's name is always self::HANDOFF_INTERRUPT_NAME, held
 * constant even when the tool is renamed via make(name: ...), so consumers can
 * reliably match handoff interrupts in AgentResult::interrupts.
 */
final class HandoffToUser
{
    /** Stable name reported on the raised interrupt (Interrupt::name). */
    public const HANDOFF_INTERRUPT_NAME = 'strands:handoff-to-user';

    /** Description for the handoff_to_user tool. */
    public const DEFAULT_DESCRIPTION =
        'Ask the user a question and wait for their answer. Use it only when you cannot proceed '
        . 'without confirmation, approval, or information that only the user has. Do not call it to '
        . "deliver a final answer or to report progress. The user's reply is returned as the tool result.";

    /**
     * Create a handoff tool that pauses the agent loop and surfaces a message to the user.
     *
     * Returns a tool that suspends the agent loop on first call and returns the
     * human's response on resume.
     */
    public static function make(string $name = 'handoff_to_user', ?string $description = null): Tool
    {
        return new FunctionTool(
            $name,
            $description ?? self::DEFAULT_DESCRIPTION,
            [
                'type' => 'object',
                'properties' => [
                    'message' => [
                        'type' => 'string',
                        'description' => 'The message to surface to the user.',
                    ],
                ],
                'required' => ['message'],
            ],
            static function (array $input, ToolContext $context): mixed {
                $message = $input['message'] ?? null;
                if (!is_string($message)) {
                    throw new InvalidArgumentException(
                        sprintf('`message` must be a string, got %s', get_debug_type($message)),
                    );
                }
                if (trim($message) === '') {
                    throw new InvalidArgumentException('`message` must not be empty');
                }

                return $context->interrupt(self::HANDOFF_INTERRUPT_NAME, reason: $message);
            },
        );
    }

    /**
     * Default handoff tool. Pauses the agent loop and surfaces a message to the user.
     */
    public static function default(): Tool
    {
        return self::make();
    }
}
