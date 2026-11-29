<?php

/**
 * Derived from harness-py/src/strands_harness/tools/programmatic_tool_caller.py (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Harness\Tools;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use Generator;
use Strands\Agent\Agent;
use Strands\Agent\StateStore;
use Strands\Exceptions\ToolException;
use Strands\Interrupt\InterruptState;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Runtime\AmpCancellationSignal;
use Strands\Runtime\CancellationBridge;
use Strands\Support\Json;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

/** Executes an isolated Python program with explicitly bound callbacks to the agent's tools. */
final readonly class ProgrammaticToolCaller implements Tool
{
    public const string NAME = 'programmatic_tool_caller';
    public const string DESCRIPTION = 'Run Python in an isolated environment to chain, loop over, filter, or parallelize tool calls. '
        . 'Call tools as async functions with keyword arguments, for example await read(path="file.txt"). '
        . 'Only print() output is returned to the conversation.';
    public const float DEFAULT_TIMEOUT = 900;

    private FunctionTool $tool;

    /** @param list<string>|null $allowedTools */
    public function __construct(
        private ?array $allowedTools = null,
        private ?float $timeout = self::DEFAULT_TIMEOUT,
        private ProgrammaticRuntime $runtime = new MontyRuntime(),
        string $name = self::NAME,
        string $description = self::DESCRIPTION,
    ) {
        if ($timeout !== null && ($timeout <= 0 || !is_finite($timeout))) {
            throw new \InvalidArgumentException('Programmatic tool timeout must be positive and finite or null.');
        }
        $this->tool = new FunctionTool($name, $description, ['type' => 'object', 'required' => ['code'], 'properties' => [
            'code' => ['type' => 'string', 'description' => 'Python code. Use await tool_name(key=value) to call tools.'],
        ]], $this->execute(...));
    }

    public function name(): string
    {
        return $this->tool->name();
    }

    public function description(): string
    {
        return $this->tool->description();
    }

    public function spec(): ToolSpec
    {
        return $this->tool->spec();
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        return yield from $this->tool->stream($context);
    }

    /** @param array<string, mixed> $input */
    private function execute(array $input, ToolContext $context): string
    {
        $code = $input['code'] ?? null;
        if (!is_string($code) || !$context->agent instanceof Agent) {
            throw new ToolException('The programmatic tool caller requires Python code and a local agent context.');
        }
        $agent = $context->agent;
        $tools = $this->availableTools($agent);
        $lookup = self::externalLookup(array_keys($tools));
        $permit = static fn (Tool $tool): bool => !$tool instanceof self && isset($tools[$tool->name()]);
        $parent = $context->cancellationSignal ?? $agent->currentCancellationSignal();
        $bridge = $parent === null ? null : new CancellationBridge($parent);
        $cancellation = $bridge?->cancellation();
        if ($this->timeout !== null) {
            $deadline = new TimeoutCancellation($this->timeout);
            $cancellation = $cancellation === null ? $deadline : new CompositeCancellation($cancellation, $deadline);
        }
        try {
            return $this->runtime->run($code, array_keys($lookup), static function (
                string $name,
                array $arguments,
                Cancellation $task
            ) use (
                $lookup,
                $agent,
                $context,
                $permit,
            ): mixed {
                $registeredName = $lookup[$name] ?? throw new ToolException('The requested tool was not exposed to the program.');
                $use = new ToolUseBlock($registeredName, 'programmatic-' . bin2hex(random_bytes(8)), $arguments);
                $result = $agent->executeNestedTool(new ToolContext(
                    $use,
                    $agent,
                    new StateStore($context->invocationState->all()),
                    new AmpCancellationSignal($task),
                    new InterruptState(),
                    $context->invocationContext,
                ), $permit);

                return self::value($registeredName, $result);
            }, $cancellation);
        } catch (CancelledException $error) {
            $message = $parent?->isCancelled() || $this->timeout === null ? 'Execution cancelled.'
                : sprintf('Execution error: timed out after %g seconds.', $this->timeout);
            throw new ToolException($message, previous: $error);
        } finally {
            $bridge?->close();
        }
    }

    /** @return array<string, Tool> */
    private function availableTools(Agent $agent): array
    {
        $available = [];
        foreach ($agent->toolRegistry()->all() as $tool) {
            $name = $tool->name();
            if (!$tool instanceof self && ($this->allowedTools === null || in_array($name, $this->allowedTools, true))) {
                $available[$name] = $tool;
            }
        }

        return $available;
    }

    /**
     * @param list<string> $names
     * @return array<string, string>
     */
    private static function externalLookup(array $names): array
    {
        $lookup = [];
        $aliases = [];
        foreach ($names as $name) {
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1) {
                $lookup[$name] = $name;
                continue;
            }
            $alias = preg_replace('/[^A-Za-z0-9_]/', '_', $name) ?? '';
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $alias) === 1) {
                $aliases[$alias][] = $name;
            }
        }
        foreach ($aliases as $alias => $targets) {
            if (count($targets) === 1 && !isset($lookup[$alias])) {
                $lookup[$alias] = $targets[0];
            }
        }

        return $lookup;
    }

    private static function value(string $name, ToolResultBlock $result): mixed
    {
        $content = [];
        foreach ($result->content as $block) {
            if ($block instanceof TextBlock) {
                $content[] = $block->text;
            } elseif ($block instanceof JsonBlock) {
                $content[] = Json::encode($block->json);
            }
        }
        $text = implode("\n", $content);
        if ($result->status === 'error') {
            throw new ToolException(sprintf('Tool "%s" error: %s', $name, $text === '' ? 'Unknown error' : $text), previous: $result->error);
        }
        $single = count($result->content) === 1 ? $result->content[0] : null;
        if ($single instanceof JsonBlock) {
            return $single->json;
        }
        if ($single instanceof TextBlock && in_array($text[0] ?? '', ['[', '{'], true)) {
            try {
                return json_decode($text, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $text;
            }
        }

        return $text;
    }
}
