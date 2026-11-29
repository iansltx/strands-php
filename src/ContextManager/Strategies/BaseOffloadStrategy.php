<?php

declare(strict_types=1);

namespace Strands\ContextManager\Strategies;

use Strands\Agent\Agent;
use Strands\ContextManager\AgentAwareStrategy;
use Strands\ContextManager\Archive;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\ContextStrategy;
use Strands\ContextManager\OffloadConditions;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\OffloadToolFilter;
use Strands\ContextManager\RetrievalTool;
use Strands\ContextManager\Stash;
use Strands\ContextManager\StashRefs;
use Strands\Conversation\MessagePinning;
use Strands\Hooks\MessageAddedEvent;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Models\ToolReferences;

/**
 * Shared offload logic: target routing, eager hooks, preserveRecent.
 *
 * Unlike the upstream base, Message is immutable here: transformBlocks()
 * returns the transformed Message (or null) instead of mutating content in
 * place, and message-list helpers splice by reference.
 */
abstract class BaseOffloadStrategy implements ContextStrategy, AgentAwareStrategy
{
    /** @var int|null */
    protected ?int $threshold;

    /** @var float|null */
    protected ?float $utilizationThreshold;

    protected float $preserveRecent;

    /** @var bool */
    protected bool $isMessageLevel;

    /** @var list<string>|null */
    protected ?array $includeFilter;

    /** @var list<string>|null */
    protected ?array $excludeFilter;

    protected ?Archive $stash = null;

    public function __construct(
        protected readonly OffloadTarget|OffloadToolFilter|null $target = null,
        protected ?OffloadConditions $conditions = null,
    ) {
        $threshold = $conditions?->threshold;
        $this->threshold = $threshold === null ? null : max(0, $threshold);
        $utilization = $conditions?->utilization;
        $this->utilizationThreshold = $utilization === null ? null : max(0.0, $utilization);
        $preserveRecent = $conditions->preserveRecent ?? 0;
        $this->preserveRecent = max(0.0, (float) $preserveRecent);

        $this->isMessageLevel = $this->utilizationThreshold !== null;
        $this->includeFilter = $target instanceof OffloadToolFilter ? $target->include : null;
        $this->excludeFilter = $target instanceof OffloadToolFilter ? $target->exclude : null;
    }

    abstract public function name(): string;

    /** Offload target, for observability and tests. */
    public function target(): OffloadTarget|OffloadToolFilter|null
    {
        return $this->target;
    }

    /** Parsed token threshold after clamping, for observability and tests. */
    public function threshold(): ?int
    {
        return $this->threshold;
    }

    /** Parsed utilization threshold after clamping, for observability and tests. */
    public function utilizationThreshold(): ?float
    {
        return $this->utilizationThreshold;
    }

    /** Parsed preserveRecent after clamping, for observability and tests. */
    public function preserveRecent(): float
    {
        return $this->preserveRecent;
    }

    /**
     * Build conditions from only the provided values, mirroring the upstream
     * builder: threshold/utilization are included when not null, preserveRecent
     * is included only when truthy.
     */
    protected static function buildConditions(
        ?int $threshold = null,
        ?float $utilization = null,
        int|float|null $preserveRecent = null,
    ): OffloadConditions {
        return new OffloadConditions(
            $threshold,
            $utilization,
            $preserveRecent !== null && $preserveRecent != 0 ? $preserveRecent : 0,
        );
    }

    /** Register eager hooks when this is a per-block strategy without preserveRecent. */
    public function init(Agent $agent, ?Stash $stash): void
    {
        $this->stash = $stash;

        if ($this->isMessageLevel) {
            return;
        }
        if ($this->preserveRecent > 0) {
            return;
        }

        $strategy = $this;
        $agent->addHook(
            MessageAddedEvent::class,
            static function (object $event) use ($strategy): void {
                if (!$event instanceof MessageAddedEvent) {
                    return;
                }

                try {
                    $messages = $event->agent->messages();
                    $indexMap = [];
                    foreach ($messages as $index => $message) {
                        $indexMap[spl_object_id($message)] = $index;
                    }
                    $index = $indexMap[spl_object_id($event->message)] ?? -1;
                    if ($index >= 0 && MessagePinning::isPinned($messages, $index)) {
                        return;
                    }
                    $toolNameMap = BaseOffloadStrategy::buildToolNameMap($messages);
                    $transformed = $strategy->transformBlocks(
                        $event->message,
                        $messages,
                        $toolNameMap,
                        $event->agent,
                    );
                    if ($transformed === null) {
                        return;
                    }
                    $updated = [];
                    $replaced = false;
                    foreach ($messages as $message) {
                        if ($message === $event->message) {
                            $updated[] = $transformed;
                            $replaced = true;
                            continue;
                        }
                        $updated[] = $message;
                    }
                    if ($replaced) {
                        $event->agent->setMessages($updated);
                    }
                } catch (\Throwable) {
                    // Upstream logs a warning and continues on eager hook failures.
                }
            },
        );
    }

    /** Apply the strategy to the context. */
    public function apply(ContextState $context): bool
    {
        $this->stash = $context->archive;

        if ($this->isMessageLevel) {
            $utilizationThreshold = $this->utilizationThreshold ?? 0.0;
            if (!$context->overflow && $context->utilization < $utilizationThreshold) {
                return false;
            }

            return $this->applyPerMessage($context);
        }

        return $this->applyPerBlock($context);
    }

    /** Per-block execution: walk each message, transform individual blocks above threshold. */
    protected function applyPerBlock(ContextState $context): bool
    {
        $messages = $context->messages;
        $agent = $context->agent;
        $toolNameMap = self::buildToolNameMap($messages);
        $eligible = $this->preserveRecent > 0
            ? self::getOldestMatches(
                $messages,
                $this->target,
                $this->preserveRecent,
                $toolNameMap,
                $this->includeFilter,
                $this->excludeFilter,
            )
            : array_values($messages);

        $indexMap = [];
        foreach ($messages as $index => $message) {
            $indexMap[spl_object_id($message)] = $index;
        }

        $updated = $messages;
        $acted = false;
        foreach ($eligible as $message) {
            $index = $indexMap[spl_object_id($message)] ?? -1;
            if ($index >= 0 && MessagePinning::isPinned($messages, $index)) {
                continue;
            }
            $transformed = $this->transformBlocks($message, $messages, $toolNameMap, $agent);
            if ($transformed === null) {
                continue;
            }
            if (isset($updated[$index])) {
                $updated[$index] = $transformed;
            }
            $acted = true;
        }

        if ($acted) {
            $context->messages = $updated;
        }

        return $acted;
    }

    /** Message-level execution: archive and replace each contiguous eligible range. */
    protected function applyPerMessage(ContextState $context): bool
    {
        $messages = $context->messages;
        $selected = $this->getEligibleMessages($context);
        if ($context->messages !== $messages) {
            return false;
        }

        return $this->replaceSelectedMessages($context, $selected);
    }

    /** @param list<Message> $selected */
    protected function replaceSelectedMessages(ContextState $context, array $selected): bool
    {
        $model = $context->agent->model();

        return $this->replaceRuns(
            $context,
            $selected,
            $this instanceof DropStrategy ? 'drop' : 'truncate',
            fn (array $run): array => [
                'text' => $this->makeRemovalMarker(count($run)),
                'tokens' => self::removedTokens($model, $run),
            ],
        );
    }

    /**
     * @param list<Message> $selected
     * @param 'drop'|'truncate'|'summarize' $method
     * @param callable(list<Message>): ?array{text: ?string, tokens: int} $render
     */
    protected function replaceRuns(ContextState $context, array $selected, string $method, callable $render): bool
    {
        $runs = [];
        $run = [];
        $removable = self::removableIndices($context->messages, $selected);
        foreach ($context->messages as $index => $message) {
            if (isset($removable[$index])) {
                $run[] = $message;
            } elseif ($run !== []) {
                $runs[] = $run;
                $run = [];
            }
        }
        if ($run !== []) {
            $runs[] = $run;
        }

        $acted = false;
        $agent = $context->agent;
        $agentHistory = $agent->messages();
        $signal = $agent->currentCancellationSignal();
        foreach (array_reverse($runs) as $run) {
            if ($signal?->isCancelled() || $agent->messages() !== $agentHistory) {
                break;
            }
            $beforeRender = $context->messages;
            if (self::runStart($beforeRender, $run) === null) {
                continue;
            }
            $marker = $render($run);
            $beforeArchive = $context->messages;
            if (
                $marker === null || $signal?->isCancelled() || $agent->messages() !== $agentHistory
                || self::runStart($beforeArchive, $run) === null
            ) {
                continue;
            }
            try {
                $reference = $context->archive?->storeRemoved($run);
            } catch (\Throwable) {
                $reference = null;
            }
            $start = self::runStart($context->messages, $run);
            if ($start === null || $signal?->isCancelled() || $agent->messages() !== $agentHistory) {
                continue;
            }
            array_splice($context->messages, $start, count($run));
            if ($marker['text'] !== null && $marker['text'] !== '') {
                self::insertMarker($context->messages, $start, new OffloadedBlock(
                    $marker['text'] . StashRefs::formatStashRefs($reference === null ? [] : [$reference]),
                    $method,
                    ref: $reference,
                    tokens: $marker['tokens'] > 0 ? $marker['tokens'] : null,
                ));
            }
            $acted = true;
        }

        if ($acted) {
            self::repairAlternation($context->messages);
        }

        return $acted;
    }

    /**
     * @param list<Message> $messages
     * @param non-empty-list<Message> $run
     */
    private static function runStart(array $messages, array $run): ?int
    {
        $start = array_search($run[0], $messages, true);
        if ($start === false || $start === 0 || $start + count($run) >= count($messages)) {
            return null;
        }

        return array_slice($messages, $start, count($run)) === $run ? $start : null;
    }

    /** @param list<Message> $messages */
    protected static function removedTokens(Model $model, array $messages): int
    {
        try {
            $tokens = $model->countTokens($messages);
        } catch (\Throwable) {
            $tokens = 0;
        }
        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                foreach ($block instanceof ToolResultBlock ? $block->content : [$block] as $item) {
                    if ($item instanceof OffloadedBlock) {
                        $tokens += $item->tokens ?? 0;
                    }
                }
            }
        }

        return $tokens;
    }

    /** Override to insert a marker when messages are removed. Return null for no marker. */
    protected function makeRemovalMarker(int $count): ?string
    {
        return null;
    }

    /** Check whether a block is eligible for offload given target and filters.
     *
     * @param array<string, string> $toolNameMap
     */
    protected function blockMatchesTarget(ContentBlock $block, Message $message, array $toolNameMap): bool
    {
        if (
            $block instanceof ToolUseBlock
            || $block instanceof ReasoningBlock
            || $block instanceof CachePointBlock
            || $block instanceof SummaryBlock
        ) {
            return false;
        }
        if ($block instanceof TextBlock) {
            return self::targetMatchesMessage($this->target, $message);
        }
        if ($block instanceof ToolResultBlock) {
            if (ToolReferences::holdsReference($block)) {
                return false;
            }
            $toolName = $toolNameMap[$block->toolUseId] ?? null;
            if ($this->stash !== null && $toolName === RetrievalTool::NAME) {
                return false;
            }

            return $this->target === null || self::toolMatchesTarget(
                $block,
                $this->target,
                $toolNameMap,
                $this->includeFilter,
                $this->excludeFilter,
            );
        }

        return $this->target === null || $this->target === OffloadTarget::Any;
    }

    /**
     * Process eligible blocks in a message. Returns the transformed Message
     * when any block was replaced, null otherwise.
     *
     * @param list<Message> $allMessages
     * @param array<string, string> $toolNameMap
     */
    protected function transformBlocks(
        Message $message,
        array $allMessages,
        array $toolNameMap,
        Agent $agent,
    ): ?Message {
        $effectiveThreshold = $this->threshold ?? 0;
        $acted = false;
        $content = $message->content;
        foreach ($content as $blockIndex => $block) {
            if (!$this->blockMatchesTarget($block, $message, $toolNameMap)) {
                continue;
            }

            $counted = new Message($message->role, [$block]);
            $tokens = $agent->model()->countTokens([$counted]);
            if ($tokens <= $effectiveThreshold) {
                continue;
            }

            $stashRefs = $this->stash?->refsFor($block, $message, $blockIndex) ?? [];
            $replacement = $this->replaceBlock($block, $tokens, $message, $agent, $stashRefs);
            if ($replacement === null || $replacement === $block) {
                continue;
            }
            $content[$blockIndex] = $replacement;
            $acted = true;
        }

        return $acted
            ? new Message($message->role, $content, $message->metadata, $message->trackingId)
            : null;
    }

    /**
     * Collect eligible messages for message-level operations.
     *
     * @return list<Message>
     */
    protected function getEligibleMessages(ContextState $context): array
    {
        $messages = $context->messages;
        $toolNameMap = self::buildToolNameMap($messages);

        $candidates = [];
        if ($this->preserveRecent > 0) {
            $oldest = self::getOldestMatches(
                $messages,
                $this->target,
                $this->preserveRecent,
                $toolNameMap,
                $this->includeFilter,
                $this->excludeFilter,
            );
            $indexMap = [];
            foreach ($messages as $index => $message) {
                $indexMap[spl_object_id($message)] = $index;
            }
            foreach ($oldest as $candidate) {
                $index = $indexMap[spl_object_id($candidate)] ?? -1;
                if ($index > 0 && !MessagePinning::isPinned($messages, $index)) {
                    $candidates[] = $candidate;
                }
            }
        } else {
            foreach ($messages as $index => $message) {
                if (
                    $index > 0
                    && !MessagePinning::isPinned($messages, $index)
                    && self::messageMatchesTarget(
                        $message,
                        $this->target,
                        $toolNameMap,
                        $this->includeFilter,
                        $this->excludeFilter,
                    )
                ) {
                    $candidates[] = $message;
                }
            }
        }

        $allowed = array_fill_keys(array_map(spl_object_id(...), $candidates), true);
        $candidates = [];
        foreach ($messages as $index => $message) {
            if (!isset($allowed[spl_object_id($message)])) {
                continue;
            }
            $pair = self::collectRemovableWithPair($messages, $index);
            if ($pair !== [] && array_all($pair, static fn (Message $partner): bool => isset($allowed[spl_object_id($partner)]))) {
                $candidates[] = $message;
            }
        }

        $threshold = $this->threshold;
        if ($threshold === null) {
            return $candidates;
        }

        $eligible = [];
        foreach ($candidates as $candidate) {
            foreach ($candidate->content as $block) {
                if (!$this->blockMatchesTarget($block, $candidate, $toolNameMap)) {
                    continue;
                }
                $counted = new Message($candidate->role, [$block]);
                $tokens = $context->agent->model()->countTokens([$counted]);
                if ($tokens > $threshold) {
                    $eligible[] = $candidate;
                    break;
                }
            }
        }

        return $eligible;
    }

    /**
     * Transform a block. Return the replacement, or null to skip.
     *
     * @param list<string> $stashRefs
     */
    abstract protected function replaceBlock(
        ContentBlock $block,
        int $tokens,
        Message $message,
        Agent $agent,
        array $stashRefs,
    ): ?ContentBlock;

    /**
     * Build a toolUseId -> toolName map from all assistant messages.
     *
     * @param list<Message> $messages
     * @return array<string, string>
     */
    public static function buildToolNameMap(array $messages): array
    {
        $nameMap = [];
        foreach ($messages as $message) {
            if ($message->role !== Role::Assistant) {
                continue;
            }
            foreach ($message->content as $block) {
                if ($block instanceof ToolUseBlock) {
                    $nameMap[$block->toolUseId] = $block->name;
                }
            }
        }

        return $nameMap;
    }

    /**
     * Check if a tool result block matches the given target.
     *
     * @param array<string, string> $toolNameMap
     * @param list<string>|null $includeFilter
     * @param list<string>|null $excludeFilter
     */
    public static function toolMatchesTarget(
        ToolResultBlock $block,
        OffloadTarget|OffloadToolFilter|null $target,
        array $toolNameMap,
        ?array $includeFilter,
        ?array $excludeFilter,
    ): bool {
        if ($target === OffloadTarget::Any) {
            return true;
        }
        if ($target === OffloadTarget::ToolResults) {
            return $block->status === 'success';
        }
        if ($target === OffloadTarget::ToolResultErrors) {
            return $block->status === 'error';
        }

        $toolName = $toolNameMap[$block->toolUseId] ?? null;
        if ($toolName === null || $toolName === '') {
            return false;
        }

        if ($excludeFilter !== null && $excludeFilter !== []) {
            return !in_array($toolName, $excludeFilter, true);
        }
        if ($includeFilter !== null && $includeFilter !== []) {
            return in_array($toolName, $includeFilter, true);
        }

        return false;
    }

    /** Check if a message matches a text-level target. */
    public static function targetMatchesMessage(OffloadTarget|OffloadToolFilter|null $target, Message $message): bool
    {
        if ($target === null || $target === OffloadTarget::Any) {
            return true;
        }
        if ($target === OffloadTarget::AssistantText) {
            return $message->role === Role::Assistant && self::hasTextBlock($message);
        }
        if ($target === OffloadTarget::UserText) {
            return $message->role === Role::User && self::hasTextBlock($message);
        }

        return false;
    }

    /**
     * Check if a message matches the target (text-level or tool result).
     *
     * @param array<string, string> $toolNameMap
     * @param list<string>|null $includeFilter
     * @param list<string>|null $excludeFilter
     */
    public static function messageMatchesTarget(
        Message $message,
        OffloadTarget|OffloadToolFilter|null $target,
        array $toolNameMap,
        ?array $includeFilter,
        ?array $excludeFilter,
    ): bool {
        if (self::targetMatchesMessage($target, $message)) {
            return true;
        }
        if ($target === null) {
            return false;
        }

        if ($message->role !== Role::User) {
            return false;
        }
        foreach ($message->content as $block) {
            if (
                $block instanceof ToolResultBlock
                && self::toolMatchesTarget($block, $target, $toolNameMap, $includeFilter, $excludeFilter)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return target-matching messages excluding the ``count`` most recent matches.
     *
     * When ``0 < count < 1`` it is treated as a ratio of the matching messages to preserve.
     *
     * @param list<Message> $messages
     * @param array<string, string> $toolNameMap
     * @param list<string>|null $includeFilter
     * @param list<string>|null $excludeFilter
     * @return list<Message>
     */
    public static function getOldestMatches(
        array $messages,
        OffloadTarget|OffloadToolFilter|null $target,
        int|float $count,
        array $toolNameMap,
        ?array $includeFilter,
        ?array $excludeFilter,
    ): array {
        $matching = [];
        foreach ($messages as $message) {
            if (self::messageMatchesTarget($message, $target, $toolNameMap, $includeFilter, $excludeFilter)) {
                $matching[] = $message;
            }
        }

        if ($count > 0 && $count < 1) {
            $resolved = (int) ceil(count($matching) * $count);
        } else {
            $resolved = (int) $count;
        }
        if ($resolved <= 0) {
            return $matching;
        }
        if ($resolved >= count($matching)) {
            return [];
        }

        return array_slice($matching, 0, count($matching) - $resolved);
    }

    /**
     * Collect a message and its tool-use/tool-result pair partner for safe removal.
     * Never collects message 0 or the last message, which the next model call responds to.
     *
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function collectRemovableWithPair(array $messages, int $index): array
    {
        if ($index <= 0 || $index >= count($messages) - 1) {
            return [];
        }

        $message = $messages[$index];
        $result = [$message];

        if (self::containsInstanceOf($message->content, ToolResultBlock::class)) {
            $previous = $messages[$index - 1];
            if (self::containsInstanceOf($previous->content, ToolUseBlock::class)) {
                if ($index - 1 > 0) {
                    $result[] = $previous;
                } else {
                    return [];
                }
            }
        }

        if (self::containsInstanceOf($message->content, ToolUseBlock::class)) {
            $next = $messages[$index + 1];
            if (self::containsInstanceOf($next->content, ToolResultBlock::class)) {
                if ($index + 1 < count($messages) - 1) {
                    $result[] = $next;
                } else {
                    return [];
                }
            }
        }

        return $result;
    }

    /**
     * Remove messages in place, expanding to include tool-use/tool-result pairs.
     *
     * Returns the number of removed messages and the lowest removed index.
     *
     * @param list<Message> $messages
     * @param list<Message> $toRemove
     * @return array{0: int, 1: int}
     */
    public static function spliceWithPairs(array &$messages, array $toRemove): array
    {
        $toSplice = self::removableIndices($messages, $toRemove);
        if ($toSplice === []) {
            return [0, count($messages)];
        }

        $lowestIndex = min(array_keys($toSplice));
        $kept = [];
        foreach ($messages as $index => $message) {
            if (!isset($toSplice[$index])) {
                $kept[] = $message;
            }
        }
        $messages = $kept;

        return [count($toSplice), $lowestIndex];
    }

    /**
     * @param list<Message> $messages
     * @param list<Message> $toRemove
     * @return array<int, true>
     */
    protected static function removableIndices(array $messages, array $toRemove): array
    {
        $identityMap = [];
        foreach ($messages as $index => $message) {
            $identityMap[spl_object_id($message)] = $index;
        }

        $toSplice = [];
        foreach ($toRemove as $message) {
            $index = $identityMap[spl_object_id($message)] ?? null;
            if ($index === null) {
                continue;
            }
            foreach (self::collectRemovableWithPair($messages, $index) as $removable) {
                $removableIndex = $identityMap[spl_object_id($removable)] ?? null;
                if ($removableIndex !== null) {
                    $toSplice[$removableIndex] = true;
                }
            }
        }

        return $toSplice;
    }

    /**
     * Append a marker beside the removal gap without changing message 0 or stash block indices.
     *
     * @param list<Message> $messages
     */
    public static function insertMarker(array &$messages, int $index, string|TextBlock $marker): void
    {
        $index = max(1, min($index, count($messages)));
        $block = is_string($marker) ? new TextBlock($marker) : $marker;
        foreach ([$index - 1, $index] as $neighbor) {
            if ($neighbor > 0 && isset($messages[$neighbor]) && $messages[$neighbor]->role === Role::Assistant) {
                $carrier = $messages[$neighbor];
                $content = $carrier->content;
                $offset = count($content);
                while ($offset > 0 && $content[$offset - 1] instanceof ToolUseBlock) {
                    $offset--;
                }
                array_splice($content, $offset, 0, [$block]);
                $messages[$neighbor] = new Message(
                    $carrier->role,
                    $content,
                    $carrier->metadata,
                    $carrier->trackingId,
                );

                return;
            }
        }

        array_splice($messages, $index, 0, [Message::assistant($block)]);
    }

    /**
     * Merge consecutive same-role messages to restore user/assistant alternation.
     *
     * @param list<Message> $messages
     */
    public static function repairAlternation(array &$messages): void
    {
        $result = [];
        foreach ($messages as $current) {
            $previous = $result !== [] ? $result[count($result) - 1] : null;
            if ($previous !== null && $previous->role === $current->role) {
                $metadata = [...($previous->metadata ?? []), ...($current->metadata ?? [])];
                $previousCustom = $previous->metadata['custom'] ?? null;
                $currentCustom = $current->metadata['custom'] ?? null;
                $custom = [
                    ...(is_array($previousCustom) ? $previousCustom : []),
                    ...(is_array($currentCustom) ? $currentCustom : []),
                ];
                if (MessagePinning::hasPinnedFlag($previous) || MessagePinning::hasPinnedFlag($current)) {
                    $custom['pinned'] = true;
                }
                if ($custom !== []) {
                    $metadata['custom'] = $custom;
                }
                $result[count($result) - 1] = new Message(
                    $previous->role,
                    [...$previous->content, ...$current->content],
                    $metadata === [] ? null : $metadata,
                    $previous->trackingId,
                );
                continue;
            }
            $result[] = $current;
        }

        $messages = $result;
    }

    /**
     * @param list<ContentBlock> $content
     * @param class-string $class
     */
    private static function containsInstanceOf(array $content, string $class): bool
    {
        foreach ($content as $block) {
            if ($block instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private static function hasTextBlock(Message $message): bool
    {
        return self::containsInstanceOf($message->content, TextBlock::class);
    }
}
