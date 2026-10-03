<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\StorageError;

final class UpstreamStorageTest extends TestCase
{
    public function testNamespacesNormalizeKeysAndIsolateListingAndSearch(): void
    {
        $storage = new InMemoryStorage();
        $storage->write('/other//facts', 'PHP agents');
        $view = $storage->namespace('/agent//')->namespace('memory');
        $view->write('facts', 'PHP agents use tools');
        $view->write('binary', "\0\xff");
        self::assertSame(['binary', 'facts'], $view->list());
        self::assertSame(['facts'], $view->list('fa'));
        self::assertSame("\0\xff", $storage->read('agent/memory/binary'));
        $results = $view->search('TOOLS php');
        self::assertCount(1, $results);
        self::assertSame('facts', $results[0]->key);
        self::assertSame(2.0, $results[0]->score);
        self::assertTrue($view->isEphemeral());
        self::assertSame([], $storage->search('!'));
        $view->delete('binary');
        $view->delete('binary');
        self::assertNull($view->read('binary'));
    }

    public function testInvalidKeysAreRejectedBeforeAnyWrite(): void
    {
        $storage = new InMemoryStorage();
        foreach (['', '/', '../secret', 'a/../b', 'a\\b', "a\0b", './a'] as $key) {
            try {
                $storage->namespace('safe')->write($key, 'secret');
                self::fail('Expected invalid key rejection.');
            } catch (StorageError) {
                self::assertSame([], $storage->list());
            }
        }
    }

    public function testUnicodeKeywordSearchRanksDistinctQueryTerms(): void
    {
        $storage = new InMemoryStorage();
        $storage->write('a', 'Café café');
        $storage->write('b', 'Café 工具');
        self::assertSame(['b', 'a'], array_map(static fn($result): string => $result->key, $storage->search('CAFÉ 工具')));
    }

    public function testFilesystemPersistsBinaryDataAndRejectsSymlinks(): void
    {
        $directory = sys_get_temp_dir() . '/strands-storage-' . bin2hex(random_bytes(6));
        $outside = sys_get_temp_dir() . '/strands-outside-' . bin2hex(random_bytes(6));
        mkdir($outside);
        $storage = new LocalFileStorage($directory);
        try {
            $storage->write('nested/facts', "bytes\0data");
            $restored = new LocalFileStorage($directory);
            self::assertSame("bytes\0data", $restored->read('nested/facts'));
            self::assertSame(['nested/facts'], $restored->list('nested/'));
            self::assertSame([], $restored->list('nested/facts/'));
            self::assertFalse($restored->isEphemeral());
            symlink($outside, $directory . '/escape');
            foreach (['read', 'write', 'delete'] as $method) {
                try {
                    if ($method === 'write') {
                        $storage->write('escape/secret', 'data');
                    } elseif ($method === 'read') {
                        $storage->read('escape/secret');
                    } else {
                        $storage->delete('escape/secret');
                    }
                    self::fail('Expected symlink rejection.');
                } catch (StorageError) {
                    self::assertFileDoesNotExist($outside . '/secret');
                }
            }
            $storage->delete('nested/facts');
            self::assertSame([], $storage->list());
        } finally {
            unlink($directory . '/escape');
            rmdir($directory . '/nested');
            rmdir($directory);
            rmdir($outside);
        }
    }
}
