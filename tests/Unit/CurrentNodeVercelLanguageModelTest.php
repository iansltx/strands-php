<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Process\Process;
use Amp\Process\ProcessException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Strands\Agent\CancellationToken;
use Strands\Exceptions\ContextWindowOverflowError;
use Strands\Exceptions\ModelNetworkError;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\NodeVercelLanguageModel;
use Strands\Models\StreamOptions;
use Strands\Models\VercelModel;
use Strands\Retry\DefaultModelRetryStrategy;

final class CurrentNodeVercelLanguageModelTest extends TestCase
{
    protected function setUp(): void
    {
        try {
            $node = Process::start(['node', '--version']);
            if ($node->join() !== 0) {
                self::markTestSkipped('The optional Node runtime is required for the Vercel worker test.');
            }
        } catch (ProcessException) {
            self::markTestSkipped('The optional Node runtime is required for the Vercel worker test.');
        }
    }

    public function testTranslatesProviderFileValuesAndStreamsARealNodeModule(): void
    {
        $stream = self::model()->streamAggregated([Message::user([
            new ImageBlock('png', ['bytes' => "\x89\x00"]),
            new ImageBlock('png', ['url' => 'https://example.test/image.png']),
        ])]);
        iterator_to_array($stream, false);
        self::assertSame('137,0 example.test', $stream->getReturn()->message->text());
        self::assertSame(3, $stream->getReturn()->metadata?->usage?->totalTokens());
    }

    public function testCancellationInterruptsPendingReadsAndAbortsTheProvider(): void
    {
        $marker = tmpfile();
        self::assertIsResource($marker);
        $path = stream_get_meta_data($marker)['uri'] ?? null;
        self::assertIsString($path);
        $token = new CancellationToken();
        $model = self::model(['test-mode' => 'cancel', 'test-marker' => $path]);
        $deltas = [];
        $timer = null;
        try {
            foreach ($model->stream([], new StreamOptions(cancellationSignal: $token)) as $event) {
                if ($event instanceof ModelContentBlockDeltaEvent) {
                    $deltas[] = $event->delta['text'];
                    $timer = EventLoop::delay(0.02, $token->cancel(...));
                }
            }
            self::assertSame(['streaming'], $deltas);
            self::assertSame('aborted', file_get_contents($path));
        } finally {
            if ($timer !== null) {
                EventLoop::cancel($timer);
            }
            fclose($marker);
        }
    }

    /** @return iterable<string, array{string, class-string<\Throwable>, bool}> */
    public static function failures(): iterable
    {
        yield 'throttled' => ['throttle', ModelThrottledError::class, true];
        yield 'context' => ['overflow', ContextWindowOverflowError::class, false];
        yield 'network' => ['network', ModelNetworkError::class, true];
        yield 'failed read' => ['reader-error', ModelNetworkError::class, true];
    }

    /** @param class-string<\Throwable> $class */
    #[DataProvider('failures')]
    public function testClassifiesStartAndReadErrorsForAgentRetry(string $mode, string $class, bool $retryable): void
    {
        try {
            iterator_to_array(self::model(['test-mode' => $mode])->stream([]), false);
            self::fail('Expected the Node provider to fail');
        } catch (\Throwable $error) {
            self::assertInstanceOf($class, $error);
            $strategy = new DefaultModelRetryStrategy();
            self::assertSame($retryable, $strategy->shouldRetry($error, 1));
            self::assertFalse($strategy->shouldRetry($error, 6));
        }
    }

    /** @param array<string, string> $headers */
    private static function model(array $headers = []): VercelModel
    {
        return new VercelModel(
            new NodeVercelLanguageModel(dirname(__DIR__) . '/Fixtures/vercel_provider.mjs', 'fixture', 'test.chat', 'provider'),
            ['headers' => $headers],
        );
    }
}
