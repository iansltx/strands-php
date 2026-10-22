<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\ContextManager\Stash;
use Strands\Memory\SearchOptions;
use Strands\Sandbox\FileInfo;
use Strands\Sandbox\Sandbox;
use Strands\Sandbox\SandboxError;
use Strands\Sandbox\SandboxPathNotFoundError;
use Strands\Storage\AbstractStorage;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\NamespacedStorage;
use Strands\Storage\S3Storage;
use Strands\Storage\Search\Bm25SearchStrategy;
use Strands\Storage\Search\KeywordSearchStrategy;
use Strands\Storage\Search\SearchStrategy;
use Strands\Storage\Storage;
use Strands\Storage\StorageError;
use Strands\Storage\StorageSearchResult;
use Strands\VendedMemoryStores\FileMemoryStore;

final class CurrentStorageNamespaceParityTest extends TestCase
{
    private string $directory;

    /** @var list<Bm25SearchStrategy> */
    private array $strategies = [];

    protected function setUp(): void
    {
        $this->directory = new LocalFileStorage(
            sys_get_temp_dir() . '/strands-scopes-' . bin2hex(random_bytes(8)),
        )->baseDirectory;
    }

    protected function tearDown(): void
    {
        foreach ($this->strategies as $strategy) {
            $strategy->close();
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

    /** @return iterable<string, array{string}> */
    public static function backends(): iterable
    {
        yield 'memory' => ['memory'];
        yield 'local files' => ['files'];
    }

    #[DataProvider('backends')]
    public function testStrategiesReceiveScopedBackendsRelativeKeysAndLocalCorpora(string $kind): void
    {
        $strategy = self::recordingStrategy();
        $root = $this->backend($kind, $strategy);
        $root->write('outside.md', 'outside authentication');
        $a = $root->namespace('/team//red/');
        $b = $root->namespace('team')->namespace('blue');
        self::assertInstanceOf(NamespacedStorage::class, $a);
        self::assertInstanceOf(NamespacedStorage::class, $b);
        self::assertSame($kind === 'memory', $a->isEphemeral());
        $a->write('/notes.md/', 'authentication flow');
        $b->write('notes.md', 'deployment pipeline');

        self::assertSame(['outside.md', 'notes.md', 'notes.md'], array_column($strategy->indexed, 'key'));
        self::assertSame($root, $strategy->indexed[0]['storage']);
        self::assertNotSame($root, $strategy->indexed[1]['storage']);
        self::assertNotSame($strategy->indexed[1]['storage'], $strategy->indexed[2]['storage']);
        self::assertInstanceOf($root::class, $strategy->indexed[1]['storage']);
        self::assertSame(['notes.md'], $strategy->indexed[1]['storage']->list());
        self::assertSame('authentication flow', $strategy->indexed[1]['storage']->read('notes.md'));
        self::assertSame(['notes.md'], self::keys($a->search('authentication')));
        self::assertSame($strategy->indexed[1]['storage'], $strategy->searched[0]);
        self::assertSame([], $a->search('team red deployment outside'));
        self::assertSame([], $b->search('authentication'));
        self::assertSame(['notes.md'], self::keys($b->search('deployment')));
        self::assertSame(['outside.md', 'team/blue/notes.md', 'team/red/notes.md'], $root->list());

        $nested = $a->namespace('nested');
        self::assertInstanceOf(NamespacedStorage::class, $nested);
        $nested->write('more.md', 'authentication tokens');
        self::assertSame('more.md', $strategy->indexed[3]['key']);
        self::assertSame(['more.md'], self::keys($nested->search('authentication')));
        self::assertSame([], $nested->search('red nested'));
        self::assertSame('authentication tokens', $root->read('team/red/nested/more.md'));
    }

    public function testMemoryScopesShareMutationsEmptyScopesAndNumericKeys(): void
    {
        $root = new InMemoryStorage();
        $empty = $root->namespace('');
        self::assertInstanceOf(NamespacedStorage::class, $empty);
        $empty->write('123', 'numeric key');
        self::assertSame(['123'], $root->list());
        $a = new NamespacedStorage($root, 'team');
        $a->write('doc', 'original');
        self::assertSame('original', $root->read('team/doc'));
        $root->write('team/doc', 'changed');
        self::assertSame('changed', $a->read('doc'));
        $same = new NamespacedStorage($a, '');
        $same->delete('doc');
        self::assertSame([], $a->list());
        self::assertSame(['123'], $empty->list());
    }

    public function testLocalDirectoriesAndInternalListingsRetainTheNamespaceMarker(): void
    {
        $root = new LocalFileStorage($this->directory . '/files');
        $view = $root->namespace('/tenant//')->namespace('memory/');
        self::assertInstanceOf(NamespacedStorage::class, $view);
        self::assertSame($root->baseDirectory . '/tenant/memory', $view->localDirectory());
        $memoryView = new InMemoryStorage()->namespace('team');
        self::assertInstanceOf(NamespacedStorage::class, $memoryView);
        self::assertNull($memoryView->localDirectory());
        foreach (['.__strands_index.sqlite', 'nested/.__strands_index.sqlite-wal', '.strands-tmp'] as $key) {
            $view->write($key, 'internal');
        }
        $view->write('.hidden', 'visible to listing');
        $view->write('nested/note.md', 'visible');
        self::assertSame(['.hidden', 'nested/note.md'], $view->list());
        self::assertSame(['nested/note.md'], $view->list('nested/'));
        self::assertSame(['tenant/memory/.hidden', 'tenant/memory/nested/note.md'], $root->list());
        self::assertSame(['.hidden', 'nested/note.md'], $root->namespace('tenant/memory')->list());
    }

    public function testScopedLocalDirectoriesCannotEscapeThroughSymlinksOrReplacedAncestors(): void
    {
        $root = new LocalFileStorage($this->directory . '/files');
        mkdir($this->directory . '/outside');
        symlink($this->directory . '/outside', $root->baseDirectory . '/escape');
        try {
            $root->namespace('escape/deep');
            self::fail('A namespace must not follow an existing symlink.');
        } catch (StorageError) {
            self::assertDirectoryDoesNotExist($this->directory . '/outside/deep');
        }
        unlink($root->baseDirectory . '/escape');
        $view = $root->namespace('safe/deep');
        $view->write('doc.md', 'original');
        rename($root->baseDirectory, $this->directory . '/saved');
        symlink($this->directory . '/outside', $root->baseDirectory);
        try {
            foreach (['read', 'write', 'delete', 'list'] as $operation) {
                try {
                    match ($operation) {
                        'write' => $view->write('doc.md', 'escape'),
                        'read' => $view->read('doc.md'),
                        'delete' => $view->delete('doc.md'),
                        'list' => $view->list(),
                    };
                    self::fail('A scoped backend must validate its ancestor directories.');
                } catch (StorageError) {
                    self::assertDirectoryDoesNotExist($this->directory . '/outside/safe');
                }
            }
        } finally {
            unlink($root->baseDirectory);
            rename($this->directory . '/saved', $root->baseDirectory);
        }
    }

    public function testEmptyRescopingCannotCanonicalizeAReplacedNamespaceAncestor(): void
    {
        $root = new LocalFileStorage($this->directory . '/files');
        $view = $root->namespace('safe/deep');
        mkdir($this->directory . '/outside/deep', 0700, true);
        rename($root->baseDirectory . '/safe', $root->baseDirectory . '/saved-safe');
        symlink($this->directory . '/outside', $root->baseDirectory . '/safe');
        try {
            $view->namespace('');
            self::fail('An empty namespace must validate ancestors before resolving a fresh backend.');
        } catch (StorageError) {
            self::assertSame([], new LocalFileStorage($this->directory . '/outside/deep')->list());
        }
    }

    public function testS3ScopesRetainClientCredentialsAndStrategyWithoutScanningOtherPrefixes(): void
    {
        $state = new class {
            /** @var array<string, string> */
            public array $objects = [];
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function clearRequests(): void
            {
                $this->requests = [];
            }
        };
        $handler = static function (RequestInterface $request, array $options) use ($state): FulfilledPromise {
            $state->requests[] = $request;
            $key = rawurldecode(substr($request->getUri()->getPath(), strlen('/bucket/')));
            if ($request->getMethod() === 'PUT') {
                $state->objects[$key] = (string) $request->getBody();
                return new FulfilledPromise(new Response(200));
            }
            if ($request->getMethod() === 'DELETE') {
                unset($state->objects[$key]);
                return new FulfilledPromise(new Response(204));
            }
            parse_str($request->getUri()->getQuery(), $query);
            if (isset($query['list-type'])) {
                $prefix = $query['prefix'] ?? '';
                self::assertIsString($prefix);
                $xml = '<ListBucketResult>';
                foreach ($state->objects as $objectKey => $data) {
                    if (str_starts_with($objectKey, $prefix)) {
                        $xml .= '<Contents><Key>' . htmlspecialchars($objectKey, ENT_XML1, 'UTF-8') . '</Key></Contents>';
                    }
                }
                return new FulfilledPromise(new Response(200, [], $xml . '<IsTruncated>false</IsTruncated></ListBucketResult>'));
            }
            return new FulfilledPromise(new Response(isset($state->objects[$key]) ? 200 : 404, [], $state->objects[$key] ?? ''));
        };
        $strategy = self::recordingStrategy();
        $root = new S3Storage(
            'bucket',
            'agents/',
            region: 'us-west-2',
            accessKeyId: 'test-key',
            secretAccessKey: 'test-secret',
            sessionToken: 'test-token',
            client: new Client(['handler' => $handler]),
            endpoint: 'https://storage.example.test',
            searchStrategy: $strategy,
            clock: static fn(): \DateTimeImmutable => new \DateTimeImmutable('2026-10-20T00:00:00Z'),
        );
        $root->write('outside.md', 'authentication');
        $a = $root->namespace('team/red');
        $b = $root->namespace('team')->namespace('blue');
        self::assertInstanceOf(NamespacedStorage::class, $a);
        self::assertNull($a->localDirectory());
        $a->write('notes.md', 'authentication flow');
        $b->write('notes.md', 'deployment pipeline');
        self::assertSame(['outside.md', 'notes.md', 'notes.md'], array_column($strategy->indexed, 'key'));
        self::assertInstanceOf(S3Storage::class, $strategy->indexed[1]['storage']);
        $state->clearRequests();
        self::assertSame(['notes.md'], self::keys($a->search('authentication')));
        self::assertSame($strategy->indexed[1]['storage'], $strategy->searched[0]);
        self::assertCount(2, $state->requests);
        self::assertStringContainsString('prefix=agents%2Fteam%2Fred%2F', $state->requests[0]->getUri()->getQuery());
        self::assertSame('/bucket/agents/team/red/notes.md', $state->requests[1]->getUri()->getPath());
        self::assertStringContainsString('Credential=test-key/20261020/us-west-2/s3/aws4_request', $state->requests[0]->getHeaderLine('authorization'));
        self::assertSame('test-token', $state->requests[0]->getHeaderLine('x-amz-security-token'));
        self::assertSame([], $a->search('team red deployment'));
        self::assertSame(['notes.md'], self::keys($b->search('deployment')));
        $a->delete('notes.md');
        self::assertNull($root->read('team/red/notes.md'));
        self::assertSame('deployment pipeline', $root->read('team/blue/notes.md'));
    }

    public function testThirdPartyBackendsKeepTheGenericPrefixedViewAndResultData(): void
    {
        $strategy = self::recordingStrategy([
            new StorageSearchResult('team/doc.md', 0.8, 'snapshot'),
            new StorageSearchResult('other/doc.md', 0.7, 'other'),
        ]);
        $root = self::readBackend($strategy);
        $view = $root->namespace('team');
        self::assertInstanceOf(NamespacedStorage::class, $view);
        self::assertEquals([new StorageSearchResult('doc.md', 0.8, 'snapshot')], $view->search('query'));
        $view->namespace('nested')->write('doc.md', 'nested');
        self::assertSame('nested', $root->read('team/nested/doc.md'));
    }

    #[DataProvider('backends')]
    public function testCallerScopedLocalAndMemoryViewsRemainSharedStashRoots(string $kind): void
    {
        $root = $this->backend($kind, new KeywordSearchStrategy());
        $view = $root->namespace('team')->namespace('research');
        self::assertInstanceOf(NamespacedStorage::class, $view);
        $first = new Stash($view, 's1', 'a1', customStashNamespace: true);
        $second = new Stash($root->namespace('team/research'), 's2', 'a2', customStashNamespace: true);
        $first->store('tool-1', 0, '{"text":"shared"}');
        self::assertSame(['text' => 'shared'], $second->retrieve('tool-1_0'));
        self::assertSame(['team/research/tool-1_0'], $root->list());
    }

    #[DataProvider('backends')]
    public function testFileMemoryStoresRetainConfiguredStrategiesAndDoNotRescopeCallerViews(string $kind): void
    {
        $strategy = self::recordingStrategy();
        $root = $this->backend($kind, $strategy);
        $first = new FileMemoryStore('alice', $root);
        $second = new FileMemoryStore('bob', $root);
        $first->add("# Topic\nauthentication flow");
        $second->add("# Topic\ndeployment pipeline");
        self::assertSame(['topic.md', 'topic.md'], array_column($strategy->indexed, 'key'));
        self::assertSame('topic.md', $first->search('authentication')[0]->metadata['path'] ?? null);
        self::assertSame([], $second->search('authentication'));
        $caller = $root->namespace('custom');
        $store = new FileMemoryStore('ignored', $caller);
        $store->add("# Topic\ncaller owned");
        self::assertSame("# Topic\ncaller owned", $root->read('custom/topic.md'));
        self::assertNull($root->read('custom/memory/ignored/topic.md'));
        self::assertSame(['topic.md'], $strategy->indexed[2]['storage']->list());
    }

    public function testFileMemoryHydrationSkipsMissingAndUnreadableHitsUntilTheLimitIsFull(): void
    {
        $strategy = self::recordingStrategy([
            new StorageSearchResult('missing', 0.9),
            new StorageSearchResult('unreadable', 0.8),
            new StorageSearchResult('embedded', 0.7, '  embedded bytes  '),
            new StorageSearchResult('empty', 0.6, ''),
            new StorageSearchResult('good', 0.5),
            new StorageSearchResult('not-needed', 0.4),
        ]);
        $backend = self::readBackend($strategy, [
            'unreadable' => new StorageError('read denied'),
            'embedded' => new StorageError('attached bytes must prevent a read'),
            'empty' => new StorageError('empty attached bytes are still present'),
            'good' => '  hydrated bytes  ',
            'not-needed' => new StorageError('must stop once full'),
        ]);
        $store = new FileMemoryStore('test', new NamespacedStorage($backend, ''), maxSearchResults: 3);
        $entries = $store->search('query');
        self::assertSame(['embedded bytes', '', 'hydrated bytes'], array_column($entries, 'content'));
        self::assertSame(['embedded', 'empty', 'good'], array_map(static fn($entry): mixed => $entry->metadata['path'] ?? null, $entries));
        self::assertSame([0.7, 0.6, 0.5], array_map(static fn($entry): mixed => $entry->metadata['score'] ?? null, $entries));
        self::assertSame(['missing', 'unreadable', 'good'], $backend->reads->getArrayCopy());
        $backend->reads->exchangeArray([]);
        self::assertCount(1, $store->search('query', new SearchOptions(1)));
        self::assertSame(['missing', 'unreadable'], $backend->reads->getArrayCopy());
    }

    public function testDefaultKeywordSearchSkipsStorageReadFailuresAndAvoidsHydrationRereads(): void
    {
        $backend = self::readBackend(values: [
            'a-bad' => new StorageError('denied'), 'b-missing' => null, 'c-good' => ' authentication ',
        ]);
        $store = new FileMemoryStore('test', new NamespacedStorage($backend, ''));
        self::assertSame('authentication', $store->search('authentication')[0]->content);
        self::assertSame(['a-bad', 'b-missing', 'c-good'], $backend->reads->getArrayCopy());
    }

    public function testNonStorageHydrationErrorsAreNotHidden(): void
    {
        $backend = self::readBackend(
            self::recordingStrategy([new StorageSearchResult('bad', 1.0)]),
            ['bad' => new \LogicException('programming error')],
        );
        $store = new FileMemoryStore('test', new NamespacedStorage($backend, ''));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('programming error');
        $store->search('query');
    }

    public function testBm25FileMemoryStoresGetIndependentAutomaticDirectoriesAndIndexes(): void
    {
        $root = new LocalFileStorage($this->directory . '/files', $this->bm25());
        $a = new FileMemoryStore('a', $root);
        $b = new FileMemoryStore('b', $root);
        $a->add("# Topic\nauthentication flow");
        $b->add("# Topic\ndeployment pipeline");
        self::assertSame('topic.md', $a->search('authentication')[0]->metadata['path'] ?? null);
        self::assertSame('topic.md', $b->search('deployment')[0]->metadata['path'] ?? null);
        self::assertSame([], $a->search('deployment'));
        self::assertSame([], $b->search('authentication'));
        self::assertFileExists($root->baseDirectory . '/memory/.__strands_a-fts5.sqlite');
        self::assertFileExists($root->baseDirectory . '/memory/.__strands_b-fts5.sqlite');
        self::assertFileDoesNotExist($this->directory . '/.__strands_files-fts5.sqlite');
        self::assertSame(['memory/a/topic.md', 'memory/b/topic.md'], $root->list());
    }

    public function testBm25FileMemoryHydrationReplacesDeletedAndUnreadableHighRankedHits(): void
    {
        $root = new LocalFileStorage($this->directory . '/files', $this->bm25());
        $view = $root->namespace('team');
        self::assertInstanceOf(NamespacedStorage::class, $view);
        $store = new FileMemoryStore('caller-scope', $view, maxSearchResults: 2);
        foreach (['a.md', 'b.md', 'c.md', 'd.md'] as $key) {
            $view->write($key, 'authentication');
        }
        $view->delete('a.md');
        $view->delete('b.md');
        file_put_contents($this->directory . '/outside.txt', 'unreadable through symlinks');
        symlink($this->directory . '/outside.txt', $view->localDirectory() . '/b.md');
        self::assertSame(['a.md', 'b.md', 'c.md', 'd.md'], self::keys($view->search('authentication')));
        $entries = $store->search('authentication');
        self::assertCount(2, $entries);
        self::assertSame(['c.md', 'd.md'], array_map(static fn($entry): mixed => $entry->metadata['path'] ?? null, $entries));
    }

    /** @return iterable<string, array{bool}> */
    public static function hostStrategies(): iterable
    {
        yield 'BM25' => [true];
        yield 'generic host strategy' => [false];
    }

    #[DataProvider('hostStrategies')]
    public function testSandboxConstructionRejectsHostStrategiesWithoutTouchingTheHost(bool $bm25): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::never())->method('writeFile');
        $strategy = $bm25 ? new Bm25SearchStrategy() : self::recordingStrategy(requiresHostFs: true);
        try {
            new LocalFileStorage($this->directory . '/not-on-host', $strategy, sandbox: $sandbox);
            self::fail('Host-filesystem strategies must be rejected before any sandbox/host I/O.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('requires host filesystem access and cannot be used with a sandbox', $error->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->directory . '/not-on-host');
    }

    public function testSandboxRelativeDirectoryZeroIsNotTreatedAsTheRoot(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::once())->method('writeFile')->with('0/doc.md', 'authentication');
        $storage = new LocalFileStorage('0', sandbox: $sandbox);
        self::assertSame('0', $storage->baseDirectory);
        $storage->write('doc.md', 'authentication');
    }

    public function testSandboxHostRequirementAlsoRecognizesVirtualProperties(): void
    {
        $strategy = new class implements SearchStrategy {
            public bool $requiresHostFs {
                get => true;
            }

            public function index(Storage $storage, string $key, string $data): void
            {
            }

            public function search(Storage $storage, string $query): array
            {
                return [];
            }
        };
        try {
            new LocalFileStorage($this->directory . '/not-on-host', $strategy, sandbox: $this->createStub(Sandbox::class));
            self::fail('A virtual host-filesystem flag must not bypass the sandbox guard.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('cannot be used with a sandbox', $error->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->directory . '/not-on-host');
    }

    public function testSandboxScopedWritesSkipIndexingAndAllSearchIoStaysInTheSandbox(): void
    {
        $remote = $this->directory . '/not-on-host';
        $strategy = self::recordingStrategy();
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::once())->method('writeFile')->with($remote . '/team/doc.md', 'authentication');
        $sandbox->method('listFiles')->willReturnCallback(static fn(string $path): array => match ($path) {
            $remote . '/team' => [new FileInfo('doc.md', false), new FileInfo('.__strands_index.sqlite', false), new FileInfo('nested', true)],
            $remote . '/team/nested' => [new FileInfo('other.md', false)],
            default => throw new SandboxPathNotFoundError($path),
        });
        $sandbox->method('readFile')->willReturnCallback(static fn(string $path): string => match ($path) {
            $remote . '/team/doc.md' => 'authentication',
            $remote . '/team/nested/other.md' => 'deployment',
            default => throw new SandboxPathNotFoundError($path),
        });
        $root = new LocalFileStorage($remote, $strategy, sandbox: $sandbox);
        $view = $root->namespace('team');
        self::assertInstanceOf(NamespacedStorage::class, $view);
        self::assertNull($root->localDirectory());
        self::assertNull($view->localDirectory());
        $view->write('doc.md', 'authentication');
        self::assertSame([], $strategy->indexed);
        self::assertSame(['doc.md'], self::keys($view->search('authentication')));
        self::assertInstanceOf(LocalFileStorage::class, $strategy->searched[0]);
        self::assertNull($strategy->searched[0]->localDirectory());
        self::assertSame(['doc.md', 'nested/other.md'], $view->list());
        self::assertDirectoryDoesNotExist($remote);
        try {
            new Bm25SearchStrategy()->index($view, 'doc.md', 'authentication');
            self::fail('Direct BM25 calls must not escape through a sandbox-bound namespace.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('sandboxed storage cannot be indexed', $error->getMessage());
        }
        self::assertDirectoryDoesNotExist($remote);
    }

    public function testForSandboxDropsHostStrategyWithWarningAndPreservesTheCallerScopeMarker(): void
    {
        $root = new LocalFileStorage($this->directory . '/files', new Bm25SearchStrategy());
        $view = $root->namespace('team');
        self::assertInstanceOf(NamespacedStorage::class, $view);
        $directory = $view->localDirectory();
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::once())->method('listFiles')->with($directory)->willReturn([new FileInfo('doc.md', false)]);
        $sandbox->expects(self::once())->method('readFile')->with($directory . '/doc.md')->willReturn('sandbox authentication');
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            self::assertSame(E_USER_WARNING, $severity);
            $warnings[] = $message;
            return true;
        });
        try {
            $bound = $view->forSandbox($sandbox);
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $warnings);
        self::assertStringContainsString('dropping search strategy, falling back to keyword search', $warnings[0]);
        self::assertInstanceOf(NamespacedStorage::class, $bound);
        self::assertNull($bound->localDirectory());
        self::assertSame($bound, $bound->forSandbox($sandbox));
        self::assertSame(['doc.md'], self::keys($bound->search('authentication')));
        self::assertFileDoesNotExist($root->baseDirectory . '/.__strands_team-fts5.sqlite');
    }

    public function testForSandboxRetainsSafeStrategiesAndMissingPathsAreNotErrors(): void
    {
        $strategy = self::recordingStrategy([]);
        $root = new LocalFileStorage($this->directory . '/files', $strategy);
        $sandbox = $this->createStub(Sandbox::class);
        $sandbox->method('readFile')->willThrowException(new SandboxPathNotFoundError('missing'));
        $sandbox->method('removeFile')->willThrowException(new SandboxPathNotFoundError('missing'));
        $sandbox->method('listFiles')->willThrowException(new SandboxPathNotFoundError('missing'));
        $bound = $root->forSandbox($sandbox);
        self::assertSame($bound, $bound->forSandbox($sandbox));
        self::assertSame([], $bound->search('query'));
        self::assertSame([$bound], $strategy->searched);
        self::assertNull($bound->read('missing'));
        $bound->delete('missing');
        self::assertSame([], $bound->list());
    }

    public function testSandboxReadFailuresBecomeStorageErrorsThatMemoryHydrationCanSkip(): void
    {
        $strategy = self::recordingStrategy([
            new StorageSearchResult('bad.md', 0.9), new StorageSearchResult('good.md', 0.8),
        ]);
        $sandbox = $this->createStub(Sandbox::class);
        $sandbox->method('readFile')->willReturnCallback(static fn(string $path): string => str_ends_with($path, '/bad.md')
            ? throw new SandboxError('permission denied')
            : 'authentication');
        $root = new LocalFileStorage($this->directory . '/not-on-host', $strategy, sandbox: $sandbox);
        $store = new FileMemoryStore('team', $root, maxSearchResults: 1);
        self::assertSame('good.md', $store->search('authentication')[0]->metadata['path'] ?? null);
        self::assertDirectoryDoesNotExist($this->directory . '/not-on-host');
    }

    private function backend(string $kind, SearchStrategy $strategy): Storage
    {
        return $kind === 'memory'
            ? new InMemoryStorage($strategy)
            : new LocalFileStorage($this->directory . '/files', $strategy);
    }

    private function bm25(): Bm25SearchStrategy
    {
        if (!class_exists(PDO::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Actual FTS5 tests require the optional PDO SQLite driver.');
        }
        $strategy = new Bm25SearchStrategy();
        $this->strategies[] = $strategy;

        return $strategy;
    }

    /**
     * @param list<StorageSearchResult> $results
     * @return list<string>
     */
    private static function keys(array $results): array
    {
        return array_map(static fn(StorageSearchResult $result): string => $result->key, $results);
    }

    /**
     * @param list<StorageSearchResult>|null $results
     * @return SearchStrategy&object{indexed: list<array{storage: Storage, key: string, data: string}>, searched: list<Storage>}
     */
    private static function recordingStrategy(?array $results = null, bool $requiresHostFs = false): SearchStrategy
    {
        return new class ($results, $requiresHostFs) implements SearchStrategy {
            /** @var list<array{storage: Storage, key: string, data: string}> */
            public array $indexed = [];
            /** @var list<Storage> */
            public array $searched = [];

            /** @param list<StorageSearchResult>|null $results */
            public function __construct(private readonly ?array $results, public readonly bool $requiresHostFs)
            {
            }

            public function index(Storage $storage, string $key, string $data): void
            {
                $this->indexed[] = ['storage' => $storage, 'key' => $key, 'data' => $data];
            }

            public function search(Storage $storage, string $query): array
            {
                $this->searched[] = $storage;

                return $this->results ?? new KeywordSearchStrategy()->search($storage, $query);
            }
        };
    }

    /**
     * @param array<string, string|\Throwable|null> $values
     * @return AbstractStorage&object{reads: \ArrayObject<int, string>}
     */
    private static function readBackend(
        SearchStrategy $strategy = new KeywordSearchStrategy(),
        array $values = [],
    ): AbstractStorage {
        return new class ($strategy, $values) extends AbstractStorage {
            /** @var \ArrayObject<int, string> */
            public readonly \ArrayObject $reads;

            /** @param array<string, string|\Throwable|null> $values */
            public function __construct(SearchStrategy $strategy, private array $values)
            {
                parent::__construct($strategy);
                /** @var \ArrayObject<int, string> $reads */
                $reads = new \ArrayObject();
                $this->reads = $reads;
            }

            public function write(string $key, string $data): void
            {
                $this->values[$key] = $data;
                $this->searchStrategy->index($this, $key, $data);
            }

            public function read(string $key): ?string
            {
                $this->reads[] = $key;
                $value = $this->values[$key] ?? null;
                if ($value instanceof \Throwable) {
                    throw $value;
                }

                return $value;
            }

            public function delete(string $key): void
            {
                unset($this->values[$key]);
            }

            public function list(string $query = ''): array
            {
                $keys = array_values(array_filter(array_keys($this->values), static fn(string $key): bool => str_starts_with($key, $query)));
                sort($keys, SORT_STRING);

                return $keys;
            }
        };
    }
}
