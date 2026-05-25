<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Agent;

use Generator;
use Strands\Agent\Agent as StandardAgent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiToolResultEvent;
use Strands\Experimental\Bidi\Types\BidiToolStreamEvent;
use Strands\Experimental\Hooks\BidiAfterToolCallEvent;
use Strands\Experimental\Hooks\BidiBeforeToolCallEvent;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Models\StreamOptions;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolStreamEvent;

final class ToolExecutor
{
    /** @return Generator<int, BidiOutputEvent, mixed, ToolResultBlock> */
    public function stream(
        BidiAgent $agent,
        ToolUseBlock $toolUse,
        StateStore $invocationState,
    ): Generator {
        $selectedTool = $agent->toolRegistry()->get($toolUse->name);
        $beforeEvent = new BidiBeforeToolCallEvent(
            $agent,
            $selectedTool,
            $toolUse,
            $invocationState->all(),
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
        $invocationState->replace($beforeEvent->invocationState);

        if ($beforeEvent->cancelTool !== false) {
            $message = is_string($beforeEvent->cancelTool)
                ? $beforeEvent->cancelTool
                : "tool cancelled by user";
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
                    $this->contextAgent($agent),
                    $invocationState,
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

    private function contextAgent(BidiAgent $agent): StandardAgent
    {
        $model = new class ($agent->model()->config()) extends Model {
            /** @param array<string, mixed> $config */
            public function __construct(array $config)
            {
                parent::__construct($config);
            }

            public function stream(
                array $messages,
                ?StreamOptions $options = null,
            ): iterable {
                return [];
            }
        };
        $config = new AgentConfig(
            model: $model,
            messages: $agent->messages(),
            tools: $agent->toolRegistry()->all(),
            systemPrompt: $agent->systemPrompt(),
            name: $agent->name,
            id: $agent->id,
            description: $agent->description,
        );

        $reflection = new \ReflectionClass(StandardAgent::class);
        /** @var StandardAgent $contextAgent */
        $contextAgent = $reflection->newInstanceWithoutConstructor();
        $this->setAgentProperty($contextAgent, "config", $config);
        $this->setAgentProperty($contextAgent, "model", $model);
        $this->setAgentProperty(
            $contextAgent,
            "toolRegistry",
            $agent->toolRegistry(),
        );
        $this->setAgentProperty($contextAgent, "messages", $agent->messages());
        $this->setAgentProperty(
            $contextAgent,
            "systemPrompt",
            $agent->systemPrompt(),
        );
        $this->setAgentProperty(
            $contextAgent,
            "appState",
            new StateStore($agent->state),
        );
        $this->setAgentProperty($contextAgent, "modelState", new StateStore());

        return $contextAgent;
    }

    private function setAgentProperty(
        StandardAgent $agent,
        string $property,
        mixed $value,
    ): void {
        $reflectionProperty = new \ReflectionProperty(
            StandardAgent::class,
            $property,
        );
        $reflectionProperty->setValue($agent, $value);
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
        BidiAgent $agent,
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
