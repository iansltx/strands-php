<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\WritableBuffer;
use Amp\ByteStream\WritableStream;
use Amp\DeferredFuture;
use Amp\NullCancellation;
use Amp\Pipeline\Queue;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\TestCase;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\IO\ConsoleIO;
use Strands\Bidi\IO\ConsoleIOConfig;
use Strands\Bidi\Models\BidiModel;
use Strands\Bidi\Types\BidiConnectionRestartEvent;
use Strands\Bidi\Types\BidiReasoningDeltaEvent;
use Strands\Bidi\Types\BidiReasoningStartEvent;
use Strands\Bidi\Types\BidiTextDeltaEvent;
use Strands\Bidi\Types\BidiTextStartEvent;
use Strands\Bidi\Types\BidiTextStopEvent;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Bidi\Types\BidiTranscriptDeltaEvent;
use Strands\Bidi\Types\BidiTranscriptStartEvent;
use Strands\Messages\ToolUseBlock;

use function Amp\async;

final class CurrentBidiConsoleTest extends TestCase
{
    public function testLiveOutputPreservesTheDraftAndInputSupportsGraphemeBackspace(): void
    {
        $characters = new Queue();
        $draft = new DeferredFuture();
        $renderings = [];
        $writer = $this->createMock(WritableStream::class);
        $writer->expects(self::atLeastOnce())->method('write')->willReturnCallback(static function (string $text) use (&$renderings, $draft): void {
            $renderings[] = $text;
            if (!$draft->isComplete() && str_contains($text, 'You: caé')) {
                $draft->complete();
            }
        });
        $console = new ConsoleIO(
            new ConsoleIOConfig(placeholder: 'Type a message'),
            new ReadableIterableStream($characters->iterate()),
            $writer,
            interactive: true,
        );
        $agent = new BidiAgent($this->createStub(BidiModel::class));
        $input = $console->input();
        $output = $console->output();
        self::assertSame($input, $console->input());
        $cancellation = new TimeoutCancellation(2);
        $input->start($agent);
        $output->start($agent);
        try {
            $read = async(static fn (): mixed => $input->read($cancellation));
            $characters->pushAsync('caé');
            $draft->getFuture()->await($cancellation);
            $output->write(new BidiTextStartEvent('answer'), $cancellation);
            $output->write(new BidiTextDeltaEvent('Streaming', 'answer'), $cancellation);
            $visible = end($renderings);
            self::assertIsString($visible);
            self::assertStringContainsString("Assistant: Streaming\nYou: caé", $visible);
            $characters->pushAsync("\x7ft\r\nsecond\n");
            self::assertSame('cat', $read->await($cancellation));
            self::assertSame('second', $input->read($cancellation));
            $output->write(new BidiTextStopEvent('answer'), $cancellation);
        } finally {
            $input->stop();
            $output->stop();
            $characters->complete();
        }
        self::assertStringContainsString('You: Type a message', $renderings[0]);
        self::assertStringContainsString("Assistant: Streaming\nYou: cat\nYou: second\n", implode('', $renderings));
    }

    public function testNonTerminalOutputFiltersBlocksAndFlushesPartialContentOnRestart(): void
    {
        $writer = new WritableBuffer();
        $console = new ConsoleIO(
            new ConsoleIOConfig(showReasoning: false),
            new ReadableBuffer(" \r\nfirst\r\nlast"),
            $writer,
        );
        $agent = new BidiAgent($this->createStub(BidiModel::class));
        $input = $console->input();
        $output = $console->output();
        $cancellation = new NullCancellation();
        $input->start($agent);
        $output->start($agent);
        try {
            self::assertSame('first', $input->read($cancellation));
            self::assertSame('last', $input->read($cancellation));
            self::assertNull($input->read($cancellation));
            $output->write(new BidiReasoningStartEvent('hidden'), $cancellation);
            $output->write(new BidiReasoningDeltaEvent('internal draft', 'hidden'), $cancellation);
            $output->write(new BidiTranscriptStartEvent('user', 'spoken'), $cancellation);
            $output->write(new BidiTranscriptDeltaEvent("hello\x1b[2J", 'user', 'spoken'), $cancellation);
            $output->write(new BidiToolUseBlocksEvent([new ToolUseBlock('search', 'tool-1')]), $cancellation);
            $output->write(new BidiConnectionRestartEvent('scheduled'), $cancellation);
        } finally {
            $input->stop();
            $output->stop();
            $writer->end();
        }
        self::assertSame("You: first\nYou: last\nYou: hello[2J\nTools: search\n", $writer->buffer());
    }

    public function testStoppingInputReleasesAPendingReadWithoutClosingTheBorrowedStream(): void
    {
        $characters = new Queue();
        $stream = new ReadableIterableStream($characters->iterate());
        $output = new WritableBuffer();
        $console = new ConsoleIO(terminalInput: $stream, terminalOutput: $output);
        $input = $console->input();
        $input->start(new BidiAgent($this->createStub(BidiModel::class)));
        $reading = new DeferredFuture();
        $blocked = async(static function () use ($input, $reading): mixed {
            $reading->complete();
            return $input->read(new NullCancellation());
        });

        $reading->getFuture()->await(new TimeoutCancellation(2));
        $input->stop();
        try {
            self::assertNull($blocked->await(new TimeoutCancellation(2)));
            self::assertFalse($stream->isClosed());
        } finally {
            $characters->complete();
        }
    }
}
