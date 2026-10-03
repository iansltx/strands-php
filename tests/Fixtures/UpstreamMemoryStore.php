<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Memory\FlushableMemoryStore;
use Strands\Memory\MemoryEntry;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\SearchOptions;
use Strands\Memory\WritableMemoryStore;

final class UpstreamMemoryStore implements WritableMemoryStore, FlushableMemoryStore
{
    /** @var list<string> */
    public array $writes = [];

    public ?SearchOptions $lastOptions = null;
    public int $flushes = 0;

    public function __construct(private readonly MemoryStoreConfig $configuration, private readonly bool $fail = false)
    {
    }

    public function flush(): void
    {
        $this->flushes++;
        if ($this->fail) {
            throw new \RuntimeException('flush failure');
        }
    }

    public function config(): MemoryStoreConfig
    {
        return $this->configuration;
    }

    /** @return list<MemoryEntry> */
    public function search(string $query, ?SearchOptions $options = null): array
    {
        $this->lastOptions = $options;
        if ($this->fail) {
            throw new \RuntimeException('search failure');
        }

        return [new MemoryEntry('Remember <tag> & preferences', metadata: ['query' => $query])];
    }

    /** @param array<string, mixed>|null $metadata */
    public function add(string $content, ?array $metadata = null): mixed
    {
        $this->writes[] = $content;
        if ($this->fail) {
            throw new \RuntimeException('write failure');
        }

        return null;
    }
}
