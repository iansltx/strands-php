<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Memory\AddMessagesContext;
use Strands\Memory\MemoryEntry;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\SearchOptions;
use Strands\Messages\Message;

/**
 * Shared recording/scaffolding for extraction test stores.
 *
 * Concrete subclasses implement only the write sinks a test needs, mirroring
 * the upstream ``createExtractionStore`` helper's ``sink`` argument.
 */
abstract class ExtractionSinkStore
{
    /** @var list<string> */
    public array $writes = [];

    /** @var list<array<string, mixed>|null> */
    public array $addMetadata = [];

    /** @var list<list<Message>> */
    public array $messageBatches = [];

    /** @var list<AddMessagesContext|null> */
    public array $addMessagesContexts = [];

    /** @var list<\Throwable|null> scripted add outcomes; null resolves as success */
    public array $addOutcomes = [];

    /** @var list<\Throwable|null> scripted add_messages outcomes; null resolves as success */
    public array $addMessagesOutcomes = [];

    public int $addCalls = 0;
    public int $addMessagesCalls = 0;

    /** @var array<string, int> */
    private array $outcomeIndexes = ['add' => 0, 'add_messages' => 0];

    public function __construct(private readonly MemoryStoreConfig $configuration)
    {
    }

    public function config(): MemoryStoreConfig
    {
        return $this->configuration;
    }

    /** @return list<MemoryEntry> */
    public function search(string $query, ?SearchOptions $options = null): array
    {
        return [];
    }

    /** @param array<string, mixed>|null $metadata */
    public function add(string $content, ?array $metadata = null): mixed
    {
        $this->addCalls++;
        $this->writes[] = $content;
        $this->addMetadata[] = $metadata;
        $error = $this->outcome('add', $this->addOutcomes);
        if ($error !== null) {
            throw $error;
        }

        return null;
    }

    /**
     * @param list<Message> $messages
     */
    public function addMessages(array $messages, ?AddMessagesContext $context = null): mixed
    {
        $this->addMessagesCalls++;
        $this->messageBatches[] = $messages;
        $this->addMessagesContexts[] = $context;
        $error = $this->outcome('add_messages', $this->addMessagesOutcomes);
        if ($error !== null) {
            throw $error;
        }

        return null;
    }

    /** @param list<\Throwable|null> $outcomes */
    private function outcome(string $sink, array $outcomes): ?\Throwable
    {
        if ($outcomes === []) {
            return null;
        }
        $index = $this->outcomeIndexes[$sink]++;

        return $outcomes[min($index, count($outcomes) - 1)];
    }
}
