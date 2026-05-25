<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Messages\Message;
use Strands\Session\S3SessionManager;
use Strands\Support\Json;

final class S3SessionManagerTest extends TestCase
{
    public function testS3SessionManagerSignsRequestsAndRoundTripsSnapshots(): void
    {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $snapshotId = "20240102030405-snapshot";
        $olderSnapshotId = "20240102030404-snapshot";
        $snapshot = $this->snapshot("saved");
        $mock = new MockHandler([
            new Response(200),
            new Response(200, [], Json::encode($snapshot->toArray())),
            new Response(
                200,
                [],
                $this->listResponseXml([
                    "archive/sessions/session-1/" . $olderSnapshotId . ".json",
                    "archive/sessions/session-1/" . $snapshotId . ".json",
                ]),
            ),
            new Response(
                200,
                [],
                $this->listResponseXml([
                    "archive/sessions/session-1/" . $olderSnapshotId . ".json",
                    "archive/sessions/session-1/" . $snapshotId . ".json",
                ]),
            ),
            new Response(200, [], Json::encode($snapshot->toArray())),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client([
            "handler" => $stack,
            "base_uri" => "https://example.test",
        ]);
        $manager = new S3SessionManager(
            bucket: "snapshot-bucket",
            prefix: "archive/sessions",
            region: "us-west-2",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            sessionToken: "token",
            client: $client,
            endpoint: "https://example.test",
            clock: static fn(): \DateTimeImmutable => new \DateTimeImmutable(
                "2024-01-02T03:04:05Z",
            ),
        );

        $savedSnapshotId = $manager->save("session-1", $snapshot, $snapshotId);
        $loaded = $manager->load("session-1", $snapshotId);
        $listed = $manager->list("session-1");
        $latest = $manager->loadLatest("session-1");

        self::assertSame($snapshotId, $savedSnapshotId);
        self::assertSame($snapshot->toArray(), $loaded->toArray());
        self::assertSame([$snapshotId, $olderSnapshotId], $listed);
        self::assertInstanceOf(Snapshot::class, $latest);
        self::assertSame($snapshot->toArray(), $latest->toArray());

        self::assertSame("PUT", $history[0]["request"]->getMethod());
        self::assertSame(
            "/snapshot-bucket/archive/sessions/session-1/" .
                $snapshotId .
                ".json",
            $history[0]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "application/json",
            $history[0]["request"]->getHeaderLine("content-type"),
        );
        self::assertSame(
            "20240102T030405Z",
            $history[0]["request"]->getHeaderLine("x-amz-date"),
        );
        self::assertSame(
            "token",
            $history[0]["request"]->getHeaderLine("x-amz-security-token"),
        );
        self::assertStringContainsString(
            "Credential=AKIAEXAMPLE/20240102/us-west-2/s3/aws4_request",
            $history[0]["request"]->getHeaderLine("authorization"),
        );
        self::assertSame(
            Json::encode($snapshot->toArray()),
            (string) $history[0]["request"]->getBody(),
        );
        self::assertSame(
            "/snapshot-bucket",
            $history[2]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "list-type=2&prefix=archive%2Fsessions%2Fsession-1%2F",
            $history[2]["request"]->getUri()->getQuery(),
        );
        self::assertSame(
            "/snapshot-bucket/archive/sessions/session-1/" .
                $snapshotId .
                ".json",
            $history[4]["request"]->getUri()->getPath(),
        );
    }

    public function testS3SessionManagerDeletesSnapshotsReturnedByListing(): void
    {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $mock = new MockHandler([
            new Response(
                200,
                [],
                $this->listResponseXml([
                    "archive/sessions/session-1/snap-b.json",
                    "archive/sessions/session-1/snap-a.json",
                ]),
            ),
            new Response(204),
            new Response(204),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client([
            "handler" => $stack,
            "base_uri" => "https://example.test",
        ]);
        $manager = new S3SessionManager(
            bucket: "snapshot-bucket",
            prefix: "archive/sessions",
            region: "us-east-1",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $client,
            endpoint: "https://example.test",
            clock: static fn(): \DateTimeImmutable => new \DateTimeImmutable(
                "2024-01-02T03:04:05Z",
            ),
        );

        $manager->delete("session-1");

        self::assertIsArray($history);
        self::assertCount(3, $history);
        self::assertSame("GET", $history[0]["request"]->getMethod());
        self::assertSame("DELETE", $history[1]["request"]->getMethod());
        self::assertSame("DELETE", $history[2]["request"]->getMethod());
        self::assertSame(
            "/snapshot-bucket/archive/sessions/session-1/snap-b.json",
            $history[1]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "/snapshot-bucket/archive/sessions/session-1/snap-a.json",
            $history[2]["request"]->getUri()->getPath(),
        );
    }

    private function snapshot(string $text): Snapshot
    {
        return new Snapshot(
            messages: [Message::assistant($text)],
            appState: ["count" => 1],
            modelState: ["response_id" => "resp_1"],
            systemPrompt: "Prompt",
            conversationManagerClass: SlidingWindowConversationManager::class,
            conversationManagerState: ["windowSize" => 2],
            interruptState: [],
        );
    }

    /** @param list<string> $keys */
    private function listResponseXml(array $keys): string
    {
        $contents = "";
        foreach ($keys as $key) {
            $contents .=
                "<Contents><Key>" .
                htmlspecialchars($key, ENT_XML1) .
                "</Key></Contents>";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' .
            '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">' .
            $contents .
            "</ListBucketResult>";
    }
}
