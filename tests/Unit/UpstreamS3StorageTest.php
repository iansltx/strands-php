<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Storage\S3Storage;
use Strands\Storage\StorageError;

final class UpstreamS3StorageTest extends TestCase
{
    public function testSignedBinaryOperationsUseConfiguredEndpointAndCredentials(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200), new Response(200, [], "\0\xff"), new Response(404), new Response(204)]));
        $stack->push(Middleware::history($history));
        $storage = new S3Storage(
            'bucket',
            '/agents//',
            'us-west-2',
            'test-key',
            'test-secret',
            'test-token',
            new Client(['handler' => $stack]),
            'https://storage.example.test:9443/base',
            clock: static fn(): \DateTimeImmutable => new \DateTimeImmutable('2026-10-03T00:00:00Z')
        );
        $storage->write('a b/data', "\0\xff");
        self::assertSame("\0\xff", $storage->read('a b/data'));
        self::assertNull($storage->read('missing'));
        $storage->delete('a b/data');
        self::assertSame('/base/bucket/agents/a%20b/data', $history[0]['request']->getUri()->getPath());
        self::assertSame('storage.example.test:9443', $history[0]['request']->getHeaderLine('host'));
        self::assertSame('20261003T000000Z', $history[0]['request']->getHeaderLine('x-amz-date'));
        self::assertSame(hash('sha256', "\0\xff"), $history[0]['request']->getHeaderLine('x-amz-content-sha256'));
        self::assertStringContainsString('Credential=test-key/20261003/us-west-2/s3/aws4_request', $history[0]['request']->getHeaderLine('authorization'));
        self::assertSame('test-token', $history[0]['request']->getHeaderLine('x-amz-security-token'));
        self::assertSame('DELETE', $history[3]['request']->getMethod());
    }

    public function testListingPaginatesAndStripsOnlyItsOwnPrefix(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '<ListBucketResult><Contents><Key>agents/z</Key></Contents><IsTruncated>true</IsTruncated><NextContinuationToken>next+token</NextContinuationToken></ListBucketResult>'),
            new Response(200, [], '<ListBucketResult><Contents><Key>agents/a</Key></Contents><Contents><Key>other/b</Key></Contents><IsTruncated>false</IsTruncated></ListBucketResult>'),
        ]));
        $stack->push(Middleware::history($history));
        $storage = new S3Storage('bucket', 'agents/', accessKeyId: 'test', secretAccessKey: 'test', client: new Client(['handler' => $stack]));
        self::assertSame(['a', 'z'], $storage->list());
        self::assertStringContainsString('continuation-token=next%2Btoken', $history[1]['request']->getUri()->getQuery());
    }

    public function testHttpFailuresDoNotMasqueradeAsMissingData(): void
    {
        $storage = new S3Storage('bucket', accessKeyId: 'test', secretAccessKey: 'test', client: new Client(['handler' => new MockHandler([new Response(403)])]));
        $this->expectException(StorageError::class);
        $storage->read('secret');
    }

    public function testMalformedPaginationCannotLoopForever(): void
    {
        $storage = new S3Storage('bucket', accessKeyId: 'test', secretAccessKey: 'test', client: new Client(['handler' => new MockHandler([
            new Response(200, [], '<ListBucketResult><IsTruncated>true</IsTruncated></ListBucketResult>'),
        ])]));
        $this->expectException(StorageError::class);
        $storage->list();
    }
}
