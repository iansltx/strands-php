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
use Strands\Support\Json;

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
            $attributes['gen_ai.input.messages'] = $this->content('gen_ai.input.messages', $event->messages);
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
                    $span->setAttribute('gen_ai.output.messages', $this->content('gen_ai.output.messages', $event->message));
                }
                if ($event->toolResult !== null) {
                    $span->setAttribute('tool.result', $this->content('gen_ai.input.messages', $event->toolResult));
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
                    $span->setAttribute('gen_ai.output.messages', $this->content('gen_ai.output.messages', $event->message));
                    TelemetryUsage::record($span, $event->result->metrics->accumulatedUsage);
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
            $attributes['gen_ai.request.model'] = ($event->model ?? $event->agent->model())->modelId();
            $attributes['gen_ai.input.messages'] = $this->content('gen_ai.input.messages', $event->messages);
            $state->start('chat', $this->telemetry->startSpan('chat', $attributes));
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
                    $span->setAttribute('gen_ai.output.messages', $this->content('gen_ai.output.messages', $event->message));
                }
                if ($event->result?->metadata?->usage !== null) {
                    TelemetryUsage::record($span, $event->result->metadata->usage);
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
}
