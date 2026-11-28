<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Generator;
use Strands\Agent\Agent;
use Strands\Agent\AgentResult;
use Strands\Agent\InvocationContext;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Snapshot;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Metrics;
use Strands\Models\Usage;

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

        if ($result->stopReason === StopReason::Interrupt) {
            return MultiAgentStatus::Interrupted;
        }

        if ($result->stopReason === StopReason::Cancelled) {
            return $result->cancelSignalSet ? MultiAgentStatus::Failed : MultiAgentStatus::Completed;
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

    /**
     * Usage accumulated by a single node result.
     *
     * Nested orchestrators that expose their own accounting contribute it; other
     * orchestrators contribute zero usage rather than blocking accumulation.
     */
    public static function resultUsage(
        AgentResult|MultiAgentRunResult $result,
    ): Usage {
        if ($result instanceof AgentResult) {
            return $result->metrics->accumulatedUsage;
        }

        if ($result instanceof GraphRunResult) {
            return $result->accumulatedUsage();
        }

        return new Usage();
    }

    /**
     * Metrics accumulated by a single node result.
     *
     * Mirrors upstream `_accumulate_metrics`, which sums `latencyMs` across the node
     * and every child it ran.
     */
    public static function resultMetrics(
        AgentResult|MultiAgentRunResult $result,
    ): Metrics {
        if ($result instanceof AgentResult) {
            return $result->metrics->accumulatedMetrics;
        }

        if ($result instanceof GraphRunResult) {
            return $result->accumulatedMetrics();
        }

        return new Metrics(0.0);
    }

    /**
     * Number of agent executions a node result accounts for.
     *
     * Upstream uses the event-loop cycle count of the node and its children.
     */
    public static function resultExecutionCount(
        AgentResult|MultiAgentRunResult $result,
    ): int {
        if ($result instanceof AgentResult) {
            return $result->metrics->cycleCount;
        }

        if ($result instanceof GraphRunResult) {
            return $result->executionCount;
        }

        return 0;
    }

    /**
     * Add a node's usage into a running total.
     *
     * Cached token counters are summed rather than dropped: each node reports a
     * disjoint slice where the provider total already includes the cache read/write
     * tokens, so the aggregated totals only reconcile when they are accumulated.
     * Counters that neither side reports stay absent instead of materializing as 0,
     * and a slice without a provider total never lends the running total one.
     */
    public static function accumulateUsage(Usage $target, Usage $source): Usage
    {
        if ($target->isEmpty()) {
            return $source;
        }

        return $target->plus($source);
    }

    public static function accumulateMetrics(
        Metrics $target,
        Metrics $source,
    ): Metrics {
        return new Metrics($target->latencyMs + $source->latencyMs);
    }

    /** @param array<string, mixed> $usageData */
    public static function usageFromArray(array $usageData): Usage
    {
        return new Usage(
            inputTokens: (int) ($usageData["inputTokens"] ?? 0),
            outputTokens: (int) ($usageData["outputTokens"] ?? 0),
            cacheReadInputTokens: isset($usageData["cacheReadInputTokens"])
                ? (int) $usageData["cacheReadInputTokens"]
                : null,
            cacheWriteInputTokens: isset($usageData["cacheWriteInputTokens"])
                ? (int) $usageData["cacheWriteInputTokens"]
                : null,
        );
    }

    /** @param array<string, mixed> $metricsData */
    public static function metricsFromArray(array $metricsData): Metrics
    {
        return new Metrics((float) ($metricsData["latencyMs"] ?? 0));
    }

    /**
     * Resolve the invocation state for an orchestrator run.
     *
     * @param array<string, mixed> $invocationState
     * @return array<string, mixed>
     */
    public static function mergeInvocationState(
        ?InvokeOptions $options,
        array $invocationState,
    ): array {
        if ($invocationState !== []) {
            return $invocationState;
        }

        return $options === null ? [] : $options->invocationState;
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
            limits: $options?->limits,
            cancellationSignal: $options?->cancellationSignal,
            idempotencyToken: $options?->idempotencyToken,
            invocationContext: $options?->invocationContext,
        );
    }

    /** Open one request for the graph or swarm and forward it to all members. */
    public static function sharedRequestOptions(?InvokeOptions $options): InvokeOptions
    {
        return new InvokeOptions(
            tools: $options?->tools,
            toolChoice: $options?->toolChoice,
            structuredOutputSchema: $options?->structuredOutputSchema,
            invocationState: $options->invocationState ?? [],
            structuredOutputPrompt: $options?->structuredOutputPrompt,
            useNativeStructuredOutput: $options->useNativeStructuredOutput ?? true,
            cancellationSignal: $options?->cancellationSignal,
            idempotencyToken: $options?->idempotencyToken,
            invocationContext: InvocationContext::resolve($options?->limits, $options?->invocationContext),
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
