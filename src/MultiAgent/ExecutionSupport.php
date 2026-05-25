<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Generator;
use Strands\Agent\Agent;
use Strands\Agent\AgentResult;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Snapshot;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;

final class ExecutionSupport
{
    public static function executorId(
        Agent|MultiAgentOrchestrator $executor,
    ): string {
        return $executor->id();
    }

    public static function executorName(
        Agent|MultiAgentOrchestrator $executor,
    ): string {
        return $executor->name();
    }

    public static function executorDescription(
        Agent|MultiAgentOrchestrator $executor,
    ): ?string {
        return $executor->description();
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public static function execute(
        Agent|MultiAgentOrchestrator $executor,
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): AgentResult|MultiAgentRunResult {
        if ($executor instanceof Agent) {
            return $executor->invoke($input, $options);
        }

        return $executor->run($input, $options);
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, AgentResult|MultiAgentRunResult>
     */
    public static function stream(
        Agent|MultiAgentOrchestrator $executor,
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        if ($executor instanceof Agent) {
            return yield from $executor->stream($input, $options);
        }

        return yield from $executor->stream($input, $options);
    }

    public static function resultStatus(
        AgentResult|MultiAgentRunResult $result,
    ): MultiAgentStatus {
        if ($result instanceof MultiAgentRunResult) {
            return $result->status();
        }

        if (
            in_array(
                $result->stopReason,
                [StopReason::Cancelled, StopReason::Interrupt],
                true,
            )
        ) {
            return MultiAgentStatus::Interrupted;
        }

        if (
            in_array(
                $result->stopReason,
                [
                    StopReason::ContentFiltered,
                    StopReason::Error,
                    StopReason::GuardrailIntervened,
                    StopReason::MaxTokens,
                    StopReason::StopSequence,
                    StopReason::ModelContextWindowExceeded,
                ],
                true,
            )
        ) {
            return MultiAgentStatus::Failed;
        }

        return MultiAgentStatus::Completed;
    }

    public static function resultText(
        AgentResult|MultiAgentRunResult $result,
    ): string {
        if ($result instanceof AgentResult) {
            return $result->text();
        }

        return $result->text();
    }

    /** @return list<mixed> */
    public static function resultInterrupts(
        AgentResult|MultiAgentRunResult $result,
    ): array {
        if ($result instanceof AgentResult) {
            return $result->interrupts;
        }

        return $result->interrupts();
    }

    /** @return list<AgentResult> */
    public static function flattenAgentResults(
        AgentResult|MultiAgentRunResult $result,
    ): array {
        if ($result instanceof AgentResult) {
            return [$result];
        }

        return $result->agentResults();
    }

    /** @param list<mixed> $interrupts */
    public static function syntheticAgentResult(
        string $text,
        MultiAgentStatus $status = MultiAgentStatus::Completed,
        array $interrupts = [],
    ): AgentResult {
        $stopReason = match ($status) {
            MultiAgentStatus::Interrupted => StopReason::Interrupt,
            MultiAgentStatus::Failed => StopReason::Error,
            default => StopReason::EndTurn,
        };
        $message = Message::assistant($text);

        return new AgentResult(
            lastMessage: $message,
            stopReason: $stopReason,
            messages: [$message],
            interrupts: $interrupts,
        );
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public static function inputToText(string|ContentBlock|array $input): string
    {
        if (is_string($input)) {
            return $input;
        }

        if ($input instanceof TextBlock) {
            return $input->text;
        }

        if ($input instanceof JsonBlock) {
            return self::jsonEncode($input->json);
        }

        if ($input instanceof ToolUseBlock) {
            return self::jsonEncode($input->toArray());
        }

        if ($input instanceof ContentBlock) {
            return self::jsonEncode($input->toArray());
        }

        $messageText = Message::user($input)->text();
        if ($messageText !== "") {
            return $messageText;
        }

        $parts = [];
        foreach ($input as $item) {
            if ($item instanceof TextBlock) {
                $parts[] = $item->text;
                continue;
            }

            if ($item instanceof JsonBlock) {
                $parts[] = self::jsonEncode($item->json);
                continue;
            }

            if ($item instanceof ToolUseBlock) {
                $parts[] = self::jsonEncode($item->toArray());
                continue;
            }

            if ($item instanceof ContentBlock) {
                $parts[] = self::jsonEncode($item->toArray());
                continue;
            }

            if (is_array($item)) {
                $parts[] = self::jsonEncode($item);
            }
        }

        return implode(
            "\n",
            array_values(
                array_filter(
                    $parts,
                    static fn(string $part): bool => $part !== "",
                ),
            ),
        );
    }

    public static function snapshot(
        Agent|MultiAgentOrchestrator $executor,
    ): ?Snapshot {
        if ($executor instanceof Agent) {
            return $executor->takeSnapshot();
        }

        return null;
    }

    public static function restoreSnapshot(
        Agent|MultiAgentOrchestrator $executor,
        ?Snapshot $snapshot,
    ): void {
        if ($executor instanceof Agent && $snapshot instanceof Snapshot) {
            $executor->loadSnapshot($snapshot);
        }
    }

    /** @param list<mixed> $tools */
    public static function mergeOptionsWithTools(
        Agent|MultiAgentOrchestrator $executor,
        ?InvokeOptions $options,
        array $tools,
    ): ?InvokeOptions {
        if ($tools === [] || !$executor instanceof Agent) {
            return $options;
        }

        $baseTools = $options->tools ?? $executor->toolRegistry()->all();
        $existingNames = [];
        foreach ($baseTools as $tool) {
            if (is_object($tool) && method_exists($tool, "name")) {
                $name = $tool->name();
                if (is_string($name)) {
                    $existingNames[$name] = true;
                }
            }
        }

        $mergedTools = $baseTools;
        foreach ($tools as $tool) {
            if (is_object($tool) && method_exists($tool, "name")) {
                $name = $tool->name();
                if (is_string($name) && isset($existingNames[$name])) {
                    continue;
                }
                if (is_string($name)) {
                    $existingNames[$name] = true;
                }
            }

            $mergedTools[] = $tool;
        }

        return new InvokeOptions(
            tools: $mergedTools,
            toolChoice: $options?->toolChoice,
            structuredOutputSchema: $options?->structuredOutputSchema,
            invocationState: $options->invocationState ?? [],
            structuredOutputPrompt: $options?->structuredOutputPrompt,
            useNativeStructuredOutput: $options === null
                ? true
                : $options->useNativeStructuredOutput,
        );
    }

    private static function jsonEncode(mixed $value): string
    {
        $encoded = json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return $encoded === false ? "" : $encoded;
    }
}
