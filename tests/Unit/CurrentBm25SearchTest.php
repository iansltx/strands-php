<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\Search\Bm25SearchStrategy;
use Strands\Storage\Search\Bm25SearchStrategyConfig;
use Strands\Storage\StorageSearchResult;

final class CurrentBm25SearchTest extends TestCase
{
    private string $directory;
    private Bm25SearchStrategy $strategy;
    private LocalFileStorage $storage;

    /** @var list<Bm25SearchStrategy> */
    private array $strategies = [];

    protected function setUp(): void
    {
        if (!class_exists(PDO::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The optional PDO SQLite driver is required for actual FTS5 tests.');
        }
        $this->directory = sys_get_temp_dir() . '/strands-bm25-' . bin2hex(random_bytes(8));
        $this->strategy = $this->newStrategy();
        $this->storage = new LocalFileStorage($this->directory . '/documents', $this->strategy);
    }

    protected function tearDown(): void
    {
        foreach ($this->strategies as $strategy) {
            $strategy->close();
        }
        if (!isset($this->directory) || !is_dir($this->directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo) {
                if ($entry->isDir() && !$entry->isLink()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function queries(): iterable
    {
        yield 'empty' => ['', null];
        yield 'punctuation' => ['! * () : "', null];
        yield 'stop words' => ['the and is', null];
        yield 'single characters' => ['a I x é 工', null];
        yield 'stop words and short terms' => ['the authentication flow x', 'authentication* flow*'];
        yield 'sorted and lowercased' => ['OAuth authentication tokens', 'authentication* oauth* tokens*'];
        yield 'distinct terms' => ['TOKEN token Token', 'token*'];
        yield 'FTS operators are natural language' => ['"auth" OR deploy* NOT flow', 'auth* deploy* flow*'];
        yield 'unicode and underscores' => ['工具 CAFÉ foo_bar', 'café* foo_bar* 工具*'];
        yield 'TS natural language example' => [
            'What did the charity race raise awareness for?',
            'awareness* charity* race* raise*',
        ];
        yield 'less common upstream stop words' => [
            'although dare either every further need ought shall unless used yet deploy',
            'deploy*',
        ];
    }

    #[DataProvider('queries')]
    public function testBuildsCurrentUpstreamFtsQuery(string $query, ?string $expected): void
    {
        self::assertSame($expected, Bm25SearchStrategy::buildQuery($query));
    }

    public function testUsesAnActualFts5VirtualTableAndTheDefaultSiblingPath(): void
    {
        self::assertTrue($this->strategy->requiresHostFs);
        self::assertNull(new Bm25SearchStrategyConfig()->dbPath);
        self::assertFileDoesNotExist($this->defaultDatabase());
        $this->storage->write('auth.md', 'OAuth2 authentication flow');

        self::assertFileExists($this->defaultDatabase());
        self::assertSame(['auth.md'], $this->storage->list());
        $connection = new PDO('sqlite:' . $this->defaultDatabase());
        self::assertSame(
            'CREATE VIRTUAL TABLE documents USING fts5(key, content)',
            self::query($connection, "SELECT sql FROM sqlite_master WHERE name = 'documents'")->fetchColumn(),
        );
        self::assertSame(
            'auth.md',
            self::query($connection, "SELECT key FROM documents WHERE documents MATCH 'authent*'")->fetchColumn(),
        );
        self::assertSame(
            md5('OAuth2 authentication flow'),
            self::query($connection, "SELECT hash FROM doc_hashes WHERE key = 'auth.md'")->fetchColumn(),
        );
    }

    public function testMatchesAllQueryPrefixesAndIgnoresStopWords(): void
    {
        $this->storage->write('auth.md', 'Users authenticate via OAuth2 with JWT tokens.');
        $this->storage->write('deploy.md', 'Deployment pipelines use OAuth2.');
        $this->storage->write('testing.md', 'Integration testing uses JWT.');

        self::assertSame(['auth.md'], self::keys($this->storage->search('the authent JWT tok')));
        self::assertSame([], $this->storage->search('authenticate deployment'));
        self::assertSame([], $this->storage->search('kubernetes cluster networking'));
        self::assertSame([], $this->storage->search('"authent" OR deploy*'));
    }

    public function testUsesNormalizedNegativeFtsRankAndReturnsBestFirstWithoutData(): void
    {
        $this->storage->write('short.md', 'authentication authentication authentication tokens');
        $this->storage->write('long.md', 'authentication tokens ' . str_repeat('unrelated ', 100));
        $this->storage->write('other.md', 'Deployment pipelines');
        $results = $this->storage->search('authentication tokens');
        self::assertSame(['short.md', 'long.md'], self::keys($results));
        self::assertGreaterThan($results[1]->score, $results[0]->score);

        $connection = new PDO('sqlite:' . $this->defaultDatabase());
        /** @var list<array{key: string, rank: float}> $rows */
        $rows = self::query(
            $connection,
            "SELECT key, rank FROM documents WHERE documents MATCH 'authentication* tokens*' ORDER BY rank, rowid",
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($results as $index => $result) {
            self::assertLessThan(0.0, $rows[$index]['rank']);
            $rawScore = -$rows[$index]['rank'];
            self::assertEqualsWithDelta($rawScore / (1.0 + $rawScore), $result->score, 1.0e-15);
            self::assertGreaterThan(0.0, $result->score);
            self::assertLessThanOrEqual(1.0, $result->score);
            self::assertNull($result->data);
        }
    }

    public function testEqualRanksKeepDeterministicRowOrderAcrossReopening(): void
    {
        $this->storage->write('z.md', 'authentication');
        $this->storage->write('a.md', 'authentication');
        for ($iteration = 0; $iteration < 3; $iteration++) {
            $results = $this->storage->search('authentication');
            self::assertSame(['z.md', 'a.md'], self::keys($results));
            self::assertSame($results[0]->score, $results[1]->score);
            $this->strategy->close();
        }
    }

    public function testPreexistingFilesAreNotImplicitlyBackfilled(): void
    {
        $unindexed = new LocalFileStorage($this->storage->baseDirectory);
        $unindexed->write('legacy.md', 'authentication flow');
        self::assertSame([], $this->storage->search('authentication'));
        self::assertFileExists($this->defaultDatabase());

        $this->storage->write('current.md', 'authentication flow');
        self::assertSame(['current.md'], self::keys($this->storage->search('authentication')));
        $this->storage->write('legacy.md', 'authentication flow');
        self::assertSame(['current.md', 'legacy.md'], self::keys($this->storage->search('authentication')));
    }

    public function testSearchingNeverReadsOrRefreshesFiles(): void
    {
        $this->strategy->index($this->storage, 'manual.md', 'authentication flow');
        self::assertNull($this->storage->read('manual.md'));
        self::assertSame(['manual.md'], self::keys($this->storage->search('authentication')));

        $this->storage->write('mutable.md', 'deployment pipelines');
        file_put_contents($this->storage->baseDirectory . '/mutable.md', 'authentication flow');
        self::assertSame(['manual.md'], self::keys($this->storage->search('authentication')));
        self::assertSame(['mutable.md'], self::keys($this->storage->search('deployment')));
    }

    public function testDeletionRetainsTheIndexedDocumentExactlyAsUpstream(): void
    {
        $this->storage->write('deleted.md', 'authentication flow');
        $before = $this->storage->search('authentication');
        $this->storage->delete('deleted.md');
        $this->storage->delete('deleted.md');
        self::assertNull($this->storage->read('deleted.md'));
        self::assertSame([], $this->storage->list());
        self::assertEquals($before, $this->storage->search('authentication'));
        $this->strategy->close();
        self::assertEquals($before, $this->storage->search('authentication'));
    }

    public function testChangedDataReplacesTheDocumentAndItsHash(): void
    {
        $this->storage->write('mutable.md', 'authentication protocols');
        self::assertSame(['mutable.md'], self::keys($this->storage->search('authentication')));
        $this->storage->write('mutable.md', 'deployment pipelines');
        self::assertSame([], $this->storage->search('authentication'));
        self::assertSame(['mutable.md'], self::keys($this->storage->search('deployment pipelines')));

        $connection = new PDO('sqlite:' . $this->defaultDatabase());
        self::assertSame(1, self::query($connection, 'SELECT count(*) FROM documents')->fetchColumn());
        self::assertSame(1, self::query($connection, 'SELECT count(*) FROM doc_hashes')->fetchColumn());
        self::assertSame(
            md5('deployment pipelines'),
            self::query($connection, "SELECT hash FROM doc_hashes WHERE key = 'mutable.md'")->fetchColumn(),
        );
    }

    public function testUnchangedWritesDoNotModifyTheIndexOrCommit(): void
    {
        $this->storage->write('doc.md', 'authentication flow');
        $this->storage->write('other.md', 'deployment pipelines');
        $connection = new PDO('sqlite:' . $this->defaultDatabase());
        $version = self::query($connection, 'PRAGMA data_version')->fetchColumn();
        $rowId = self::query($connection, "SELECT rowid FROM documents WHERE key = 'doc.md'")->fetchColumn();
        $sameDirectory = new LocalFileStorage($this->storage->baseDirectory . '/./', $this->strategy);
        for ($iteration = 0; $iteration < 10; $iteration++) {
            $sameDirectory->write('doc.md', 'authentication flow');
        }

        self::assertSame($version, self::query($connection, 'PRAGMA data_version')->fetchColumn());
        self::assertSame(
            $rowId,
            self::query($connection, "SELECT rowid FROM documents WHERE key = 'doc.md'")->fetchColumn(),
        );
        self::assertCount(1, $this->storage->search('authentication'));
        $sameDirectory->write('doc.md', 'authentication tokens');
        self::assertNotSame($version, self::query($connection, 'PRAGMA data_version')->fetchColumn());
    }

    public function testFailedUpsertRollsBackContentAndHashTogether(): void
    {
        $this->storage->write('doc.md', 'authentication flow');
        $connection = new PDO('sqlite:' . $this->defaultDatabase());
        $connection->exec(
            "CREATE TRIGGER reject_hash BEFORE INSERT ON doc_hashes BEGIN SELECT RAISE(ABORT, 'hash rejected'); END",
        );
        try {
            $this->strategy->index($this->storage, 'doc.md', 'deployment pipeline');
            self::fail('Expected the SQLite trigger to reject the hash update.');
        } catch (PDOException $error) {
            self::assertStringContainsString('hash rejected', $error->getMessage());
        }
        self::assertSame(['doc.md'], self::keys($this->storage->search('authentication')));
        self::assertSame([], $this->storage->search('deployment'));
        self::assertSame(
            md5('authentication flow'),
            self::query($connection, "SELECT hash FROM doc_hashes WHERE key = 'doc.md'")->fetchColumn(),
        );
        $connection->exec('DROP TRIGGER reject_hash');
        $this->strategy->index($this->storage, 'doc.md', 'deployment pipeline');
        self::assertSame(['doc.md'], self::keys($this->storage->search('deployment')));
    }

    public function testEmptyQueriesAndHiddenBasenamesDoNotOpenADatabase(): void
    {
        foreach (['', 'the and is', 'a I x é', '*** ()'] as $query) {
            self::assertSame([], $this->storage->search($query));
        }
        $this->storage->write('.hidden', 'authentication');
        $this->storage->write('notes/.hidden.md', 'authentication');
        self::assertFileDoesNotExist($this->defaultDatabase());
        $this->strategy->close();
        $this->strategy->close();

        $this->storage->write('visible.md', 'deployment');
        $this->storage->write('.private/visible.md', 'authentication');
        self::assertSame(['.private/visible.md'], self::keys($this->storage->search('authentication')));
    }

    public function testEmptyIndexAndNonmatchesReturnEmptyResults(): void
    {
        self::assertSame([], $this->storage->search('authentication'));
        $this->storage->write('empty.md', '');
        $this->storage->write('binary.bin', "\x80\x81\x82\xff");
        self::assertSame([], $this->storage->search('anything'));
        self::assertSame([], $this->storage->search('authentication'));
        // FTS5 indexes the key too, including the extension, even for empty content.
        self::assertSame(['empty.md'], self::keys($this->storage->search('empty')));
        self::assertSame(['empty.md'], self::keys($this->storage->search('md')));
    }

    public function testSubdirectoryKeysUnicodeAndSpecialCharactersUseFts5Tokenization(): void
    {
        $this->storage->write('notes/auth.md', 'C++ error(404) Python3 CAFÉ 工具 OAuth2 authentication');
        self::assertSame(['notes/auth.md'], self::keys($this->storage->search('python3 CAFÉ 工具')));
        self::assertSame(['notes/auth.md'], self::keys($this->storage->search('oauth2 auth')));
        self::assertSame(['notes/auth.md'], self::keys($this->storage->search('notes')));
    }

    public function testInvalidUtf8IsReplacedButHashUsesTheOriginalBytes(): void
    {
        $substitute = mb_substitute_character();
        mb_substitute_character('none');
        try {
            $bytes = "authentication \x80\xff";
            $this->storage->write('binary.bin', $bytes);
            self::assertSame('none', mb_substitute_character());
            self::assertSame(['binary.bin'], self::keys($this->storage->search('authentication')));
            $connection = new PDO('sqlite:' . $this->defaultDatabase());
            self::assertSame(
                "authentication \u{FFFD}\u{FFFD}",
                self::query($connection, "SELECT content FROM documents WHERE key = 'binary.bin'")->fetchColumn(),
            );
            self::assertSame(
                md5($bytes),
                self::query($connection, "SELECT hash FROM doc_hashes WHERE key = 'binary.bin'")->fetchColumn(),
            );
            $this->storage->write('binary.bin', "authentication \x81\xfe");
            self::assertSame(
                md5("authentication \x81\xfe"),
                self::query($connection, "SELECT hash FROM doc_hashes WHERE key = 'binary.bin'")->fetchColumn(),
            );
        } finally {
            mb_substitute_character($substitute);
        }
    }

    public function testDirectoryRootedNamespacesKeepSeparateIndexesWhenAlternating(): void
    {
        $a = new LocalFileStorage($this->directory . '/memory/a', $this->strategy);
        $b = new LocalFileStorage($this->directory . '/memory/b', $this->strategy);
        $a->write('notes.md', 'OAuth2 authentication flow');
        $b->write('notes.md', 'ECS deployment pipeline');
        for ($iteration = 0; $iteration < 3; $iteration++) {
            self::assertSame(['notes.md'], self::keys($a->search('authentication')));
            self::assertSame(['notes.md'], self::keys($b->search('deployment')));
            self::assertSame([], $a->search('deployment'));
            self::assertSame([], $b->search('authentication'));
        }
        self::assertFileExists($this->directory . '/memory/.__strands_a-fts5.sqlite');
        self::assertFileExists($this->directory . '/memory/.__strands_b-fts5.sqlite');
        self::assertFileDoesNotExist($this->directory . '/.__strands_memory-fts5.sqlite');
    }

    public function testNamespacesKeepScopeRelativeKeysAndIndependentWriteTimeIndexes(): void
    {
        $a = $this->storage->namespace('/memory//a/');
        $b = $this->storage->namespace('memory')->namespace('b');
        $nested = $a->namespace('nested');
        $a->write('notes.md', 'OAuth2 authentication flow');
        $b->write('notes.md', 'ECS deployment pipeline');
        $nested->write('extra.md', 'authentication tokens');
        for ($iteration = 0; $iteration < 3; $iteration++) {
            self::assertSame(['notes.md'], self::keys($a->search('authentication')));
            self::assertSame(['notes.md'], self::keys($b->search('deployment')));
            self::assertSame(['extra.md'], self::keys($nested->search('authentication')));
            self::assertSame([], $a->search('deployment'));
            self::assertSame([], $b->search('authentication'));
            self::assertSame([], $a->search('memory'));
        }
        self::assertSame([], $this->storage->search('authentication'));
        $this->storage->write('memory/a/notes.md', 'deployment pipeline');
        self::assertSame(['notes.md'], self::keys($a->search('authentication')));
        self::assertSame([], $a->search('deployment'));
        $a->write('notes.md', 'deployment pipeline');
        self::assertSame([], $a->search('authentication'));
        self::assertSame(['notes.md'], self::keys($a->search('deployment')));
        self::assertSame([
            'memory/a/nested/extra.md', 'memory/a/notes.md', 'memory/b/notes.md',
        ], $this->storage->list());
        self::assertFileExists($this->storage->baseDirectory . '/memory/.__strands_a-fts5.sqlite');
        self::assertFileExists($this->storage->baseDirectory . '/memory/.__strands_b-fts5.sqlite');
        self::assertFileExists($this->storage->baseDirectory . '/memory/a/.__strands_nested-fts5.sqlite');
    }

    public function testSiblingAndRootDocumentsCannotChangeANamespaceRank(): void
    {
        $a = $this->storage->namespace('memory/a');
        $b = $this->storage->namespace('memory/b');
        $a->write('short.md', 'authentication authentication tokens');
        $a->write('long.md', 'authentication tokens ' . str_repeat('unrelated ', 30));
        $before = $a->search('authentication tokens');
        $baseline = new LocalFileStorage($this->directory . '/baseline', $this->strategy);
        $baseline->write('short.md', 'authentication authentication tokens');
        $baseline->write('long.md', 'authentication tokens ' . str_repeat('unrelated ', 30));
        self::assertEquals($baseline->search('authentication tokens'), $before);
        for ($index = 0; $index < 20; $index++) {
            $b->write('sibling-' . $index . '.md', 'authentication authentication authentication tokens');
            $this->storage->write('root-' . $index . '.md', 'authentication tokens unrelated');
        }
        self::assertEquals($before, $a->search('authentication tokens'));
        $this->strategy->close();
        self::assertEquals($before, $a->search('authentication tokens'));
    }

    public function testDirectStrategyCallsResolveLocalNamespaceDirectoriesWithoutReflection(): void
    {
        $view = $this->storage->namespace('memory/a');
        $this->strategy->index($view, 'doc.md', 'authentication');
        self::assertSame(['doc.md'], self::keys($this->strategy->search($view, 'authentication')));
        self::assertSame(['doc.md'], self::keys($view->search('authentication')));
        self::assertSame([], $this->storage->search('authentication'));
        $sameDirectory = new LocalFileStorage($this->storage->baseDirectory . '/memory/a', $this->strategy);
        self::assertSame(['doc.md'], self::keys($sameDirectory->search('authentication')));
    }

    public function testOneConnectionPerCanonicalDirectoryIsReusedAndCloseDropsAllOfThem(): void
    {
        $a = new LocalFileStorage($this->directory . '/a', $this->strategy);
        $b = new LocalFileStorage($this->directory . '/b', $this->strategy);
        $a->write('doc.md', 'authentication');
        $b->write('doc.md', 'deployment');
        $databaseA = $this->directory . '/.__strands_a-fts5.sqlite';
        $databaseB = $this->directory . '/.__strands_b-fts5.sqlite';
        // An open SQLite connection can still read its inode after a rename. A
        // reopened connection would instead create a new, empty database here.
        rename($databaseA, $databaseA . '.old');
        rename($databaseB, $databaseB . '.old');
        $aliasA = new LocalFileStorage($this->directory . '/a/./', $this->strategy);
        for ($iteration = 0; $iteration < 3; $iteration++) {
            self::assertSame(['doc.md'], self::keys($aliasA->search('authentication')));
            self::assertSame(['doc.md'], self::keys($b->search('deployment')));
        }
        self::assertFileDoesNotExist($databaseA);
        self::assertFileDoesNotExist($databaseB);

        $this->strategy->close();
        $this->strategy->close();
        self::assertSame([], $a->search('authentication'));
        self::assertSame([], $b->search('deployment'));
        self::assertFileExists($databaseA);
        self::assertFileExists($databaseB);
    }

    public function testPersistedIndexesReopenWithoutBackfillingAndCanBeUpdated(): void
    {
        $this->storage->write('doc.md', 'authentication flow');
        $this->strategy->close();
        $this->storage->write('doc.md', 'authentication flow');
        self::assertSame(['doc.md'], self::keys($this->storage->search('authentication')));
        $this->strategy->close();

        $newStorage = new LocalFileStorage($this->storage->baseDirectory, $this->newStrategy());
        self::assertSame(['doc.md'], self::keys($newStorage->search('authentication')));
        $newStorage->write('doc.md', 'deployment pipeline');
        self::assertSame([], $newStorage->search('authentication'));
        self::assertSame(['doc.md'], self::keys($newStorage->search('deployment')));
    }

    public function testExplicitDatabasePathRejectsASecondDirectoryForIndexAndSearch(): void
    {
        $database = $this->directory . '/custom.sqlite';
        $strategy = $this->newStrategy(new Bm25SearchStrategyConfig(dbPath: $database));
        $a = new LocalFileStorage($this->directory . '/a', $strategy);
        $b = new LocalFileStorage($this->directory . '/b', $strategy);
        $a->write('doc.md', 'authentication');
        self::assertFileExists($database);
        $sameDirectory = new LocalFileStorage($a->baseDirectory . '/./', $strategy);
        self::assertSame(['doc.md'], self::keys($sameDirectory->search('authentication')));

        foreach (['index', 'search'] as $operation) {
            try {
                if ($operation === 'index') {
                    $strategy->index($b, 'doc.md', 'deployment');
                } else {
                    $strategy->search($b, 'deployment');
                }
                self::fail('Expected a second directory to be rejected.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString("dbPath '{$database}'", $error->getMessage());
                self::assertStringContainsString(
                    "already indexes '{$a->baseDirectory}' and cannot also index '{$b->baseDirectory}'",
                    $error->getMessage(),
                );
            }
        }
        // Just as upstream, non-indexing operations do not try to bind another directory.
        $strategy->index($b, '.hidden', 'deployment');
        self::assertSame([], $strategy->search($b, 'the and is'));
        self::assertSame(['doc.md'], self::keys($a->search('authentication')));
    }

    public function testCloseAllowsAnExplicitInMemoryDatabaseToBindAnotherDirectory(): void
    {
        $strategy = $this->newStrategy(new Bm25SearchStrategyConfig(dbPath: ':memory:'));
        $a = new LocalFileStorage($this->directory . '/a', $strategy);
        $b = new LocalFileStorage($this->directory . '/b', $strategy);
        $a->write('doc.md', 'authentication');
        self::assertSame(['doc.md'], self::keys($a->search('authentication')));
        $strategy->close();
        self::assertSame([], $b->search('authentication'));
        $b->write('doc.md', 'deployment');
        self::assertSame(['doc.md'], self::keys($b->search('deployment')));
        $strategy->close();
        self::assertSame([], $b->search('deployment'));
    }

    public function testFailedDatabaseOpenIsNotCachedAndCanBeRetried(): void
    {
        $database = $this->directory . '/missing/custom.sqlite';
        $strategy = $this->newStrategy(new Bm25SearchStrategyConfig(dbPath: $database));
        try {
            $strategy->index($this->storage, 'doc.md', 'authentication');
            self::fail('Expected a missing database parent directory to prevent opening.');
        } catch (PDOException $error) {
            self::assertStringContainsString('unable to open database file', $error->getMessage());
        }
        mkdir(dirname($database));
        $strategy->index($this->storage, 'doc.md', 'authentication');
        self::assertSame(['doc.md'], self::keys($strategy->search($this->storage, 'authentication')));
    }

    public function testUnsupportedStorageAndNonlocalNamespacesDoNotFallBackToKeywordSearch(): void
    {
        $memory = new InMemoryStorage();
        $memory->write('doc.md', 'authentication');
        $namespace = $memory->namespace('memory');
        foreach ([$memory, $namespace] as $storage) {
            foreach (['index', 'search'] as $operation) {
                try {
                    if ($operation === 'index') {
                        $this->strategy->index($storage, 'doc.md', 'authentication');
                    } else {
                        $this->strategy->search($storage, 'authentication');
                    }
                    self::fail('Expected storage without a public filesystem directory to be rejected.');
                } catch (\InvalidArgumentException $error) {
                    self::assertStringContainsString('requires LocalFileStorage', $error->getMessage());
                }
            }
        }
        self::assertFileDoesNotExist($this->defaultDatabase());
    }

    private static function query(PDO $connection, string $sql): PDOStatement
    {
        $statement = $connection->query($sql);
        self::assertInstanceOf(PDOStatement::class, $statement);

        return $statement;
    }

    private function newStrategy(?Bm25SearchStrategyConfig $config = null): Bm25SearchStrategy
    {
        $strategy = new Bm25SearchStrategy($config);
        $this->strategies[] = $strategy;

        return $strategy;
    }

    private function defaultDatabase(): string
    {
        return $this->directory . '/.__strands_documents-fts5.sqlite';
    }

    /**
     * @param list<StorageSearchResult> $results
     * @return list<string>
     */
    private static function keys(array $results): array
    {
        return array_map(static fn(StorageSearchResult $result): string => $result->key, $results);
    }
}
