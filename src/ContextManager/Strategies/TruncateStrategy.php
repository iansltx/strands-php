<?php

declare(strict_types=1);

namespace Strands\ContextManager\Strategies;

use Strands\Agent\Agent;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\OffloadConditions;
use Strands\ContextManager\OffloadPlaceholder;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\OffloadToolFilter;
use Strands\ContextManager\Stash;
use Strands\ContextManager\TruncateConfig;
use Strands\ContextManager\TruncateMethod;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\Model;

/** Truncate strategy — replaces oversized content with a head/tail preview. */
class TruncateStrategy extends BaseOffloadStrategy
{
    public const DEFAULT_PREVIEW_TOKENS = 1000;

    private readonly TruncateConfig $config;

    public function __construct(
        OffloadTarget|OffloadToolFilter|null $target = null,
        ?TruncateConfig $config = null,
        ?OffloadConditions $conditions = null,
    ) {
        parent::__construct($target, $conditions);
        $this->config = $config ?? new TruncateConfig();

        if ($target === OffloadTarget::Any && $this->conditions->hasThreshold()) {
            throw new \InvalidArgumentException('Whole-message truncation uses its preview budget and does not accept blockThreshold.');
        }
        $this->checkThreshold($this->threshold());
    }

    public function name(): string
    {
        return 'offload:truncate';
    }

    /** Return a new instance with the given conditions applied. */
    public function when(
        ?int $threshold = null,
        ?float $utilization = null,
        int|float|string|null $preserveRecent = null,
        int|string|null $blockThreshold = null,
        int|float|string|null $contextUtilization = null,
    ): static {
        // @phpstan-ignore new.static (kept late-bound so EmergencyTruncateStrategy, whose constructor is signature-compatible, rebuilds as itself)
        return new static(
            $this->target,
            $this->config,
            new OffloadConditions($threshold, $utilization, $preserveRecent ?? 0, $blockThreshold, $contextUtilization),
        );
    }

    public function init(Agent $agent, ?Stash $stash): void
    {
        $this->checkThreshold($this->conditions->thresholdTokens($agent->model()));
        parent::init($agent, $stash);
    }

    /** Truncate method config, for observability and tests. */
    public function config(): TruncateConfig
    {
        return $this->config;
    }

    private function checkThreshold(?int $threshold): void
    {
        $previewTokens = max(0, $this->config->previewTokens);
        if ($threshold !== null && $threshold <= $previewTokens) {
            throw new \InvalidArgumentException(sprintf(
                'threshold (%d) must be greater than preview_tokens (%d) to ensure truncation converges',
                $threshold,
                $previewTokens,
            ));
        }
    }

    protected function applyPerMessage(ContextState $context): bool
    {
        $messages = $context->messages;
        $eligible = $this->getEligibleMessages($context);
        $model = $context->agent->model();
        $previewTokens = max(0, $this->config->previewTokens);
        $headBudget = $previewTokens * $this->config->preview->headShare();
        $head = self::countWithinBudget($eligible, $headBudget, $model);
        $rest = array_slice($eligible, $head);
        $tail = self::countWithinBudget(array_reverse($rest), $previewTokens - $headBudget, $model);
        $middle = array_slice($rest, 0, count($rest) - $tail);
        if ($context->messages !== $messages || $middle === []) {
            return false;
        }
        foreach (self::removableIndices($messages, $middle) as $index => $_) {
            if (!array_all($messages[$index]->content, static fn (ContentBlock $block): bool => $block instanceof OffloadedBlock)) {
                return $this->replaceSelectedMessages($context, $middle);
            }
        }

        return false;
    }

    /** @param list<Message> $messages */
    private static function countWithinBudget(array $messages, float $budget, Model $model): int
    {
        $tokens = 0;
        foreach ($messages as $index => $message) {
            $tokens += $model->countTokens([$message]);
            if ($tokens > $budget) {
                return $index;
            }
        }

        return count($messages);
    }

    protected function makeRemovalMarker(int $tokens): string
    {
        return OffloadPlaceholder::elided($tokens);
    }

    protected function previewBlock(
        ContentBlock $block,
        int $tokens,
        Agent $agent,
        ?string $toolName,
    ): ?array {
        if ($block instanceof ToolResultBlock) {
            return TruncateMethod::previewToolResult($block, $this->config);
        }
        if ($block instanceof TextBlock) {
            $preview = TruncateMethod::buildPreview($block->text, 1, $this->config);

            return $preview === $block->text ? null : ['preview' => $preview, 'kept' => []];
        }

        return ['preview' => OffloadPlaceholder::offloaded($tokens, OffloadPlaceholder::mediaKind($block)), 'kept' => []];
    }
}
