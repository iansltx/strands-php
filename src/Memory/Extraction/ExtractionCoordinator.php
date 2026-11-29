<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Amp\Future;
use Strands\Agent\InvocationContext;
use Strands\Messages\CitationsBlock;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\GuardContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Memory\AddMessagesContext;
use Strands\Memory\AddMessagesMemoryStore;
use Strands\Memory\AggregateMemoryException;
use Strands\Memory\MemoryStore;
use Strands\Memory\WritableMemoryStore;
use Strands\Models\Model;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\MemorySpans;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryContext;

use function Amp\async;
use function Amp\Future\await;

/**
 * Saves conversation messages to memory stores.
 *
 * Buffers every recorded message and, per store, tracks a high-water mark of
 * the last seq saved so each message is delivered at most once. Saves for a
 * single store are serialized as they run; different stores save
 * independently. Failures are swallowed, with per-store backoff for
 * repeatedly failing stores.
 */
final class ExtractionCoordinator
{
    /**
     * Number of consecutive save failures after which a store backs off.
     */
    public const int SAVE_FAILURES_BEFORE_BACKOFF = 10;

    /**
     * While backed off, a store retries only once every this many save attempts.
     */
    public const int BACKOFF_PROBE_INTERVAL = 3;

    /** @var list<MemoryStore> */
    private readonly array $stores;

    /** @var array<int, ResolvedExtractionConfig> */
    private readonly array $configs;

    /** @var list<BufferedMessage> */
    private array $pending = [];

    /**
    * The seq to assign the next buffered message.
    */
    private int $nextSeq = 0;

    /** @var array<int, int> */
    private array $marks;

    /** @var array<int, Future<bool>> */
    private array $chains = [];

    /** @var array<int, int> */
    private array $consecutiveFailures = [];

    /** @var array<int, int> */
    private array $backoffCounters = [];

    /**
     * @param list<ExtractionBinding> $bindings the extraction-configured stores
     *        this coordinator manages, each paired with its fully-resolved config
     */
    public function __construct(
        array $bindings,
        private readonly Model $defaultModel,
    ) {
        $this->stores = array_map(
            static fn(ExtractionBinding $binding): MemoryStore => $binding->store,
            $bindings,
        );
        $configs = [];
        $marks = [];
        foreach ($bindings as $binding) {
            $id = spl_object_id($binding->store);
            $configs[$id] = $binding->config;
            $marks[$id] = -1;
        }
        $this->configs = $configs;
        $this->marks = $marks;
    }

    public function record(Message $message): void
    {
        $this->pending[] = new BufferedMessage($this->nextSeq, $message);
        $this->nextSeq++;
    }

    /**
     * Queue this store's next background save.
     */
    public function schedule(
        MemoryStore $store,
        ?InvocationContext $invocationContext = null,
        ?TelemetryContext $origin = null,
    ): void {
        $this->enqueue($store, false, $invocationContext, $origin ?? CurrentContext::current());
    }

    /**
     * Queue a save for this store behind its previous save.
     *
     * Returns whether the save was attempted; false when the store is backed
     * off and this request is not a probe.
     */
    public function process(MemoryStore $store): bool
    {
        return $this->enqueue($store, false, null, CurrentContext::current())->await();
    }

    /**
     * Save every store's remaining buffered messages and wait for them.
     *
     * Bypasses backoff. Never raises: saving failures are recorded against the
     * store's backoff state (and its telemetry span) and swallowed.
     */
    public function flush(): void
    {
        foreach ($this->stores as $store) {
            $this->enqueue($store, true, null, null);
        }
        $this->awaitScheduled();
    }

    public function awaitScheduled(): void
    {
        do {
            $chains = $this->chains;
            await($chains);
        } while ($chains !== $this->chains);
    }

    /** @return Future<bool> */
    private function enqueue(
        MemoryStore $store,
        bool $force,
        ?InvocationContext $invocationContext,
        ?TelemetryContext $origin,
    ): Future {
        $id = spl_object_id($store);
        $previous = $this->chains[$id] ?? null;
        $next = async(function () use ($store, $force, $previous, $invocationContext, $origin): bool {
            $previous?->await();

            return ($force || $this->shouldAttempt($store)) && $this->extract($store, $invocationContext, $origin);
        });
        $this->chains[$id] = $next;

        return $next;
    }

    private function extract(
        MemoryStore $store,
        ?InvocationContext $invocationContext,
        ?TelemetryContext $origin,
    ): bool {
        $id = spl_object_id($store);
        $mark = $this->marks[$id] ?? -1;
        $fresh = array_values(array_filter(
            $this->pending,
            static fn(BufferedMessage $buffered): bool => $buffered->seq > $mark,
        ));
        if ($fresh === []) {
            return false;
        }

        $config = $this->configs[$id];

        $filtered = $this->filterMessages($fresh, $config->filter);
        $telemetry = Telemetry::current();
        $spans = new MemorySpans($telemetry);
        $span = null;
        try {
            if ($telemetry->config->enabled) {
                $span = $spans->startMemoryExtractSpan(
                    $store->config()->name,
                    count($filtered),
                    count($fresh) - count($filtered),
                    $config->extractor === null ? null : self::shortName($config->extractor),
                    $origin,
                );
            }
        } catch (\Throwable) {
            // Span creation is independent of the save.
        }
        $scope = $span?->activate();
        $writeError = null;
        $entryCount = 0;
        try {
            if ($filtered !== []) {
                $entryCount = $this->write($store, $filtered, $config->extractor, $invocationContext);
                // Successful write clears the failure streak and ends backoff. A
                // fully filtered (empty) turn never touched the backend, so it
                // leaves backoff state untouched.
                $this->consecutiveFailures[$id] = 0;
                unset($this->backoffCounters[$id]);
            }
            // A sibling may finish while this save is in progress. Publish only
            // committed marks so trimming cannot discard messages that need retry.
            $this->marks[$id] = $fresh[array_key_last($fresh)]->seq;
        } catch (\Throwable $error) {
            $writeError = $error;
            $this->onSaveFailed($store, $mark, $error);
        } finally {
            $scope?->detach();
            $this->trim();
        }
        try {
            $spans->endMemoryExtractSpan($span, $writeError === null ? $entryCount : null, $writeError);
        } catch (\Throwable) {
            // Span export is independent of the save.
        }

        return true;
    }

    /**
     * Save the messages to the store, one of two ways.
     *
     * With an extractor: run it, then write each fact via add. If any write
     * fails the whole batch is re-raised and retried later, so stores should
     * expect duplicate writes.
     * Without an extractor: hand the raw messages to addMessages, passing each
     * message's sequence number so the store can build an idempotency key that
     * survives retries.
     *
     * @param list<BufferedMessage> $buffered
     * @return int the number of entries written (extracted facts, or raw messages)
     */
    private function write(
        MemoryStore $store,
        array $buffered,
        ?Extractor $extractor,
        ?InvocationContext $invocationContext,
    ): int {
        $messages = array_map(
            static fn(BufferedMessage $item): Message => $item->message,
            $buffered,
        );

        if ($extractor !== null) {
            if (!$store instanceof WritableMemoryStore) {
                throw new \LogicException('Extraction store lacks the add sink required for extracted entries.');
            }
            $entries = $extractor->extract($messages, new ExtractorContext($this->defaultModel, $invocationContext));
            $errors = [];
            foreach ($entries as $entry) {
                try {
                    $store->add($entry->content, $entry->metadata);
                } catch (\Throwable $error) {
                    $errors[] = $error;
                }
            }
            if ($errors !== []) {
                throw new AggregateMemoryException(
                    $errors,
                    'failed to write ' . count($errors) . ' of ' . count($entries) . ' extracted entries',
                );
            }

            return count($entries);
        }

        if (!$store instanceof AddMessagesMemoryStore) {
            throw new \LogicException('Extraction store lacks the addMessages sink required for the passthrough.');
        }
        $sequenceNumbers = array_map(
            static fn(BufferedMessage $item): int => $item->seq,
            $buffered,
        );
        $store->addMessages($messages, new AddMessagesContext($sequenceNumbers));

        return count($messages);
    }

    /**
     * Remove excluded content blocks, dropping any message left empty.
     *
     * Builds new messages rather than mutating the inputs, and carries each
     * surviving message's sequence number through so it stays aligned with the
     * filtered batch.
     *
     * @param list<BufferedMessage> $buffered
     * @return list<BufferedMessage>
     */
    private function filterMessages(array $buffered, MemoryMessageFilter $messageFilter): array
    {
        $result = [];
        foreach ($buffered as $item) {
            $message = $item->message;
            $content = array_values(array_filter(
                $message->content,
                fn(ContentBlock $block): bool => !in_array(
                    $this->blockKind($block),
                    $messageFilter->exclude,
                    true,
                ),
            ));
            if ($content === []) {
                continue;
            }
            $result[] = new BufferedMessage(
                $item->seq,
                new Message($message->role, $content, $message->metadata, $message->trackingId),
            );
        }

        return $result;
    }

    /**
     * Return the content block's kind, or null for block kinds outside the
     * extraction filter union (which are always kept).
     */
    private function blockKind(ContentBlock $block): ?MemoryContentBlockType
    {
        return match ($block::class) {
            TextBlock::class => MemoryContentBlockType::Text,
            ToolUseBlock::class => MemoryContentBlockType::ToolUse,
            ToolResultBlock::class => MemoryContentBlockType::ToolResult,
            ImageBlock::class => MemoryContentBlockType::Image,
            DocumentBlock::class => MemoryContentBlockType::Document,
            ReasoningBlock::class => MemoryContentBlockType::ReasoningContent,
            VideoBlock::class => MemoryContentBlockType::Video,
            GuardContentBlock::class => MemoryContentBlockType::GuardContent,
            CitationsBlock::class => MemoryContentBlockType::CitationsContent,
            CachePointBlock::class => MemoryContentBlockType::CachePoint,
            default => null,
        };
    }

    /**
     * Return whether to attempt a save now.
     *
     * A healthy store always attempts. A backed-off store attempts only once
     * every BACKOFF_PROBE_INTERVAL requests (a probe) and skips the rest.
     */
    private function shouldAttempt(MemoryStore $store): bool
    {
        $id = spl_object_id($store);
        if (($this->consecutiveFailures[$id] ?? 0) < self::SAVE_FAILURES_BEFORE_BACKOFF) {
            return true;
        }
        $count = ($this->backoffCounters[$id] ?? 0) + 1;
        $this->backoffCounters[$id] = $count;

        return $count % self::BACKOFF_PROBE_INTERVAL === 0;
    }

    /**
     * Handle a failed save.
     *
     * Rolls the mark back so the messages retry next time. After
     * SAVE_FAILURES_BEFORE_BACKOFF consecutive failures the store enters
     * backoff.
     */
    private function onSaveFailed(MemoryStore $store, int $markBeforeSave, \Throwable $error): void
    {
        $id = spl_object_id($store);
        $this->consecutiveFailures[$id] = ($this->consecutiveFailures[$id] ?? 0) + 1;
        $this->marks[$id] = $markBeforeSave;
    }

    /**
     * Drop buffered messages every store has already saved.
     *
     * A store stuck failing keeps its messages buffered, so the buffer grows
     * until it recovers; this is bounded by the (non-persisted) session.
     */
    private function trim(): void
    {
        if ($this->marks === []) {
            return;
        }
        $minMark = min($this->marks);
        $this->pending = array_values(array_filter(
            $this->pending,
            static fn(BufferedMessage $buffered): bool => $buffered->seq > $minMark,
        ));
    }

    private static function shortName(object $value): string
    {
        return (new \ReflectionClass($value))->getShortName();
    }
}
