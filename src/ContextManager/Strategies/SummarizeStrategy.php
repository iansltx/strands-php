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
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\Model;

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
        int|float|null $preserveRecent = null,
    ): static {
        return new static(
            $this->target,
            $this->config,
            self::buildConditions($threshold, $utilization, $preserveRecent),
        );
    }

    /** Summarize config, for observability and tests. */
    public function config(): SummarizeConfig
    {
        return $this->config;
    }

    /** Apply summarization. Returns false when no model is available. */
    public function apply(ContextState $context): bool
    {
        if ($this->resolveModel($context->agent) === null) {
            return false;
        }

        return parent::apply($context);
    }

    /** Summarize oldest eligible messages into a single summary message. */
    protected function applyPerMessage(ContextState $context): bool
    {
        $model = $this->resolveModel($context->agent);
        if ($model === null) {
            return false;
        }

        $messages = $context->messages;
        if (count($messages) <= 1) {
            return false;
        }

        $eligible = $this->getEligibleMessages($context);
        if ($eligible === []) {
            return false;
        }

        $identityMap = [];
        foreach ($messages as $index => $message) {
            $identityMap[spl_object_id($message)] = $index;
        }

        $safeIds = [];
        foreach ($eligible as $message) {
            $index = $identityMap[spl_object_id($message)] ?? null;
            if ($index === null) {
                continue;
            }
            foreach (self::collectRemovableWithPair($messages, $index) as $removable) {
                $safeIds[spl_object_id($removable)] = true;
            }
        }

        $safe = [];
        foreach ($messages as $message) {
            if (isset($safeIds[spl_object_id($message)])) {
                $safe[] = $message;
            }
        }
        if ($safe === []) {
            return false;
        }

        $summary = SummarizeMethod::summarizeContent(
            SummarizeMethod::flattenMessagesToContent($safe),
            $model,
            $this->config,
        );
        if ($summary === null) {
            return false;
        }

        $totalTokens = $model->countTokens($safe);

        [$removed, $lowestIndex] = self::spliceWithPairs($messages, $safe);
        if ($removed === 0) {
            return false;
        }

        $insertIndex = max(1, min($lowestIndex, count($messages)));
        $summaryMessage = Message::user(
            SummarizeMethod::formatSummarized("{$removed} messages", $totalTokens, $summary),
        );
        $messages = [
            ...array_slice($messages, 0, $insertIndex),
            $summaryMessage,
            ...array_slice($messages, $insertIndex),
        ];

        self::repairAlternation($messages);
        $context->messages = $messages;

        return true;
    }

    protected function replaceBlock(
        ContentBlock $block,
        int $tokens,
        Message $message,
        Agent $agent,
        array $stashRefs,
    ): ?ContentBlock {
        $model = $this->resolveModel($agent);
        if ($model === null) {
            return null;
        }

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

    /**
     * The nullable signature mirrors the upstream ``Model | None`` hook even
     * though PHP agents always expose a model, so the null branch stays as
     * ported defensive behavior. @phpstan-ignore return.unusedType
     */
    private function resolveModel(Agent $agent): ?Model
    {
        return $this->config->model ?? $agent->model();
    }
}
