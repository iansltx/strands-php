<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\ByteStream\WritableStream;
use Amp\Sync\LocalMutex;

/** @internal Retains incomplete terminal lines so streamed output preserves the input draft. */
final class ConsoleDisplay
{
    /** @var array<string, array{label: string, text: string, done: bool}> */
    private array $blocks = [];
    private readonly LocalMutex $writing;
    private int $streams = 0;
    private int $renderedLines = 0;
    private string $draft = '';

    public function __construct(
        private readonly WritableStream $terminal,
        private readonly string $placeholder,
        private readonly bool $interactive,
    ) {
        $this->writing = new LocalMutex();
    }

    public function start(): void
    {
        $this->streams++;
        $this->redraw();
    }

    public function stop(): void
    {
        if ($this->streams > 0 && --$this->streams === 0) {
            $this->finishAll();
        }
    }

    public function draft(string $draft): void
    {
        if ($draft !== $this->draft) {
            $this->draft = $draft;
            $this->redraw();
        }
    }

    public function submitted(string $text): void
    {
        $this->draft = '';
        $this->startBlock(bin2hex(random_bytes(16)), 'You', $text, true);
    }

    public function startBlock(string $id, string $label, string $text = '', bool $done = false): void
    {
        $this->blocks[$id] = ['label' => $label, 'text' => $text, 'done' => $done];
        $this->redraw();
    }

    public function append(string $id, string $text): void
    {
        if (isset($this->blocks[$id])) {
            $this->blocks[$id]['text'] .= $text;
            $this->redraw();
        }
    }

    public function finish(string $id): void
    {
        if (isset($this->blocks[$id])) {
            $this->blocks[$id]['done'] = true;
            $this->redraw();
        }
    }

    public function finishAll(): void
    {
        foreach (array_keys($this->blocks) as $id) {
            $this->blocks[$id]['done'] = true;
        }
        $this->redraw();
    }

    private function redraw(): void
    {
        $lock = $this->writing->acquire();
        try {
            $text = '';
            if ($this->renderedLines > 0) {
                $up = $this->renderedLines - 1;
                $text = "\r" . ($up > 0 ? "\033[{$up}A" : '') . "\033[J";
            }
            foreach ($this->blocks as $id => $block) {
                if (!$block['done']) {
                    break;
                }
                $text .= self::line($block) . "\n";
                unset($this->blocks[$id]);
            }
            $this->renderedLines = 0;
            if ($this->interactive && $this->streams > 0) {
                $draft = $this->draft === '' ? $this->placeholder : $this->draft;
                $visible = [...array_map(self::line(...), array_values($this->blocks)), 'You: ' . self::plain($draft)];
                $this->renderedLines = self::height($visible);
                $text .= implode("\n", $visible);
            }
            if ($text !== '') {
                $this->terminal->write($text);
            }
        } finally {
            $lock->release();
        }
    }

    /** @param array{label: string, text: string, done: bool} $block */
    private static function line(array $block): string
    {
        return $block['label'] . ': ' . self::plain($block['text']);
    }

    private static function plain(string $text): string
    {
        return preg_replace('/[\x00-\x09\x0b-\x1f\x7f]/', '', $text) ?? $text;
    }

    /** @param list<string> $visible */
    private static function height(array $visible): int
    {
        $columns = max(1, (int) (getenv('COLUMNS') ?: 80));
        $lines = 0;
        foreach (explode("\n", implode("\n", $visible)) as $line) {
            $width = function_exists('mb_strwidth') ? mb_strwidth($line, 'UTF-8') : strlen($line);
            $lines += max(1, intdiv(max(0, $width - 1), $columns) + 1);
        }

        return $lines;
    }
}
