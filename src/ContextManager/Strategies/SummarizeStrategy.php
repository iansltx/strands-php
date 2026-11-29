<?php

declare(strict_types=1);

namespace Strands\ContextManager\Strategies;

use Strands\Agent\Agent;
use Strands\ContextManager\ContentRendering;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\OffloadConditions;
use Strands\ContextManager\OffloadPlaceholder;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\OffloadToolFilter;
use Strands\ContextManager\SummarizeConfig;
use Strands\ContextManager\SummarizeMethod;
use Strands\Conversation\MessagePinning;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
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
    protected const string METHOD = 'summarize';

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
        $agent = $context->agent;
        $model = $this->resolveModel($agent);
        $messages = $context->messages;
        if (count($messages) <= 1 || $agent->currentCancellationSignal()?->isCancelled()) {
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

        $replay = $this->replayOptions($context);

        return $this->replaceRuns($context, $eligible, function (array $run) use ($model, $agent, $replay, $context): ?array {
            $summary = $this->requestSummary(
                $agent,
                $model,
                self::runRequest($context->messages, $run, $model === $agent->model()),
                $replay,
            );
            if ($summary === null || trim($summary->text) === '') {
                return null;
            }
            $tokens = self::removedTokens($model, $run);

            return [
                'text' => OffloadPlaceholder::summarized(OffloadPlaceholder::EARLIER_MESSAGES, $tokens, trim($summary->text)),
                'tokens' => $tokens,
            ];
        });
    }

    /**
     * @param list<Message> $messages
     * @param list<Message> $run
     * @return list<Message>
     */
    private static function runRequest(array $messages, array $run, bool $sameModel): array
    {
        if ($messages === []) {
            return $run;
        }
        $request = [$messages[0], ...$run];
        if ($sameModel && array_slice($messages, 1, count($run)) === $run) {
            return $request;
        }

        $rendered = [];
        foreach ($request as $message) {
            $content = [];
            foreach ($message->content as $block) {
                if (!$block instanceof ReasoningBlock) {
                    $content[] = $block instanceof SummaryBlock ? new TextBlock($block->text) : $block;
                }
            }
            if ($content !== []) {
                $rendered[] = $content === $message->content
                    ? $message
                    : new Message($message->role, $content, $message->metadata, $message->trackingId);
            }
        }
        self::repairAlternation($rendered);

        return $rendered;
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
        $summary = $this->requestSummary($agent, $model, $covered, $this->replayOptions($context));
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
        if ($summary->provider === null) {
            return $this->replaceRuns($context, array_slice($covered, 1), static function (array $run) use ($model, $summary): array {
                $tokens = self::removedTokens($model, $run);

                return [
                    'text' => OffloadPlaceholder::summarized(OffloadPlaceholder::EARLIER_MESSAGES, $tokens, trim($summary->text)),
                    'tokens' => $tokens,
                ];
            });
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
        try {
            $reference = $context->archive?->storeRemoved($covered);
        } catch (\Throwable) {
            $reference = null;
        }
        if ($reference === null) {
            return Message::assistant($summary);
        }

        $tokens = self::removedTokens($model, $covered);
        $marker = OffloadPlaceholder::create(
            self::METHOD,
            OffloadPlaceholder::summarized(OffloadPlaceholder::EARLIER_MESSAGES, $tokens, null),
            $reference,
            $tokens,
        );

        return Message::assistant([$summary, $marker]);
    }

    protected function previewBlock(
        ContentBlock $block,
        int $tokens,
        Agent $agent,
        ?string $toolName,
    ): ?array {
        if ($block instanceof ToolResultBlock) {
            $content = [new TextBlock(ContentRendering::resultLabel($block, $toolName)), ...ContentRendering::toolResultBlocks($block->content)];
            $description = 'tool result';
        } elseif ($block instanceof TextBlock) {
            $content = [$block];
            $description = 'text block';
        } elseif ($block instanceof ImageBlock || $block instanceof DocumentBlock) {
            $content = [$block];
            $description = OffloadPlaceholder::mediaKind($block) ?? 'media block';
        } else {
            return ['preview' => OffloadPlaceholder::offloaded($tokens, OffloadPlaceholder::mediaKind($block)), 'kept' => []];
        }

        $request = [Message::user([new TextBlock('<content>'), ...$content, new TextBlock('</content>')])];
        $summary = $this->requestSummary($agent, $this->resolveModel($agent), $request);
        $text = trim($summary->text ?? '');
        if ($text !== '') {
            return ['preview' => OffloadPlaceholder::summarized($description, $tokens, $text), 'kept' => []];
        }

        if ($block instanceof ToolResultBlock || $block instanceof TextBlock) {
            return null;
        }

        return ['preview' => OffloadPlaceholder::offloaded($tokens, OffloadPlaceholder::mediaKind($block)), 'kept' => []];
    }

    private function replayOptions(ContextState $context): StreamOptions
    {
        $agent = $context->agent;
        $previous = $context->modelOptions ?? $agent->lastModelCallOptions();
        if ($previous !== null) {
            return $previous;
        }
        $options = new StreamOptions(systemPrompt: $agent->systemPrompt(), toolSpecs: $agent->toolRegistry()->specs());

        return $agent->contextManager()?->callTools($agent, $agent->model(), $options) ?? $options;
    }

    /** @param list<Message> $request */
    private function requestSummary(Agent $agent, Model $model, array $request, ?StreamOptions $replay = null): ?SummaryBlock
    {
        $signal = $agent->currentCancellationSignal();
        if ($signal?->isCancelled()) {
            return null;
        }
        $invocation = $agent->currentInvocationContext();
        try {
            $result = $model->summarize($request, new SummarizeOptions(
                systemPrompt: $replay === null ? null : ($replay->systemPrompt ?? $agent->systemPrompt()),
                toolSpecs: $replay->toolSpecs ?? [],
                instructions: $this->config->systemPrompt ?? ($replay === null ? SummarizeMethod::DEFAULT_SYSTEM_PROMPT : null),
                cancellationSignal: $signal,
                deferredTools: $replay->deferredTools ?? [],
            ));
        } catch (\Throwable) {
            return null;
        }
        if ($result->usage !== null) {
            $invocation?->recordUsage($result->usage, $model->providerName(), $model->modelId());
        }

        return $signal?->isCancelled() ? null : ($result->content[0] ?? null);
    }

    private function resolveModel(Agent $agent): Model
    {
        return $this->config->model ?? $agent->model();
    }
}
