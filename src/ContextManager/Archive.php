<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Messages\CachePointBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\SummaryBlock;
use Strands\Messages\ToolReferenceBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Session\SessionCodec;
use Strands\Storage\NamespacedStorage;
use Strands\Storage\Storage;
use Strands\Support\Json;

/**
 * Namespaced storage wrapper for persisting offloaded content blocks.
 *
 * When the ContextManager offloads content, the original is persisted here
 * so the agent can retrieve it on demand via the retrieval tool.
 */
class Archive
{
    private const ARCHIVE_PREFIX = 'context';

    private readonly Storage $baseStorage;

    private readonly string $sessionId;

    private readonly Storage $storage;

    public function __construct(
        Storage $storage,
        string $sessionId,
        string $agentId,
        bool $customArchiveNamespace = false,
    ) {
        $this->baseStorage = $storage;
        $this->sessionId = $sessionId;
        $this->storage = $customArchiveNamespace && $storage instanceof NamespacedStorage
            ? $storage
            : $storage->namespace(self::ARCHIVE_PREFIX . '/' . $sessionId . '/scopes/agent/' . $agentId);
    }

    /** Name of the base storage class, for diagnostic logging. */
    public function storageTypeName(): string
    {
        $class = $this->baseStorage::class;
        $separator = strrpos($class, '\\');
        if ($separator === false) {
            return $class;
        }

        return substr($class, $separator + 1);
    }

    /**
     * Store a content block and return its deterministic reference key.
     *
     * With keepExisting, an entry already stored under the key is left untouched.
     */
    public function store(
        string $blockId,
        int $blockIndex,
        string $data,
        bool $keepExisting = false,
    ): string {
        $key = $blockId . '_' . $blockIndex;
        if ($keepExisting && $this->storage->read($key) !== null) {
            return $key;
        }
        $this->storage->write($key, $data);

        return $key;
    }

    /**
     * Compute deterministic reference keys for a content block.
     *
     * @return list<string>
     */
    public function refsFor(ContentBlock $block, Message $message, int $blockIndex): array
    {
        if ($block instanceof ToolResultBlock) {
            $refs = [];
            for ($index = 0, $count = count($block->content); $index < $count; $index++) {
                $refs[] = $block->toolUseId . '_' . $index;
            }

            return $refs;
        }

        return [($message->trackingId ?? 'unknown') . '_' . $blockIndex];
    }

    /** Persist the original before returning its retrievable reference. Tool results use a group reference. */
    public function ensureArchived(ContentBlock $block, Message $message, int $blockIndex): ?string
    {
        if ($block instanceof ToolResultBlock) {
            return $this->ensureToolResultArchived($block);
        }
        if (!self::isArchivable($block)) {
            return null;
        }

        $id = $message->trackingId ?? 'unknown';
        $data = $this->encode($block->toArray());
        $original = $this->storage->read($id . '_' . $blockIndex);
        if ($original === null) {
            return $this->store($id, $blockIndex, $data, keepExisting: true);
        }
        if ($original === $data) {
            return $id . '_' . $blockIndex;
        }

        // History merges and edits can bring a different block to an already archived position.
        return $this->store($id . '-' . self::digest($data), $blockIndex, $data, keepExisting: true);
    }

    private function ensureToolResultArchived(ToolResultBlock $block): ?string
    {
        if ($block->content === []) {
            return null;
        }
        foreach ($block->content as $item) {
            if ($item instanceof OffloadedBlock) {
                $ref = $item->ref;

                return $ref !== null && ($this->keysOf($ref) !== [] || $this->storage->read($ref) !== null) ? $ref : null;
            }
            if (!self::isArchivable($item)) {
                return null;
            }
        }

        $data = array_map(fn (ContentBlock $item): string => $this->encode($item->toArray()), $block->content);
        $id = $block->toolUseId;
        $prefix = $id . '_';
        $present = [];
        foreach ($this->keysOf($id) as $key) {
            $index = (int) substr($key, strlen($prefix));
            if (!isset($data[$index]) || $this->storage->read($key) !== $data[$index]) {
                $id .= '-' . self::digest($this->encode($block->toArray()));
                $present = [];
                break;
            }
            $present[$index] = true;
        }
        foreach ($data as $index => $item) {
            if (!isset($present[$index])) {
                $this->store($id, $index, $item, keepExisting: true);
            }
        }

        return $id;
    }

    /**
     * Eagerly persist all archivable blocks from a message.
     *
     * With keepExisting, entries already stored under a block's key are left
     * untouched. Tool uses, reasoning content, and cache points are not
     * archivable. Failures on individual blocks are swallowed so the remaining
     * blocks are still archived.
     *
     * @param list<string>|null $skipToolUseIds
     */
    public function storeMessage(Message $message, ?array $skipToolUseIds = null, bool $keepExisting = false): void
    {
        foreach ($message->content as $blockIndex => $block) {
            if ($block instanceof ToolResultBlock) {
                if (
                    self::isSkippedToolResult($block->toolUseId, $skipToolUseIds)
                    || !array_all($block->content, self::isArchivable(...))
                ) {
                    continue;
                }
                $this->storeToolResult($block, $keepExisting);
                continue;
            }

            if (!self::isArchivable($block)) {
                continue;
            }

            try {
                $this->store(
                    $message->trackingId ?? 'unknown',
                    $blockIndex,
                    $this->encode($block->toArray()),
                    $keepExisting,
                );
            } catch (\Throwable) {
                // Upstream logs a warning and continues; nothing is logged here.
            }
        }
    }

    /** @param list<Message> $messages */
    public function storeRemoved(array $messages): string
    {
        if ($messages === []) {
            throw new \InvalidArgumentException('Removed content requires at least one message.');
        }
        $data = $this->encode(array_map(static fn (Message $message): array => $message->toArray(), $messages));
        $digest = self::digest($data);
        $trackingId = $messages[0]->trackingId ?? '';
        $id = 'removed-' . ($trackingId === '' ? $digest : $trackingId . '-' . $digest);
        $this->store($id, 0, $data, keepExisting: true);

        return $id;
    }

    private static function digest(string $data): string
    {
        return substr(hash('sha256', $data), 0, 32);
    }

    private static function isArchivable(ContentBlock $block): bool
    {
        return !$block instanceof OffloadedBlock && !$block instanceof InjectedBlock && !$block instanceof SummaryBlock
            && !$block instanceof ToolUseBlock && !$block instanceof ToolReferenceBlock
            && !$block instanceof ReasoningBlock && !$block instanceof CachePointBlock;
    }

    /** Store each sub-block of a tool result individually. */
    private function storeToolResult(ToolResultBlock $block, bool $keepExisting): void
    {
        foreach ($block->content as $blockIndex => $item) {
            try {
                $this->store(
                    $block->toolUseId,
                    $blockIndex,
                    $this->encode($item->toArray()),
                    $keepExisting,
                );
            } catch (\Throwable) {
                // Upstream logs a warning and continues; keep archiving remaining sub-blocks.
            }
        }
    }

    /** Retrieve an archived block by reference. Returns null if not found. */
    public function retrieve(string $reference): mixed
    {
        $data = $this->storage->read($reference);
        if ($data === null) {
            return null;
        }

        return $this->decode($data);
    }

    /**
     * List all archived reference keys.
     *
     * @return list<string>
     */
    public function list(string $prefix = ''): array
    {
        return $this->storage->list($prefix);
    }

    /** @return list<string> */
    public function keysOf(string $id): array
    {
        $prefix = $id . '_';
        $indices = [];
        foreach ($this->list($prefix) as $key) {
            $suffix = substr($key, strlen($prefix));
            if (str_starts_with($key, $prefix) && ctype_digit($suffix)) {
                $indices[$key] = (int) $suffix;
            }
        }
        asort($indices, SORT_NUMERIC);

        return array_keys($indices);
    }

    /** Delete a archived entry. */
    public function delete(string $reference): void
    {
        $this->storage->delete($reference);
    }

    /**
     * Serialize all archive entries for snapshot persistence.
     *
     * @return array<string, mixed>
     */
    public function takeSnapshot(): array
    {
        $entries = [];
        foreach ($this->list() as $key) {
            $data = $this->storage->read($key);
            if ($data !== null) {
                $entries[$key] = $this->decode($data);
            }
        }

        return $entries;
    }

    /**
     * Restore archive entries from a previously captured snapshot.
     *
     * @param array<string, mixed> $entries
     */
    public function loadSnapshot(array $entries): void
    {
        foreach ($entries as $key => $value) {
            $this->storage->write($key, $this->encode($value));
        }
    }

    /** Delete all entries in this agent's archive namespace. */
    public function clear(): void
    {
        foreach ($this->list() as $key) {
            $this->storage->delete($key);
        }
    }

    /**
     * Delete all archive data for this session across all agents.
     *
     * Unlike clear(), which is scoped to this agent's namespace, this scans
     * context/<sessionId>/ on the base storage to remove data from every
     * agent that wrote to the session. Caller-scoped archive roots may be shared
     * beyond this session, so their data is left to the caller.
     */
    public function clearSession(): void
    {
        if ($this->storage === $this->baseStorage) {
            return;
        }

        $prefix = self::ARCHIVE_PREFIX . '/' . $this->sessionId . '/';
        foreach ($this->baseStorage->list($prefix) as $key) {
            $this->baseStorage->delete($key);
        }
    }

    /**
     * Upstream treats an empty skip set as falsy, so an empty list skips nothing.
     *
     * @param list<string>|null $skipToolUseIds
     */
    private static function isSkippedToolResult(string $toolUseId, ?array $skipToolUseIds): bool
    {
        return is_array($skipToolUseIds)
            && $skipToolUseIds !== []
            && in_array($toolUseId, $skipToolUseIds, true);
    }

    private function encode(mixed $value): string
    {
        return Json::encode(SessionCodec::encode($value));
    }

    private function decode(string $data): mixed
    {
        return SessionCodec::decode(Json::decodeObject($data));
    }
}
