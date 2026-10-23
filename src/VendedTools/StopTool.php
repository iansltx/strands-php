<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Generator;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

final readonly class StopTool implements Tool
{
    public const int DEFAULT_MAX_MESSAGE_LENGTH = 4096;
    public const string DEFAULT_MESSAGE = 'Agent loop stopped.';
    public const string DEFAULT_STOP_DESCRIPTION =
        'Gracefully ends the agent loop when the task is complete. '
        . 'Call this tool once with an optional final message when no further work is needed. '
        . 'This is a cooperative stop, not an abort: any tools already requested in this turn still run.';

    private FunctionTool $inner;

    public function __construct(
        int $maxMessageLength = self::DEFAULT_MAX_MESSAGE_LENGTH,
        string $name = 'stop',
        ?string $description = null,
    ) {
        if ($maxMessageLength <= 0) {
            throw new \InvalidArgumentException('maxMessageLength must be a positive integer.');
        }
        $this->inner = new FunctionTool(
            $name,
            $description ?? self::DEFAULT_STOP_DESCRIPTION,
            [
                'type' => 'object',
                'properties' => [
                    'message' => [
                        'type' => ['string', 'null'],
                        'default' => null,
                        'description' => 'Optional final message describing why the loop is ending.',
                    ],
                ],
            ],
            static function (array $input, ToolContext $context) use ($maxMessageLength): string {
                $message = $input['message'] ?? null;
                if ($message === null || $message === '') {
                    $message = self::DEFAULT_MESSAGE;
                } elseif (!is_string($message)) {
                    throw new \InvalidArgumentException('`message` must be a string.');
                } elseif (mb_strlen($message, 'UTF-8') > $maxMessageLength) {
                    throw new \InvalidArgumentException(sprintf(
                        '`message` length exceeds the maximum of %d characters',
                        $maxMessageLength,
                    ));
                }
                $context->agent->cancel(message: $message, afterCurrentTools: true);

                return $message;
            },
        );
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function description(): string
    {
        return $this->inner->description();
    }

    public function spec(): ToolSpec
    {
        return $this->inner->spec();
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        return yield from $this->inner->stream($context);
    }
}
