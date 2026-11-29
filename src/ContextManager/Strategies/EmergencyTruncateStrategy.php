<?php

declare(strict_types=1);

namespace Strands\ContextManager\Strategies;

use Strands\Agent\Agent;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\OffloadConditions;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\OffloadToolFilter;
use Strands\ContextManager\Stash;
use Strands\ContextManager\TruncateConfig;
use Strands\ContextManager\TruncatePreview;
use Strands\Messages\Role;

/** Last-resort strategy that drops the oldest 20% of messages when still overflowing. */
class EmergencyTruncateStrategy extends TruncateStrategy
{
    private const REMOVAL_RATIO = 0.2;

    public function __construct(
        OffloadTarget|OffloadToolFilter|null $target = null,
        ?TruncateConfig $config = null,
        ?OffloadConditions $conditions = null,
    ) {
        // Upstream pins "*" and the tail preview; the optional overrides keep
        // the constructor signature-compatible with TruncateStrategy::when().
        parent::__construct(
            $target ?? OffloadTarget::Any,
            $config ?? new TruncateConfig(preview: TruncatePreview::Tail),
            $conditions,
        );
    }

    public function name(): string
    {
        return 'offload:emergency-truncate';
    }

    /** No eager hooks for emergency truncation. */
    public function init(Agent $agent, ?Stash $stash): void
    {
        $this->stash = $stash;
    }


    /** Fire when overflow is set, or when recomputed utilization >= 1.0. */
    public function apply(ContextState $context): bool
    {
        if (count($context->messages) <= 3) {
            return false;
        }

        if (!$context->overflow) {
            $messages = $context->messages;
            $model = $context->agent->model();
            $tokens = $model->countTokens($messages);
            if ($context->messages !== $messages || $model->estimateUtilization($tokens) < 1.0) {
                return false;
            }
        }

        return $this->applyPerMessage($context);
    }

    /**
     * Drop the oldest 20% of non-head messages each pass.
     *
     * Pins are intentionally ignored so an all-pinned overflow is still recoverable.
     */
    protected function applyPerMessage(ContextState $context): bool
    {
        $messages = $context->messages;
        if (count($messages) <= 3) {
            return false;
        }

        $removable = array_slice($messages, 1);

        $removeCount = max(1, (int) (count($removable) * self::REMOVAL_RATIO));
        // Cut before an assistant so the surviving boundary cannot merge into message 0.
        if ($removable[$removeCount]->role !== Role::Assistant) {
            $removeCount++;
        }
        return $this->replaceSelectedMessages($context, array_slice($removable, 0, $removeCount));
    }
}
