<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Agent;

use Generator;
use Strands\Agent\StateStore;
use Strands\Bidi\Agent\LocalBidiAgent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiToolResultEvent;
use Strands\Experimental\Bidi\Types\BidiToolStreamEvent;
use Strands\Experimental\Hooks\BidiAfterToolCallEvent;
use Strands\Experimental\Hooks\BidiBeforeToolCallEvent;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolStreamEvent;

final class ToolExecutor
{
    /** @return Generator<int, BidiOutputEvent, mixed, ToolResultBlock> */
    public function stream(
        LocalBidiAgent $agent,
        ToolUseBlock $toolUse,
        StateStore $invocationState,
    ): Generator {
        $selectedTool = $agent->toolRegistry()->get($toolUse->name);
        $originalState = $invocationState->all();
        $beforeEvent = new BidiBeforeToolCallEvent(
            $agent,
            $selectedTool,
            $toolUse,
            $originalState,
        );
        $interrupts = $agent->dispatch($beforeEvent);
        if ($interrupts !== []) {
            $result = $this->afterHooks(
                agent: $agent,
                selectedTool: $selectedTool,
                toolUse: $toolUse,
                invocationState: $invocationState,
                result: $this->errorResult(
                    $toolUse,
                    "Error: tool interrupts are not supported in bidi.",
                ),
            );
            yield new BidiToolResultEvent($result);

            return $result;
        }

        $selectedTool = $beforeEvent->selectedTool;
        $toolUse = $beforeEvent->toolUse;
        foreach (array_diff_key($originalState, $beforeEvent->invocationState) as $key => $_) {
            $invocationState->delete($key);
        }
        foreach ($beforeEvent->invocationState as $key => $value) {
            if (!array_key_exists($key, $originalState) || $value !== $originalState[$key]) {
                $invocationState->set($key, $value);
            }
        }

        if ($beforeEvent->cancelTool !== false || $agent->isCancelled()) {
            $message = is_string($beforeEvent->cancelTool)
                ? $beforeEvent->cancelTool
                : ($agent->isCancelled() ? 'Tool execution cancelled' : "tool cancelled by user");
            $result = $this->afterHooks(
                agent: $agent,
                selectedTool: $selectedTool,
                toolUse: $toolUse,
                invocationState: $invocationState,
                result: $this->errorResult($toolUse, $message),
                cancelMessage: $message,
            );
            yield new BidiToolResultEvent($result);

            return $result;
        }

        if (!$selectedTool instanceof Tool) {
            $error = new \RuntimeException(
                sprintf("Unknown tool: %s", $toolUse->name),
            );
            $result = $this->afterHooks(
                agent: $agent,
                selectedTool: null,
                toolUse: $toolUse,
                invocationState: $invocationState,
                result: $this->errorResult(
                    $toolUse,
                    "Error: Unknown tool " . $toolUse->name,
                ),
                exception: $error,
            );
            yield new BidiToolResultEvent($result, $error);

            return $result;
        }

        try {
            $generator = $selectedTool->stream(
                new ToolContext(
                    $toolUse,
                    $agent,
                    $invocationState,
                    $agent->currentCancellationSignal(),
                ),
            );
            foreach ($generator as $toolEvent) {
                if ($toolEvent instanceof ToolStreamEvent) {
                    yield new BidiToolStreamEvent($toolUse, $toolEvent->data);
                }
            }

            $result = $generator->getReturn();
            $result = $this->afterHooks(
                agent: $agent,
                selectedTool: $selectedTool,
                toolUse: $toolUse,
                invocationState: $invocationState,
                result: $result,
            );
            yield new BidiToolResultEvent($result, $result->error);

            return $result;
        } catch (\Throwable $exception) {
            $result = $this->afterHooks(
                agent: $agent,
                selectedTool: $selectedTool,
                toolUse: $toolUse,
                invocationState: $invocationState,
                result: $this->errorResult(
                    $toolUse,
                    "Error: " . $exception->getMessage(),
                    $exception,
                ),
                exception: $exception,
            );
            yield new BidiToolResultEvent($result, $exception);

            return $result;
        }
    }

    private function errorResult(
        ToolUseBlock $toolUse,
        string $message,
        ?\Throwable $exception = null,
    ): ToolResultBlock {
        return new ToolResultBlock(
            toolUseId: $toolUse->toolUseId,
            status: "error",
            content: [new TextBlock($message)],
            error: $exception,
        );
    }

    private function afterHooks(
        LocalBidiAgent $agent,
        ?Tool $selectedTool,
        ToolUseBlock $toolUse,
        StateStore $invocationState,
        ToolResultBlock $result,
        ?\Throwable $exception = null,
        ?string $cancelMessage = null,
    ): ToolResultBlock {
        $afterEvent = new BidiAfterToolCallEvent(
            agent: $agent,
            selectedTool: $selectedTool,
            toolUse: $toolUse,
            invocationState: $invocationState->all(),
            result: $result,
            exception: $exception,
            cancelMessage: $cancelMessage,
        );
        $interrupts = $agent->dispatch($afterEvent);
        if ($interrupts !== []) {
            return $this->errorResult(
                $toolUse,
                "Error: tool interrupts are not supported in bidi.",
            );
        }

        return $afterEvent->result;
    }
}
