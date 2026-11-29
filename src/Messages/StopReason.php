<?php

declare(strict_types=1);

namespace Strands\Messages;

enum StopReason: string
{
    case Cancelled = 'cancelled';
    case Checkpoint = 'checkpoint';
    case ContentFiltered = 'contentFiltered';
    case EndTurn = 'endTurn';
    case Error = 'error';
    case GuardrailIntervened = 'guardrailIntervened';
    case Interrupt = 'interrupt';
    case LimitTurns = 'limit_turns';
    case LimitTotalTokens = 'limit_total_tokens';
    case LimitOutputTokens = 'limit_output_tokens';
    case LimitStructuredOutputAttempts = 'limit_structured_output_attempts';
    case MaxTokens = 'maxTokens';
    case Refusal = 'refusal';
    case StopSequence = 'stopSequence';
    case ToolUse = 'toolUse';
    case ModelContextWindowExceeded = 'modelContextWindowExceeded';

    public static function fromProvider(string $reason): self
    {
        return match ($reason) {
            'end_turn', 'end-turn', 'endTurn', 'stop', 'STOP' => self::EndTurn,
            'tool_use', 'tool-use', 'toolUse' => self::ToolUse,
            'max_tokens', 'max-tokens', 'maxTokens', 'MAX_TOKENS', 'length' => self::MaxTokens,
            'content_filter', 'content_filtered', 'content-filtered', 'contentFiltered', 'SAFETY', 'RECITATION' => self::ContentFiltered,
            'refusal' => self::Refusal,
            'guardrail_intervened', 'guardrail-intervened', 'guardrailIntervened' => self::GuardrailIntervened,
            'stop_sequence', 'stop-sequence', 'stopSequence' => self::StopSequence,
            'model_context_window_exceeded', 'model-context-window-exceeded', 'modelContextWindowExceeded' => self::ModelContextWindowExceeded,
            'cancelled' => self::Cancelled,
            'limit_turns', 'limitTurns' => self::LimitTurns,
            'limit_total_tokens', 'limitTotalTokens' => self::LimitTotalTokens,
            'limit_output_tokens', 'limitOutputTokens' => self::LimitOutputTokens,
            'limit_structured_output_attempts', 'limitStructuredOutputAttempts' => self::LimitStructuredOutputAttempts,
            default => self::EndTurn,
        };
    }
}
