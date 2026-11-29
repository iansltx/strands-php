<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Exceptions\ModelNetworkError;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\GeminiModel;
use Strands\Retry\DefaultModelRetryStrategy;
use Strands\Retry\ExponentialBackoffConfig;
use Strands\Retry\ModelRetryStrategy;
use Strands\Support\Json;

final class CurrentModelRecoveryTest extends TestCase
{
    public function testGoogleRetriesAConnectionFailureAndDroppedResponseBody(): void
    {
        $partial = self::payload('Partial');
        $broken = FnStream::decorate(Utils::streamFor(''), [
            'eof' => static fn (): bool => false,
            'read' => static function (int $length) use (&$partial): string {
                if ($partial === '') {
                    throw new \RuntimeException('The response connection closed');
                }
                $bytes = $partial;
                $partial = '';

                return $bytes;
            },
        ]);
        $mock = new MockHandler([
            new ConnectException('Connection failed', new Request('POST', 'https://example.test')),
            new Response(200, ['Content-Type' => 'text/event-stream'], $broken),
            new Response(200, ['Content-Type' => 'text/event-stream'], self::payload(' recovered', 'STOP')),
        ]);
        $waits = [];
        $agent = new Agent(new AgentConfig(
            model: new GeminiModel(apiKey: 'test', client: new Client(['handler' => HandlerStack::create($mock)]), additionalConfig: ['useNativeTokenCount' => false]),
            retryStrategy: new DefaultModelRetryStrategy(static function (int $wait) use (&$waits): void {
                $waits[] = $wait;
            }),
        ));
        $errors = [];
        $agent->hooks()->add(AfterModelCallEvent::class, static function (object $event) use (&$errors): void {
            if ($event instanceof AfterModelCallEvent && $event->error !== null) {
                $errors[] = $event->error::class;
            }
        });

        self::assertSame(' recovered', $agent->invoke('test')->text());
        self::assertSame([ModelNetworkError::class, ModelNetworkError::class], $errors);
        self::assertSame([4000, 8000], $waits);
        self::assertCount(0, $mock);
    }

    public function testAgentCancellationInterruptsRetryDelayBeforeTheNextRequest(): void
    {
        $mock = new MockHandler([
            new Response(429, [], '{"error":{"message":"Rate limited"}}'),
            new Response(200, ['Content-Type' => 'text/event-stream'], self::payload('Unexpected retry', 'STOP')),
        ]);
        $agent = new Agent(new AgentConfig(
            model: new GeminiModel(apiKey: 'test', client: new Client(['handler' => HandlerStack::create($mock)]), additionalConfig: ['useNativeTokenCount' => false]),
            retryStrategy: new ModelRetryStrategy(new ExponentialBackoffConfig(initialDelayMs: 400)),
        ));
        $timer = null;
        $agent->hooks()->add(AfterModelCallEvent::class, static function (object $event) use (&$timer): void {
            if ($event instanceof AfterModelCallEvent && $event->error !== null) {
                $timer = EventLoop::delay(0.02, static fn () => $event->agent->cancel('Finished waiting'));
            }
        });

        try {
            $result = $agent->invoke('test');
            self::assertSame(StopReason::Cancelled, $result->stopReason);
            self::assertTrue($result->cancelSignalSet);
            self::assertSame('Finished waiting', $result->text());
            self::assertCount(1, $mock);
        } finally {
            if ($timer !== null) {
                EventLoop::cancel($timer);
            }
        }
    }

    public function testActualProviderContextOverflowTriggersConversationReduction(): void
    {
        $mock = new MockHandler([
            new Response(400, [], '{"error":{"message":"The input is too long"}}'),
            new Response(200, ['Content-Type' => 'text/event-stream'], self::payload('Reduced', 'STOP')),
        ]);
        $requests = [];
        $handler = HandlerStack::create($mock);
        $handler->push(Middleware::history($requests));
        $agent = new Agent(new AgentConfig(
            model: new GeminiModel(apiKey: 'test', client: new Client(['handler' => $handler]), additionalConfig: ['useNativeTokenCount' => false]),
            conversationManager: new SlidingWindowConversationManager(),
            messages: [Message::user('Earlier question'), Message::assistant('Earlier answer')],
        ));

        self::assertSame('Reduced', $agent->invoke('Current question')->text());
        self::assertIsArray($requests);
        self::assertCount(2, $requests);
        $first = Json::decodeObject((string) $requests[0]['request']->getBody());
        $second = Json::decodeObject((string) $requests[1]['request']->getBody());
        self::assertIsArray($first['contents']);
        self::assertIsArray($second['contents']);
        self::assertCount(3, $first['contents']);
        self::assertCount(1, $second['contents']);
        self::assertSame('Current question', $second['contents'][0]['parts'][0]['text']);
    }

    private static function payload(string $text, ?string $finish = null): string
    {
        return 'data: ' . Json::encode(['candidates' => [Json::omitNull([
            'content' => ['parts' => [['text' => $text]]],
            'finishReason' => $finish,
        ])]]) . "\n\n";
    }
}
