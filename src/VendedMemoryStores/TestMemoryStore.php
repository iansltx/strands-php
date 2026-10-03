<?php

declare(strict_types=1);

namespace Strands\VendedMemoryStores;

use Strands\Memory\MemoryEntry;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\SearchOptions;
use Strands\Memory\WritableMemoryStore;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\Storage;
use Strands\Support\Json;

final readonly class TestMemoryStore implements WritableMemoryStore
{
    private Storage $storage;
    private MemoryStoreConfig $configuration;
    private string $key;

    public function __construct(
        string $name = 'test-memory',
        ?Storage $storage = null,
        bool $writable = true,
        bool $ephemeral = false,
        ?string $description = null,
        ?int $maxSearchResults = null,
    ) {
        $this->configuration = new MemoryStoreConfig($name, $description, $maxSearchResults, $writable);
        $this->storage = $storage ?? ($ephemeral ? new InMemoryStorage() : new LocalFileStorage('.strands'));
        $this->key = 'memory/' . $name . '/records.json';
    }

    public function config(): MemoryStoreConfig
    {
        return $this->configuration;
    }

    /** @return list<MemoryEntry> */
    public function search(string $query, ?SearchOptions $options = null): array
    {
        $tokens = array_values(array_unique(array_filter(preg_split('/\W+/u', strtolower($query)) ?: [])));
        if ($tokens === []) {
            return [];
        }
        $scored = [];
        foreach ($this->records() as $record) {
            $words = array_values(array_unique(array_filter(preg_split('/\W+/u', strtolower($record['content'])) ?: [])));
            $score = count(array_intersect($tokens, $words));
            if ($score > 0) {
                $scored[] = ['record' => $record, 'score' => $score];
            }
        }
        usort($scored, static fn(array $left, array $right): int =>
            $right['score'] <=> $left['score'] ?: strcmp($right['record']['createdAt'], $left['record']['createdAt']));
        $limit = ($options ?? new SearchOptions())->maxSearchResults ?? $this->configuration->maxSearchResults ?? 3;

        return array_map(
            static fn(array $item): MemoryEntry => new MemoryEntry(
                $item['record']['content'],
                metadata: array_replace($item['record']['metadata'], ['_relevanceScore' => $item['score']])
            ),
            array_slice($scored, 0, $limit)
        );
    }

    /** @param array<string, mixed>|null $metadata */
    public function add(string $content, ?array $metadata = null): string
    {
        if (!$this->configuration->writable || trim($content) === '') {
            throw new \InvalidArgumentException('Memory store must be writable and content must not be empty.');
        }
        $records = $this->records();
        foreach ($records as $record) {
            if (trim($record['content']) === trim($content)) {
                return $record['id'];
            }
        }
        $id = bin2hex(random_bytes(16));
        $records[] = ['id' => $id, 'content' => $content,
            'createdAt' => sprintf('%.6f', microtime(true)), 'metadata' => $metadata ?? []];
        $this->storage->write($this->key, Json::encode($records));

        return $id;
    }

    /** @return list<array{id: string, content: string, createdAt: string, metadata: array<string, mixed>}> */
    private function records(): array
    {
        $data = $this->storage->read($this->key);
        if ($data === null) {
            return [];
        }
        $parsed = Json::decodeObject($data);
        if (!array_is_list($parsed)) {
            throw new \UnexpectedValueException('Memory record file must be a JSON list.');
        }
        $records = [];
        foreach ($parsed as $record) {
            if (
                !is_array($record) || !is_string($record['id'] ?? null) ||
                !is_string($record['content'] ?? null) || !is_string($record['createdAt'] ?? null)
            ) {
                throw new \UnexpectedValueException('Invalid memory record.');
            }
            $metadata = $record['metadata'] ?? [];
            if (!is_array($metadata)) {
                throw new \UnexpectedValueException('Memory metadata must be an object.');
            }
            foreach (array_keys($metadata) as $key) {
                if (!is_string($key)) {
                    throw new \UnexpectedValueException('Memory metadata keys must be strings.');
                }
            }
            $records[] = ['id' => $record['id'], 'content' => $record['content'],
                'createdAt' => $record['createdAt'], 'metadata' => $metadata];
        }

        return $records;
    }
}
