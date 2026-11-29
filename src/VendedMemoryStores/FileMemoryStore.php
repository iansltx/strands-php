<?php

declare(strict_types=1);

namespace Strands\VendedMemoryStores;

use Strands\Memory\Extraction\ExtractionConfig;
use Strands\Memory\MemoryEntry;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\SearchOptions;
use Strands\Memory\WritableMemoryStore;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\NamespacedStorage;
use Strands\Storage\Storage;
use Strands\Storage\StorageError;

final readonly class FileMemoryStore implements WritableMemoryStore
{
    private Storage $storage;
    private MemoryStoreConfig $configuration;

    public function __construct(
        string $name,
        ?Storage $storage = null,
        bool $writable = true,
        ?string $description = null,
        ?int $maxSearchResults = null,
        ExtractionConfig|bool|null $extraction = null,
    ) {
        $this->configuration = new MemoryStoreConfig($name, $description, $maxSearchResults, $writable, $extraction);
        $backend = $storage ?? new LocalFileStorage('.strands');
        $this->storage = $backend instanceof NamespacedStorage ? $backend : $backend->namespace('memory/' . $name);
    }

    public function config(): MemoryStoreConfig
    {
        return $this->configuration;
    }

    /** @return list<MemoryEntry> */
    public function search(string $query, ?SearchOptions $options = null): array
    {
        $limit = ($options ?? new SearchOptions())->maxSearchResults ?? $this->configuration->maxSearchResults ?? 10;
        $entries = [];
        foreach ($this->storage->search($query) as $result) {
            if (count($entries) >= $limit) {
                break;
            }
            $content = $result->data;
            if ($content === null) {
                try {
                    $content = $this->storage->read($result->key);
                } catch (StorageError) {
                    continue;
                }
            }
            if ($content !== null) {
                $entries[] = new MemoryEntry(trim($content), metadata: ['path' => $result->key, 'score' => $result->score]);
            }
        }

        return $entries;
    }

    /** @param array<string, mixed>|null $metadata */
    public function add(string $content, ?array $metadata = null): string
    {
        if (!$this->configuration->writable) {
            throw new \InvalidArgumentException('Memory store is read-only.');
        }
        if (trim($content) === '') {
            throw new \InvalidArgumentException('Memory content cannot be empty.');
        }
        $lines = explode("\n", $content);
        $heading = preg_replace('/^#+\s*/', '', $lines[0]) ?? $lines[0];
        $slug = preg_replace('/[^a-z0-9\s-]/', '', strtolower($heading)) ?? '';
        $slug = preg_replace('/\s+/', '-', trim($slug)) ?? '';
        $slug = rtrim(substr($slug, 0, 50), '-');
        $key = ($slug !== '' ? $slug : 'entry-' . bin2hex(random_bytes(8))) . '.md';
        $existing = $this->storage->read($key);
        if ($existing !== null && $existing !== '') {
            $facts = trim(implode("\n", array_slice($lines, 1)));
            $content = $facts === '' ? $existing : rtrim($existing) . "\n" . $facts;
        }
        $this->storage->write($key, $content);

        return $key;
    }
}
