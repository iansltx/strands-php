<?php

declare(strict_types=1);

namespace Strands\ContextManager\Strategies;

use Strands\Agent\Agent;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\OffloadConditions;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\OffloadToolFilter;
use Strands\ContextManager\StashRefs;
use Strands\ContextManager\SummarizeConfig;
use Strands\ContextManager\SummarizeMethod;
use Strands\Conversation\MessagePinning;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Models\StreamOptions;
use Strands\Models\SummarizeOptions;

/** Summarize strategy — replaces oversized content with LLM-generated summaries. */
final class SummarizeStrategy extends BaseOffloadStrategy
{
    private readonly SummarizeConfig $config;

    public function __construct(
        OffloadTarget|OffloadToolFilter|null $target = null,
        ?SummarizeConfig $config = null,
        ?OffloadConditions $conditions = null,
    ) {
        parent::__construct($target, $conditions);
        $this->config = $config ?? new SummarizeConfig();
    }

    public function name(): string
    {
        return 'offload:summarize';
    }

    /** Return a new instance with the given conditions applied. */
    public function when(
        ?int $threshold = null,
        ?float $utilization = null,
        int|float|string|null $preserveRecent = null,
        int|string|null $blockThreshold = null,
        int|float|string|null $contextUtilization = null,
    ): static {
        return new static(
            $this->target,
            $this->config,
            new OffloadConditions($threshold, $utilization, $preserveRecent ?? 0, $blockThreshold, $contextUtilization),
        );
    }

    /** Summarize config, for observability and tests. */
    public function config(): SummarizeConfig
    {
        return $this->config;
    }

    /** Summarize each contiguous range of eligible messages. */
    protected function applyPerMessage(ContextState $context): bool
    {
        $model = $this->resolveModel($context->agent);
        $messages = $context->messages;
        if (count($messages) <= 1 || $context->agent->currentCancellationSignal()?->isCancelled()) {
            return false;
        }

        $eligible = $this->getEligibleMessages($context);
        if ($eligible === [] || $context->messages !== $messages) {
            return false;
        }

        $indices = self::removableIndices($messages, $eligible);
        if ($indices === []) {
            return false;
        }
        $end = max(array_keys($indices)) + 1;
        if ($this->canSummarizeOpening($context, $model, $end)) {
            return $this->summarizeOpening($context, $model, array_slice($messages, 0, $end));
        }

        return $this->replaceRuns($context, $eligible, 'summarize', function (array $run) use ($model): ?array {
            $summary = SummarizeMethod::summarizeContent(
                SummarizeMethod::flattenMessagesToContent($run),
                $model,
                $this->config,
            );
            if ($summary === null) {
                return null;
            }
            $tokens = self::removedTokens($model, $run);

            return [
                'text' => SummarizeMethod::formatSummarized(count($run) . ' messages', $tokens, $summary),
                'tokens' => $tokens,
            ];
        });
    }

    private function canSummarizeOpening(ContextState $context, Model $model, int $end): bool
    {
        $agentModel = $context->agent->model();
        if (
            $this->conditions->hasThreshold() || $end <= 1 || $model::class !== $agentModel::class
            || $model->modelId() !== $agentModel->modelId()
            || $model->modelInfo()->capabilities->serverSideSummary !== true
            || $agentModel->modelInfo()->capabilities->serverSideSummary !== true
        ) {
            return false;
        }

        foreach ($context->messages[0]->content as $block) {
            if ($block instanceof ToolUseBlock) {
                return false;
            }
        }
        for ($index = 0; $index < $end; $index++) {
            if (MessagePinning::isPinned($context->messages, $index)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<Message> $covered */
    private function summarizeOpening(ContextState $context, Model $model, array $covered): bool
    {
        $agent = $context->agent;
        $agentHistory = $agent->messages();
        $signal = $agent->currentCancellationSignal();
        $lastOptions = $context->modelOptions ?? $agent->lastModelCallOptions();
        if ($lastOptions === null) {
            $options = new StreamOptions(toolSpecs: $agent->toolRegistry()->specs());
            $lastOptions = $agent->contextManager()?->callTools($agent, $model, $options) ?? $options;
        }
        try {
            $result = $model->summarize($covered, new SummarizeOptions(
                systemPrompt: $agent->systemPrompt(),
                toolSpecs: $lastOptions->toolSpecs,
                instructions: $this->config->systemPrompt,
                cancellationSignal: $signal,
                deferredTools: $lastOptions->deferredTools,
            ));
        } catch (\Throwable) {
            return false;
        }
        if ($result->usage !== null) {
            $agent->currentInvocationContext()?->recordUsage($result->usage, $model->providerName(), $model->modelId());
        }
        $summary = $result->content[0] ?? null;
        if ($summary === null || ($summary->provider === null && trim($summary->text) === '')) {
            return false;
        }

        $end = count($covered);
        if (
            $signal?->isCancelled() || array_slice($context->messages, 0, $end) !== $covered
            || $agent->messages() !== $agentHistory
        ) {
            return false;
        }
        $replacement = $this->openingSummaryMessage($summary, $model, $covered, $context);
        if (
            $signal?->isCancelled() || array_slice($context->messages, 0, $end) !== $covered
            || $agent->messages() !== $agentHistory
        ) {
            return false;
        }
        array_splice($context->messages, 1, $end - 1, [$replacement]);

        return true;
    }

    /** @param list<Message> $covered */
    private function openingSummaryMessage(
        SummaryBlock $summary,
        Model $model,
        array $covered,
        ContextState $context,
    ): Message {
        $signed = $summary->provider !== null;
        $replaced = $signed ? $covered : array_slice($covered, 1);
        try {
            $reference = $context->archive?->storeRemoved($replaced);
        } catch (\Throwable) {
            $reference = null;
        }
        if ($signed && $reference === null) {
            return Message::assistant($summary);
        }

        try {
            $tokens = $model->countTokens($replaced);
        } catch (\Throwable) {
            $tokens = 0;
        }
        $marker = new OffloadedBlock(
            SummarizeMethod::formatSummarized(count($replaced) . ' messages', $tokens, $signed ? null : $summary->text)
            . StashRefs::formatStashRefs($reference === null ? [] : [$reference]),
            'summarize',
            ref: $reference,
            tokens: $tokens > 0 ? $tokens : null,
        );

        return Message::assistant($signed ? [$summary, $marker] : [$marker]);
    }

    protected function replaceBlock(
        ContentBlock $block,
        int $tokens,
        Message $message,
        Agent $agent,
        array $stashRefs,
    ): ?ContentBlock {
        $model = $this->resolveModel($agent);

        $refs = StashRefs::formatStashRefs($stashRefs);

        if ($block instanceof ToolResultBlock) {
            $summary = SummarizeMethod::summarizeContent(
                SummarizeMethod::toolResultToContentBlocks($block->content),
                $model,
                $this->config,
            );
            if ($summary === null) {
                return null;
            }

            $marker = SummarizeMethod::formatSummarized('tool result', $tokens, $summary) . $refs;

            return new ToolResultBlock($block->toolUseId, $block->status, [new TextBlock($marker)]);
        }

        if (!$block instanceof TextBlock) {
            $summary = SummarizeMethod::summarizeContent([$block], $model, $this->config);
            if ($summary !== null) {
                return new TextBlock(SummarizeMethod::formatSummarized('media block', $tokens, $summary) . $refs);
            }

            return new TextBlock("[Offloaded: ~{$tokens} tokens]" . $refs);
        }

        $summary = SummarizeMethod::summarizeContent([new TextBlock($block->text)], $model, $this->config);
        if ($summary === null) {
            return null;
        }

        return new TextBlock(SummarizeMethod::formatSummarized('text block', $tokens, $summary) . $refs);
    }

    private function resolveModel(Agent $agent): Model
    {
        return $this->config->model ?? $agent->model();
    }
}
