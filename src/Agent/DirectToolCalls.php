<?php

declare(strict_types=1);

namespace Strands\Agent;

use Generator;
use Strands\Exceptions\ToolException;
use Strands\Interrupt\InterruptState;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolStreamEvent;

/** @internal */
final class DirectToolCalls
{
    /** @param array<string, mixed> $input */
    public static function value(LocalAgent $agent, string $name, array $input, bool $record): mixed
    {
        $result = self::result($agent, $name, $input, $record);
        if ($result->status === 'error') {
            $message = $result->content[0] ?? null;
            throw new ToolException($message instanceof TextBlock ? $message->text : 'Tool call failed.', 0, $result->error);
        }

        if (count($result->content) !== 1) {
            return $result->content;
        }

        $block = $result->content[0];
        return match (true) {
            $block instanceof TextBlock => $block->text,
            $block instanceof JsonBlock => $block->json,
            default => $block,
        };
    }

    /** @param array<string, mixed> $input */
    public static function result(LocalAgent $agent, string $name, array $input, bool $record): ToolResultBlock
    {
        $stream = $agent->streamTool($name, $input, $record);
        foreach ($stream as $_event) {
        }

        return $stream->getReturn();
    }

    /**
     * @param array<string, mixed> $input
     * @param null|callable(ToolUseBlock, ToolResultBlock): void $record
     * @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock>
     */
    public static function stream(
        LocalAgent $agent,
        string $name,
        array $input,
        ?InterruptState $interrupts = null,
        ?callable $record = null,
    ): Generator {
        $registry = $agent->toolRegistry();
        $tool = $registry->get($name) ?? $registry->get(str_replace('_', '-', $name));
        if ($tool === null) {
            throw new ToolException(sprintf('Unknown tool "%s".', $name));
        }

        $toolUse = new ToolUseBlock($tool->name(), bin2hex(random_bytes(8)), $input);
        $stream = $tool->stream(new ToolContext($toolUse, $agent, new StateStore(), interruptState: $interrupts));
        foreach ($stream as $event) {
            if ($event instanceof ToolStreamEvent) {
                yield $event;
            }
        }
        $result = $stream->getReturn();
        if ($record !== null) {
            $record($toolUse, $result);
        }

        return $result;
    }
}
