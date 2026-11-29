<?php

declare(strict_types=1);

namespace Strands\Bidi\Agent;

use Amp\CancelledException;
use Strands\Bidi\Types\BidiAudioDeltaEvent;
use Strands\Bidi\Types\BidiBargeInEvent;
use Strands\Bidi\Types\BidiConnectionRestartEvent;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiResponseStartEvent;
use Strands\Bidi\Types\BidiResponseStopEvent;
use Strands\Bidi\Types\BidiUsageEvent;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Usage;
use Strands\Support\Json;
use Strands\Telemetry\ContextualSpan;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryScope;
use Strands\Telemetry\TelemetryUsage;
use Strands\Tools\ToolSpec;

/** @internal Tracks spans and counters for one live Bidi session, including across reconnects. */
final class BidiSessionTrace
{
    private ?ContextualSpan $session = null;
    private ?ContextualSpan $response = null;
    private ?int $responseStarted = null;
    private ?\Throwable $failure = null;
    private Usage $usage;

    public function __construct(private readonly Telemetry $telemetry, BidiAgent $agent)
    {
        $this->usage = new Usage();
        if (!$this->telemetry->config->enabled) {
            return;
        }
        $attributes = [
            'gen_ai.operation.name' => 'bidi_session',
            'gen_ai.agent.name' => $agent->name(),
            'gen_ai.request.model' => $agent->model()->modelId(),
        ];
        $tools = array_map(static fn (ToolSpec $spec): string => $spec->name, $agent->toolSpecs());
        if ($tools !== []) {
            $attributes['gen_ai.agent.tools'] = Json::encode($tools);
        }
        $instructions = $agent->systemPromptText();
        if ($instructions !== null && $instructions !== '') {
            $attributes['gen_ai.system_instructions'] = $this->telemetry->config->redact('gen_ai.system_instructions', $instructions);
        }
        $this->session = $this->telemetry->startSpan('bidi_session ' . $agent->name(), $attributes);
    }

    public function activate(): ?TelemetryScope
    {
        return $this->session?->activate();
    }

    public function connect(string $modelId): ?ContextualSpan
    {
        return $this->child('bidi_connect', ['gen_ai.request.model' => $modelId]);
    }

    public function restart(BidiConnectionRestartEvent $event): ?ContextualSpan
    {
        $attributes = ['gen_ai.bidi.restart_reason' => $event->reason];
        if ($event->timeoutError !== null) {
            $attributes['gen_ai.bidi.restart_error_message'] = $event->timeoutError->getMessage();
        }

        return $this->child('bidi_connection_restart', $attributes);
    }

    public function observe(BidiOutputEvent $event): void
    {
        if ($this->session === null) {
            return;
        }
        if ($event instanceof BidiResponseStartEvent) {
            $this->endResponse();
            $this->response = $this->child('bidi_response', ['gen_ai.response.id' => $event->responseId]);
            $this->responseStarted = (int) hrtime(true);
        } elseif ($event instanceof BidiAudioDeltaEvent && $this->responseStarted !== null) {
            $this->response?->setAttribute('gen_ai.server.time_to_first_audio', (int) ((hrtime(true) - $this->responseStarted) / 1e6));
            $this->responseStarted = null;
        } elseif ($event instanceof BidiResponseStopEvent) {
            $this->endResponse();
        } elseif ($event instanceof BidiBargeInEvent) {
            $this->session->addEvent('bidi_barge_in');
        } elseif ($event instanceof BidiUsageEvent) {
            $this->usage = $this->usage->plus($event->normalizedUsage());
        }
    }

    public function tool(ToolUseBlock $use): ?ContextualSpan
    {
        if ($this->session === null) {
            return null;
        }
        return $this->child('execute_tool', [
            'gen_ai.tool.name' => $use->name,
            'gen_ai.tool.call.id' => $use->toolUseId,
            'gen_ai.tool.call.arguments' => $this->content('gen_ai.tool.call.arguments', $use->input),
        ], 'execute_tool ' . $use->name);
    }

    public function endTool(?ContextualSpan $span, ?ToolResultBlock $result, ?\Throwable $error): void
    {
        if ($span === null) {
            return;
        }
        try {
            if ($result !== null) {
                $span->setAttribute('gen_ai.tool.call.status', $result->status);
                if ($result->status !== 'error') {
                    $span->setAttribute('gen_ai.tool.call.result', $this->content('gen_ai.tool.call.result', $result->content));
                }
            }
        } finally {
            self::finish($span, $error ?? $result?->error);
        }
    }

    public function endResponse(?\Throwable $error = null): void
    {
        $response = $this->response;
        $this->response = null;
        $this->responseStarted = null;
        self::finish($response, $error);
    }

    public function noteFailure(\Throwable $error): void
    {
        if (!$error instanceof CancelledException) {
            $this->failure ??= $error;
        }
    }

    public function end(): void
    {
        $session = $this->session;
        $this->session = null;
        try {
            $this->endResponse($this->failure);
            if ($session === null) {
                return;
            }
            $attributes = [
                'gen_ai.usage.input_tokens' => $this->usage->inputTokens,
                'gen_ai.usage.output_tokens' => $this->usage->outputTokens,
                'gen_ai.usage.total_tokens' => $this->usage->totalTokens(),
                'gen_ai.usage.cache_read.input_tokens' => $this->usage->cacheReadInputTokens ?? 0,
            ];
            if (!TelemetryUsage::usesLatestConventions()) {
                $attributes['gen_ai.usage.cache_read_input_tokens'] = $attributes['gen_ai.usage.cache_read.input_tokens'];
            }
            foreach ($attributes as $name => $value) {
                if ($value > 0) {
                    $session->setAttribute($name, $value);
                }
            }
        } finally {
            self::finish($session, $this->failure);
        }
    }

    public static function finish(?ContextualSpan $span, ?\Throwable $error = null): void
    {
        if ($span === null) {
            return;
        }
        try {
            if ($error !== null && !$error instanceof CancelledException) {
                $span->recordException($error);
            }
        } finally {
            $span->end();
        }
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    private function child(string $operation, array $attributes, ?string $name = null): ?ContextualSpan
    {
        return $this->session === null ? null : CurrentContext::run($this->session->context, fn (): ContextualSpan =>
            $this->telemetry->startSpan($name ?? $operation, ['gen_ai.operation.name' => $operation, ...$attributes]));
    }

    private function content(string $attribute, mixed $value): string
    {
        return $this->telemetry->config->redact($attribute, Json::encode($value));
    }
}
