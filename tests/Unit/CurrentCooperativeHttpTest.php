<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\TimeoutCancellation;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;
use Strands\Models\CooperativeHttpHandler;
use Strands\Runtime\CancellationScope;

use function Amp\async;
use function Amp\delay;

final class CurrentCooperativeHttpTest extends TestCase
{
    public function testGuzzleRequestAndShortStreamingReadsSuspendWithoutBlockingOtherFibers(): void
    {
        $requestStarted = new DeferredFuture();
        $sendHeaders = new DeferredFuture();
        $sendTail = new DeferredFuture();
        $amp = $this->createMock(DelegateHttpClient::class);
        $amp->expects(self::once())->method('request')->willReturnCallback(static function (
            Request $request,
            Cancellation $cancellation,
        ) use (
            $requestStarted,
            $sendHeaders,
            $sendTail,
        ): Response {
            self::assertSame('https://model.example/response', (string) $request->getUri());
            self::assertSame('POST', $request->getMethod());
            self::assertSame('request-id', $request->getHeader('x-request-id'));
            self::assertSame(18, $request->getBody()->getContentLength());
            $requestStarted->complete(null);
            $sendHeaders->getFuture()->await($cancellation);
            $chunks = static function () use ($sendTail, $cancellation): \Generator {
                yield 'first';
                $sendTail->getFuture()->await($cancellation);
                yield 'last';
            };

            return new Response('2', 200, null, ['content-type' => ['text/event-stream']], new ReadableIterableStream($chunks()), $request);
        });
        $client = new Client(['handler' => HandlerStack::create(new CooperativeHttpHandler($amp)), 'proxy' => []]);
        $response = async(static fn () => $client->request('POST', 'https://model.example/response', [
            'json' => ['message' => 'ping'],
            'headers' => ['x-request-id' => 'request-id'],
            'stream' => true,
        ]));

        try {
            $requestStarted->getFuture()->await(new TimeoutCancellation(2));
            $sendHeaders->complete(null);
            $body = $response->await(new TimeoutCancellation(2))->getBody();
            self::assertSame('first', async(static fn (): string => $body->read(8_192))->await(new TimeoutCancellation(2)));
            self::assertSame(5, $body->tell());
            self::assertFalse($body->eof());
            $sendTail->complete(null);
            self::assertSame('last', $body->getContents());
            self::assertTrue($body->eof());
        } finally {
            if (!$sendHeaders->isComplete()) {
                $sendHeaders->complete(null);
            }
            if (!$sendTail->isComplete()) {
                $sendTail->complete(null);
            }
        }
    }

    public function testClientErrorKeepsReadableAndSeekableResponseDetails(): void
    {
        $amp = $this->createMock(DelegateHttpClient::class);
        $amp->expects(self::once())->method('request')->willReturnCallback(static fn (Request $request): Response =>
            new Response('1.1', 400, 'Bad Request', [], 'schema rejected', $request));
        $client = new Client(['handler' => HandlerStack::create(new CooperativeHttpHandler($amp)), 'proxy' => []]);

        try {
            $client->request('POST', 'https://model.example/response', ['stream' => true]);
            self::fail('Expected a Guzzle client exception.');
        } catch (ClientException $error) {
            self::assertSame('schema rejected', (string) $error->getResponse()->getBody());
            self::assertSame('schema rejected', (string) $error->getResponse()->getBody());
        }
    }

    public function testResponseBodyOwnsTheTransferUntilReadOrClosed(): void
    {
        $owner = new DeferredFuture();
        $amp = $this->createMock(DelegateHttpClient::class);
        $amp->expects(self::once())->method('request')->willReturnCallback(static function (
            Request $request,
            Cancellation $cancellation,
        ) use ($owner): Response {
            $owner->complete($cancellation);
            $chunks = static function () use ($cancellation): \Generator {
                delay(0.01);
                $cancellation->throwIfRequested();
                yield 'still streaming';
            };

            return new Response('1.1', 200, null, [], new ReadableIterableStream($chunks()), $request);
        });
        $client = new Client(['handler' => HandlerStack::create(new CooperativeHttpHandler($amp)), 'proxy' => []]);
        $body = $client->request('GET', 'https://model.example/response', ['stream' => true])->getBody();
        $cancellation = $owner->getFuture()->await();
        try {
            self::assertSame('still streaming', $body->read(8_192));
            self::assertInstanceOf(Cancellation::class, $cancellation);
            self::assertFalse($cancellation->isRequested());
        } finally {
            $body->close();
        }
        self::assertTrue($cancellation->isRequested());
    }

    public function testParentCancellationAbortsARequestStillWaitingForHeaders(): void
    {
        $parent = new DeferredCancellation();
        $waiting = new DeferredFuture();
        $never = new DeferredFuture();
        $amp = $this->createMock(DelegateHttpClient::class);
        $amp->expects(self::once())->method('request')->willReturnCallback(static function (Request $request, Cancellation $signal) use ($waiting, $never): Response {
            $waiting->complete(null);
            $never->getFuture()->await($signal);

            return new Response('1.1', 200, null, [], '', $request);
        });
        $client = new Client(['handler' => HandlerStack::create(new CooperativeHttpHandler($amp)), 'proxy' => []]);
        $transfer = async(static fn () => CancellationScope::run($parent->getCancellation(), static fn () => $client->request('GET', 'https://model.example/response')));
        $waiting->getFuture()->await();
        $parent->cancel();

        $this->expectException(CancelledException::class);
        $transfer->await();
    }
}
