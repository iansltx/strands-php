<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Storage\Embeddings\Embedder;
use Strands\Storage\S3Storage;
use Strands\Storage\Search\S3VectorSearchStrategy;
use Strands\Storage\StorageError;
use Strands\Support\Json;
use Strands\VendedMemoryStores\FileMemoryStore;

final class CurrentS3VectorSearchTest extends TestCase
{
    public function testNamespacedWritesDeletesAndPaginatedSearchUseTheFullObjectKey(): void
    {
        $embedder = $this->createMock(Embedder::class);
        $texts = [];
        $embedder->expects(self::exactly(2))->method('embed')->willReturnCallback(static function (string $text) use (&$texts): array {
            $texts[] = $text;
            return [0.25, 0.5];
        });
        $history = [];
        $http = $this->mockClient([
            new Response(200), new Response(200), new Response(200), new Response(200),
            new Response(200, [], '{"vectors":[{"key":"agents/other/neighbor.md","distance":0.1},{"key":"agents/a/notes.md","distance":0.25}],"nextToken":"page2"}'),
            new Response(200, [], '{"vectors":[{"key":"agents/a/older.md"},{"key":"agents/ab/another.md","distance":0.5}]}'),
            new Response(204), new Response(200),
        ], $history);
        $strategy = new S3VectorSearchStrategy('documents', 'notes', $embedder, maxResults: 4, dimensions: 2);
        $storage = $this->storage($http, $strategy)->namespace('a');

        $storage->write('notes.md', 'Some text');
        $storage->write('binary.dat', "\xff\0");
        $hits = $storage->search('search phrase');
        $storage->delete('notes.md');

        self::assertSame(['Some text', 'search phrase'], $texts);
        self::assertSame(['notes.md', 'older.md'], array_column($hits, 'key'));
        self::assertSame([0.8, 0.0], array_column($hits, 'score'));
        self::assertSame('/objects/agents/a/notes.md', $history[0]['request']->getUri()->getPath());
        self::assertSame('/PutVectors', $history[1]['request']->getUri()->getPath());
        self::assertSame('s3vectors.us-west-2.amazonaws.com', $history[1]['request']->getUri()->getHost());
        self::assertStringContainsString('/us-west-2/s3vectors/aws4_request', $history[1]['request']->getHeaderLine('Authorization'));
        self::assertSame(['key' => 'agents/a/notes.md', 'data' => ['float32' => [0.25, 0.5]]], $this->body($history[1]['request'])['vectors'][0]);
        self::assertSame("\xff\0", (string) $history[2]['request']->getBody());
        self::assertSame('/DeleteVectors', $history[3]['request']->getUri()->getPath());
        self::assertSame(['agents/a/binary.dat'], $this->body($history[3]['request'])['keys']);
        self::assertSame(4, $this->body($history[4]['request'])['topK']);
        self::assertSame('page2', $this->body($history[5]['request'])['nextToken']);
        self::assertSame('/objects/agents/a/notes.md', $history[6]['request']->getUri()->getPath());
        self::assertSame(['agents/a/notes.md'], $this->body($history[7]['request'])['keys']);
    }

    public function testDefaultTitanEmbedderAndS3VectorsDriveFileMemoryRetrieval(): void
    {
        $history = [];
        $http = $this->mockClient([
            new Response(200, [], '{"embedding":[0.25,-1]}'),
            new Response(200, [], '{"vectors":[{"key":"agents/memory/notes/recipe.md","distance":1}]}'),
            new Response(200, [], "# Recipe\nSea salt"),
        ], $history);
        $strategy = new S3VectorSearchStrategy('documents', 'notes', dimensions: 2);
        $store = new FileMemoryStore('notes', $this->storage($http, $strategy));

        $entries = $store->search('salt');

        self::assertCount(1, $entries);
        self::assertSame("# Recipe\nSea salt", $entries[0]->content);
        self::assertSame(['path' => 'recipe.md', 'score' => 0.5], $entries[0]->metadata);
        $request = $history[0]['request'];
        self::assertSame('https://bedrock-runtime.us-west-2.amazonaws.com/model/amazon.titan-embed-text-v2%3A0/invoke', (string) $request->getUri());
        self::assertStringContainsString('/us-west-2/bedrock/aws4_request', $request->getHeaderLine('Authorization'));
        self::assertSame(['inputText' => 'salt'], $this->body($request));
        self::assertSame(['float32' => [0.25, -1]], $this->body($history[1]['request'])['queryVector']);
        self::assertSame('/objects/agents/memory/notes/recipe.md', $history[2]['request']->getUri()->getPath());
    }

    public function testInvalidVectorDoesNotReachS3Vectors(): void
    {
        $embedder = $this->createStub(Embedder::class);
        $embedder->method('embed')->willReturn([0.25]);
        $history = [];
        $storage = $this->storage($this->mockClient([], $history), new S3VectorSearchStrategy('documents', 'notes', $embedder, dimensions: 2));

        try {
            $storage->search('salt');
            self::fail('Expected invalid embedding dimensions.');
        } catch (StorageError $error) {
            self::assertStringContainsString('dimension', $error->getMessage());
            self::assertSame([], $history);
        }
    }

    private function storage(Client $client, S3VectorSearchStrategy $strategy): S3Storage
    {
        return new S3Storage('objects', 'agents/', 'us-west-2', 'fixture-key', 'fixture-secret', client: $client, searchStrategy: $strategy);
    }

    /**
     * @param list<Response> $responses
     * @param list<array{request: RequestInterface}> $history
     */
    private function mockClient(array $responses, array &$history): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));

        return new Client(['handler' => $stack, 'on_stats' => static function (TransferStats $stats) use (&$history): void {
            $history[] = ['request' => $stats->getRequest()];
        }]);
    }

    /** @return array<string, mixed> */
    private function body(RequestInterface $request): array
    {
        return Json::decodeObject((string) $request->getBody());
    }
}
