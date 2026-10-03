<?php

declare(strict_types=1);

namespace Strands\Telemetry;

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
    /** @var array<string, Span> */
    private array $spans = [];

    public function __construct(private readonly Telemetry $telemetry)
    {
    }

    public function registerHooks(HookRegistry $registry): void
    {
        $registry->add(BeforeInvocationEvent::class, function (object $event): void {
            if (!$event instanceof BeforeInvocationEvent) {
                return;
            }
            $attributes = $this->attributes('invoke_agent');
            $attributes['gen_ai.agent.name'] = $event->agent->name();
            $prompt = $event->agent->systemPrompt();
            if ($prompt !== null) {
                $attributes['gen_ai.system_instructions'] = $this->content('gen_ai.system_instructions', $prompt);
            }
            $this->spans['agent'] = $this->telemetry->tracer->startSpan('invoke_agent', $attributes);
        });
        $registry->add(AfterInvocationEvent::class, function (object $event): void {
            if (!$event instanceof AfterInvocationEvent) {
                return;
            }
            $span = $this->spans['agent'] ?? null;
            if ($span !== null && $event->result !== null) {
                $span->setAttribute('gen_ai.output.messages', $this->content('gen_ai.output.messages', $event->message));
                TelemetryUsage::record($span, $event->result->metrics->accumulatedUsage);
            }
            foreach ($this->spans as $active) {
                if ($event->error !== null) {
                    $active->recordException($event->error);
                }
                $active->end();
            }
            $this->spans = [];
        });
        $registry->add(BeforeModelCallEvent::class, function (object $event): void {
            if (!$event instanceof BeforeModelCallEvent) {
                return;
            }
            $attributes = $this->attributes('chat');
            $attributes['gen_ai.request.model'] = ($event->model ?? $event->agent->model())->modelId();
            $attributes['gen_ai.input.messages'] = $this->content('gen_ai.input.messages', $event->messages);
            $this->spans['chat'] = $this->telemetry->tracer->startSpan('chat', $attributes);
        });
        $registry->add(AfterModelCallEvent::class, function (object $event): void {
            if (!$event instanceof AfterModelCallEvent) {
                return;
            }
            $span = $this->spans['chat'] ?? null;
            if ($span === null) {
                return;
            }
            if ($event->message !== null) {
                $span->setAttribute('gen_ai.output.messages', $this->content('gen_ai.output.messages', $event->message));
            }
            if ($event->result?->metadata?->usage !== null) {
                TelemetryUsage::record($span, $event->result->metadata->usage);
            }
            if ($event->error !== null) {
                $span->recordException($event->error);
            }
            $span->end();
            unset($this->spans['chat']);
        });
        $registry->add(BeforeToolCallEvent::class, function (object $event): void {
            if (!$event instanceof BeforeToolCallEvent) {
                return;
            }
            $attributes = $this->attributes('execute_tool');
            $attributes['gen_ai.tool.name'] = $event->toolUse->name;
            $attributes['gen_ai.tool.call.id'] = $event->toolUse->toolUseId;
            $attributes['gen_ai.tool.call.arguments'] = $this->content('gen_ai.tool.call.arguments', $event->toolUse->input);
            $this->spans['tool:' . $event->toolUse->toolUseId] =
                $this->telemetry->tracer->startSpan('execute_tool', $attributes);
        });
        $registry->add(AfterToolCallEvent::class, function (object $event): void {
            if (!$event instanceof AfterToolCallEvent) {
                return;
            }
            $key = 'tool:' . $event->toolUse->toolUseId;
            $span = $this->spans[$key] ?? null;
            if ($span === null) {
                return;
            }
            $span->setAttribute('gen_ai.tool.call.result', $this->content('gen_ai.tool.call.result', $event->result->content));
            $span->setAttribute('gen_ai.tool.call.status', $event->result->status);
            if ($event->duration !== null) {
                $span->setAttribute('gen_ai.tool.call.duration', $event->duration);
            }
            if ($event->error !== null) {
                $span->recordException($event->error);
            }
            $span->end();
            unset($this->spans[$key]);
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

    private function content(string $attribute, mixed $value): string
    {
        return $this->telemetry->config->redact($attribute, Json::encode($value));
    }
}
