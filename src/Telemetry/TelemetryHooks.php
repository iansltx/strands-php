<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Hooks\AfterEventLoopCycleEvent;
use Strands\Hooks\BeforeEventLoopCycleEvent;
use Strands\Hooks\HookOrder;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Hooks\HookProvider;
use Strands\Hooks\HookRegistry;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\Usage;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

final class TelemetryHooks implements HookProvider
{
    /** @var \WeakMap<\Strands\Agent\Agent, TelemetryHookState> */
    private \WeakMap $states;

    public function __construct(private readonly Telemetry $telemetry)
    {
        $this->states = new \WeakMap();
    }

    public function registerHooks(HookRegistry $registry): void
    {
        $registry->add(BeforeEventLoopCycleEvent::class, function (object $event): void {
            if (!$event instanceof BeforeEventLoopCycleEvent) {
                return;
            }
            $state = $this->states[$event->agent] ??= new TelemetryHookState();
            $attributes = $this->attributes('execute_event_loop_cycle');
            $attributes['event_loop.cycle_id'] = $event->cycleId;
            $attributes['gen_ai.input.messages'] = $this->messages('gen_ai.input.messages', $event->messages);
            $state->start('cycle', $this->telemetry->startSpan('execute_event_loop_cycle', $attributes));
        }, HookOrder::SDK_FIRST);
        $registry->add(AfterEventLoopCycleEvent::class, function (object $event): void {
            if (!$event instanceof AfterEventLoopCycleEvent) {
                return;
            }
            $state = $this->states[$event->agent] ?? null;
            $span = $state->spans['cycle'] ?? null;
            if ($state === null || $span === null) {
                return;
            }
            try {
                if ($event->message !== null) {
                    $span->setAttribute('gen_ai.output.messages', $this->messages('gen_ai.output.messages', $event->message));
                }
                if ($event->toolResult !== null) {
                    $span->setAttribute('tool.result', $this->messages('gen_ai.input.messages', $event->toolResult));
                }
                if ($event->error !== null) {
                    $span->recordException($event->error);
                }
            } finally {
                $state->finish('cycle');
            }
        }, HookOrder::SDK_LAST);
        $registry->add(BeforeInvocationEvent::class, function (object $event): void {
            if (!$event instanceof BeforeInvocationEvent) {
                return;
            }
            $state = new TelemetryHookState($this->states[$event->agent] ?? null);
            $this->states[$event->agent] = $state;
            $attributes = $this->attributes('invoke_agent');
            $attributes['gen_ai.agent.name'] = $event->agent->name();
            $attributes['gen_ai.agent.id'] = $event->agent->id();
            $attributes['gen_ai.request.model'] = $event->agent->model()->modelId();
            $toolNames = $event->agent->toolNames();
            if ($toolNames !== []) {
                $attributes['gen_ai.agent.tools'] = Json::encode($toolNames);
            }
            if ($this->telemetry->config->includeToolDefinitions && $toolNames !== []) {
                $attributes['gen_ai.tool.definitions'] = $this->toolDefinitions($event->agent->toolRegistry()->specs());
            }
            $systemInstructions = ContentParts::systemInstructions($event->agent->systemPrompt());
            if ($systemInstructions !== null) {
                $attributes['gen_ai.system_instructions'] =
                    $this->telemetry->config->redact('gen_ai.system_instructions', $systemInstructions);
            }
            $state->start('agent', $this->telemetry->startSpan('invoke_agent', $attributes));
        });
        $registry->add(AfterInvocationEvent::class, function (object $event): void {
            if (!$event instanceof AfterInvocationEvent) {
                return;
            }
            $state = $this->states[$event->agent] ?? null;
            if ($state === null) {
                return;
            }
            try {
                $span = $state->spans['agent'] ?? null;
                if ($span !== null && $event->result !== null) {
                    $span->setAttribute('gen_ai.output.messages', $this->messages('gen_ai.output.messages', $event->message, $event->result->stopReason));
                    $endpoint = getenv('OTEL_EXPORTER_OTLP_ENDPOINT');
                    if (is_string($endpoint) && str_contains(strtolower($endpoint), 'langfuse')) {
                        $span->setAttribute('langfuse.observation.type', 'span');
                    }
                    $config = $this->telemetry->config;
                    if (!$config->usageOnModelSpansOnly) {
                        $metrics = $event->result->metrics;
                        $usage = $config->useLatestInvocationTokens
                            ? ($metrics->latestAgentInvocation()->usage ?? new Usage()) : $metrics->accumulatedUsage;
                        TelemetryUsage::record($span, $usage, $config->latestGenAiConventions);
                    }
                }
                $cancellationType = $this->cancellationType($event);
                foreach (array_reverse($state->spans, true) as $key => $active) {
                    if ($event->error !== null) {
                        $active->recordException($event->error);
                    }
                    if ($key === 'agent' && $cancellationType !== null) {
                        // Cancelled invocations end the agent trace span without an error marker,
                        // mirroring upstream end_span_with_cancellation on BaseException aborts.
                        SpanCancellation::endWithCancellation($active, $cancellationType);
                        continue;
                    }
                    $active->end();
                }
            } finally {
                $state->detach();
                if ($state->parent !== null) {
                    $this->states[$event->agent] = $state->parent;
                } else {
                    unset($this->states[$event->agent]);
                }
            }
        });
        $registry->add(BeforeModelCallEvent::class, function (object $event): void {
            if (!$event instanceof BeforeModelCallEvent) {
                return;
            }
            $state = $this->states[$event->agent] ??= new TelemetryHookState();
            $attributes = $this->attributes('chat');
            $model = $event->model ?? $event->agent->model();
            $attributes['gen_ai.request.model'] = $model->modelId();
            $attributes['gen_ai.input.messages'] = $this->messages('gen_ai.input.messages', $event->messages);
            $state->start('chat', $this->telemetry->startChatSpan($model, $attributes));
        });
        $registry->add(AfterModelCallEvent::class, function (object $event): void {
            if (!$event instanceof AfterModelCallEvent) {
                return;
            }
            $state = $this->states[$event->agent] ?? null;
            $span = $state?->spans['chat'] ?? null;
            if ($span === null) {
                return;
            }
            try {
                if ($event->message !== null) {
                    $span->setAttribute('gen_ai.output.messages', $this->messages('gen_ai.output.messages', $event->message, $event->stopReason));
                }
                if ($event->result?->metadata?->usage !== null) {
                    TelemetryUsage::record($span, $event->result->metadata->usage, $this->telemetry->config->latestGenAiConventions);
                }
                if ($event->error !== null) {
                    $span->recordException($event->error);
                }
            } finally {
                $state->finish('chat');
            }
        });
        $registry->add(BeforeToolCallEvent::class, function (object $event): void {
            if (!$event instanceof BeforeToolCallEvent) {
                return;
            }
            $state = $this->states[$event->agent] ??= new TelemetryHookState();
            $attributes = $this->attributes('execute_tool');
            $attributes['gen_ai.tool.name'] = $event->toolUse->name;
            $attributes['gen_ai.tool.call.id'] = $event->toolUse->toolUseId;
            $attributes['gen_ai.tool.call.arguments'] = $this->content('gen_ai.tool.call.arguments', $event->toolUse->input);
            $state->start('tool:' . $event->toolUse->toolUseId, $this->telemetry->startSpan('execute_tool', $attributes));
        });
        $registry->add(AfterToolCallEvent::class, function (object $event): void {
            if (!$event instanceof AfterToolCallEvent) {
                return;
            }
            $key = 'tool:' . $event->toolUse->toolUseId;
            $state = $this->states[$event->agent] ?? null;
            $span = $state?->spans[$key] ?? null;
            if ($span === null) {
                return;
            }
            try {
                $span->setAttribute('gen_ai.tool.call.status', $event->result->status);
            // The execute_tool convention scopes gen_ai.tool.call.result to successful
            // executions; failures are recorded on the span as the exception instead.
                if ($event->result->status !== 'error') {
                    $span->setAttribute('gen_ai.tool.call.result', $this->content('gen_ai.tool.call.result', $event->result->content));
                }
                if ($event->duration !== null) {
                    $span->setAttribute('gen_ai.tool.call.duration', $event->duration);
                }
                if ($event->error !== null) {
                    $span->recordException($event->error);
                }
            } finally {
                $state->finish($key);
            }
        });
    }

    /** @return array<string, bool|int|float|string|null> */
    private function attributes(string $operation): array
    {
        return array_replace($this->telemetry->config->attributes, [
            'service.name' => $this->telemetry->config->serviceName,
            'gen_ai.operation.name' => $operation,
        ]);
    }

    /**
     * Cancellation type when the invocation settled by cancellation instead of an error.
     */
    private function cancellationType(AfterInvocationEvent $event): ?string
    {
        if ($event->error !== null) {
            return null;
        }

        return SpanCancellation::typeFor($event->agent->isCancelled()
            ? $event->agent->currentCancellationSignal()
            : null);
    }

    private function content(string $attribute, mixed $value): string
    {
        return $this->telemetry->config->redact($attribute, Json::encode($value));
    }

    /** @param Message|list<Message>|null $messages */
    private function messages(string $attribute, Message|array|null $messages, ?StopReason $finishReason = null): string
    {
        $config = $this->telemetry->config;
        $value = $config->latestGenAiConventions
            ? ContentParts::serializeMessages($messages, $finishReason) : Json::encode($messages);

        return $config->redact($attribute, $value);
    }

    /** @param list<ToolSpec> $specs */
    private function toolDefinitions(array $specs): string
    {
        return $this->content('gen_ai.tool.definitions', array_map(static fn (ToolSpec $spec): array => [
            'name' => $spec->name,
            'description' => $spec->description,
            'inputSchema' => $spec->inputSchema,
            'outputSchema' => $spec->outputSchema,
        ], $specs));
    }
}
