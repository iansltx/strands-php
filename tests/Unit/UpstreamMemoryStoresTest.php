<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Memory\SearchOptions;
use Strands\Storage\InMemoryStorage;
use Strands\VendedMemoryStores\FileMemoryStore;
use Strands\VendedMemoryStores\TestMemoryStore as MemoryTestStore;

final class UpstreamMemoryStoresTest extends TestCase
{
    public function testFileStoreNamespacesAndMergesFactsByTopic(): void
    {
        $storage = new InMemoryStorage();
        $store = new FileMemoryStore('alice', $storage);
        $other = new FileMemoryStore('bob', $storage);

        self::assertSame('preferences.md', $store->add("# Preferences\nLikes PHP"));
        $store->add("# Preferences\nLikes strict types");
        $other->add("# Preferences\nLikes Rust");
        $results = $store->search('PHP');

        self::assertCount(1, $results);
        self::assertStringContainsString('Likes PHP', $results[0]->content);
        self::assertStringContainsString('Likes strict types', $results[0]->content);
        self::assertStringNotContainsString('Rust', $results[0]->content);
        self::assertSame('preferences.md', ($results[0]->metadata ?? [])['path'] ?? null);
        self::assertCount(2, $storage->list());
    }

    public function testTestStoreDeduplicatesContentAndRanksKeywordMatches(): void
    {
        $storage = new InMemoryStorage();
        $store = new MemoryTestStore('alice', $storage);
        $id = $store->add('prefers PHP', ['source' => 'user']);

        self::assertSame($id, $store->add(' prefers PHP '));
        $store->add('prefers PHP strict types');
        $results = $store->search('PHP strict', new SearchOptions(1));

        self::assertCount(1, $results);
        self::assertSame('prefers PHP strict types', $results[0]->content);
        self::assertSame(2, ($results[0]->metadata ?? [])['_relevanceScore'] ?? null);
        self::assertSame('user', ($store->search('prefers PHP', new SearchOptions(3))[1]->metadata ?? [])['source'] ?? null);
        self::assertSame([], $store->search(''));
    }

    public function testMalformedPersistentRecordsRaiseControlledError(): void
    {
        $storage = new InMemoryStorage();
        $storage->write('memory/alice/records.json', '[{"content":"missing required fields"}]');
        $store = new MemoryTestStore('alice', $storage);

        $this->expectException(\UnexpectedValueException::class);
        $store->search('missing');
    }

    public function testReadOnlyStoreCannotWrite(): void
    {
        $store = new FileMemoryStore('readonly', new InMemoryStorage(), writable: false);

        $this->expectException(\InvalidArgumentException::class);
        $store->add('fact');
    }

    public function testReopeningStoreReadsLatestPersistedRecords(): void
    {
        $storage = new InMemoryStorage();
        (new MemoryTestStore('alice', $storage))->add('remembers PHP');
        $reopened = new MemoryTestStore('alice', $storage);

        self::assertSame('remembers PHP', $reopened->search('PHP')[0]->content);
    }
}
