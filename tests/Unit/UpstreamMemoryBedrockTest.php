<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\DeferredFuture;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Memory\AwsHttpClient;
use Strands\Memory\SearchOptions;
use Strands\VendedMemoryStores\BedrockKnowledgeBaseConfig;
use Strands\VendedMemoryStores\BedrockKnowledgeBaseStore;

use function Amp\async;

final class UpstreamMemoryBedrockTest extends TestCase
{
    public function testManagedRetrievalInitializesOnceScopesQueryAndFiltersScores(): void
    {
        $history = [];
        $store = new BedrockKnowledgeBaseStore('knowledge', new BedrockKnowledgeBaseConfig(
            'KB',
            $this->client(
                [
                new Response(200, [], '{"knowledgeBase":{"knowledgeBaseConfiguration":{"type":"MANAGED"}}}'),
                new Response(200, [], '{"retrievalResults":[{"content":{"text":"keep"},"score":0.9,"location":{"s3Location":{"uri":"s3://b/k"}}},{"content":{"text":"drop"},"score":0.1}]}'),
                ],
                $history
            )
        ), scope: 'alice', filter: [], minScore: 0.5);

        $store->initialize();
        $entries = $store->search('question', new SearchOptions(4));

        self::assertCount(2, $history);
        self::assertSame('GET', $history[0]['request']->getMethod());
        $payload = json_decode((string) $history[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(4, $payload['retrievalConfiguration']['managedSearchConfiguration']['numberOfResults']);
        self::assertSame(
            ['equals' => ['key' => 'namespace', 'value' => 'alice']],
            $payload['retrievalConfiguration']['managedSearchConfiguration']['filter']
        );
        self::assertCount(1, $entries);
        self::assertSame('keep', $entries[0]->content);
        self::assertSame(0.9, ($entries[0]->metadata ?? [])['_relevance_score']);
        self::assertStringContainsString('Credential=test-key/', $history[1]['request']->getHeaderLine('Authorization'));
        self::assertSame('temporary-token', $history[1]['request']->getHeaderLine('X-Amz-Security-Token'));
    }

    public function testConcurrentSearchesShareInitializationAndUseConfiguredEndpoints(): void
    {
        /** @var DeferredFuture<null> $detecting */
        $detecting = new DeferredFuture();
        /** @var DeferredFuture<null> $bothSearching */
        $bothSearching = new DeferredFuture();
        $history = [];
        $client = $this->client([
            static function () use ($detecting, $bothSearching): Response {
                $detecting->complete(null);
                $bothSearching->getFuture()->await();

                return new Response(200, [], '{"knowledgeBase":{"knowledgeBaseConfiguration":{"type":"VECTOR"}}}');
            },
            new Response(200, [], '{"retrievalResults":[{"content":{"text":"one"}}]}'),
            new Response(200, [], '{"retrievalResults":[{"content":{"text":"two"}}]}'),
        ], $history);
        $store = new BedrockKnowledgeBaseStore('knowledge', new BedrockKnowledgeBaseConfig(
            'KB',
            $client,
            agentEndpoint: 'https://control.example.test',
            runtimeEndpoint: 'https://runtime.example.test',
        ));

        $first = async(static fn (): array => $store->search('first'));
        $detecting->getFuture()->await();
        $second = async(static function () use ($store, $bothSearching): array {
            $bothSearching->complete(null);

            return $store->search('second');
        });

        self::assertSame('one', $first->await()[0]->content);
        self::assertSame('two', $second->await()[0]->content);
        self::assertSame([
            'https://control.example.test/knowledgebases/KB',
            'https://runtime.example.test/knowledgebases/KB/retrieve',
            'https://runtime.example.test/knowledgebases/KB/retrieve',
        ], array_map(static fn (array $entry): string => (string) $entry['request']->getUri(), $history));
    }

    public function testFailedInitializationAllowsAnotherAttempt(): void
    {
        $history = [];
        $store = new BedrockKnowledgeBaseStore('knowledge', new BedrockKnowledgeBaseConfig('KB', $this->client([
            new Response(200, [], '{}'),
            new Response(200, [], '{"knowledgeBase":{"knowledgeBaseConfiguration":{"type":"VECTOR"}}}'),
        ], $history)));

        try {
            $store->initialize();
            self::fail('Expected the invalid discovery response to fail.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('type', $error->getMessage());
        }
        $store->initialize();
        $store->initialize();
        self::assertCount(2, $history);
    }

    public function testCustomIngestionPreservesScopeAndTypedMetadata(): void
    {
        $history = [];
        $store = new BedrockKnowledgeBaseStore(
            'knowledge',
            new BedrockKnowledgeBaseConfig(
                'KB',
                $this->client([new Response(202, [], '{}')], $history),
                'VECTOR',
                'CUSTOM',
                'DS'
            ),
            writable: true,
            scope: 'alice'
        );

        $id = $store->add('remember PHP', ['namespace' => 'attacker', 'enabled' => true, 'tags' => ['php'], 'unsupported' => null]);
        $payload = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $document = $payload['documents'][0];

        self::assertSame($id, $document['content']['custom']['customDocumentIdentifier']['id']);
        self::assertSame($id, $payload['clientToken']);
        self::assertGreaterThanOrEqual(33, strlen($payload['clientToken']));
        self::assertSame('PUT', $history[0]['request']->getMethod());
        self::assertSame('remember PHP', $document['content']['custom']['inlineContent']['textContent']['data']);
        self::assertSame(['type' => 'STRING', 'stringValue' => 'alice'], $document['metadata']['inlineAttributes'][0]['value']);
        self::assertCount(3, $document['metadata']['inlineAttributes']);
        self::assertStringContainsString('/knowledgebases/KB/datasources/DS/documents', (string) $history[0]['request']->getUri());
    }

    public function testS3IngestionUploadsContentAndAclSidecarBeforeIngesting(): void
    {
        $history = [];
        $store = new BedrockKnowledgeBaseStore(
            'knowledge',
            new BedrockKnowledgeBaseConfig(
                'KB',
                $this->client([new Response(200), new Response(200), new Response(202, [], '{}')], $history),
                'MANAGED',
                'S3',
                'DS',
                s3Bucket: 'bucket',
                s3Prefix: 'memories'
            ),
            writable: true,
            accessControlList: [['name' => 'alice@example.test', 'type' => 'USER', 'access' => 'ALLOW']]
        );

        $id = $store->add('remember PHP');
        $sidecar = json_decode((string) $history[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $ingest = json_decode((string) $history[2]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(3, $history);
        self::assertSame('PUT', $history[0]['request']->getMethod());
        self::assertSame('text/plain; charset=utf-8', $history[0]['request']->getHeaderLine('Content-Type'));
        self::assertSame('remember PHP', (string) $history[0]['request']->getBody());
        self::assertStringContainsString('"metadataAttributes":{}', (string) $history[1]['request']->getBody());
        self::assertSame('alice@example.test', $sidecar['accessControlList'][0]['Name']);
        self::assertSame('PUT', $history[2]['request']->getMethod());
        self::assertSame($id, $ingest['documents'][0]['content']['s3']['s3Location']['uri']);
        self::assertSame($id . '.metadata.json', $ingest['documents'][0]['metadata']['s3Location']['uri']);
    }

    public function testMissingAccessControlListIsReportedWithTheConfigurationField(): void
    {
        $history = [];
        $store = new BedrockKnowledgeBaseStore('knowledge', new BedrockKnowledgeBaseConfig(
            'KB',
            $this->client([
                new Response(400, ['x-amzn-errortype' => 'ValidationException:'], '{"message":"The accessControlList is required."}'),
            ], $history),
            'VECTOR',
            'CUSTOM',
            'DS',
        ), writable: true);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Set accessControlList');
        $store->add('some content');
    }

    public function testUnsupportedWritableBackendIsRejectedBeforeNetworkCall(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BedrockKnowledgeBaseStore('knowledge', new BedrockKnowledgeBaseConfig('KB'), writable: true);
    }

    /**
     * @param list<Response|callable(): Response> $responses
     * @param list<array{request: RequestInterface}> $history
     */
    private function client(array $responses, array &$history): AwsHttpClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $http = new Client(['handler' => $stack, 'on_stats' => static function (TransferStats $stats) use (&$history): void {
            $history[] = ['request' => $stats->getRequest()];
        }]);

        return new AwsHttpClient($http, 'us-west-2', 'test-key', 'test-secret', 'temporary-token');
    }
}
