<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Strands\Bidi\Agent\BidiAgent;

/** @internal Reads lines cooperatively and updates the shared terminal draft between keystrokes. */
final class ConsoleInputStream implements InputStream
{
    private ?BidiAgent $agent = null;
    private ?DeferredCancellation $active = null;
    private string $buffer = '';
    private int $offset = 0;
    private string $line = '';
    private bool $skipLineFeed = false;
    private string $escape = '';

    public function __construct(
        private readonly ReadableStream $terminal,
        private readonly ConsoleDisplay $display,
        private readonly bool $interactive,
        private readonly ?ConsoleTerminalMode $mode,
    ) {
    }

    public function start(BidiAgent $agent): void
    {
        if ($this->active !== null) {
            throw new \LogicException('Console input is already running.');
        }
        $this->active = new DeferredCancellation();
        $this->agent = $agent;
        $this->buffer = $this->line = $this->escape = '';
        $this->offset = 0;
        $this->skipLineFeed = false;
        $this->mode?->start();
        $this->display->start();
    }

    public function read(Cancellation $cancellation): ?string
    {
        $active = $this->active ?? throw new \LogicException('Start console input before reading.');
        $stop = new CompositeCancellation($cancellation, $active->getCancellation());
        try {
            while (true) {
                $stop->throwIfRequested();
                if ($this->offset >= strlen($this->buffer)) {
                    $this->display->draft($this->line);
                    $chunk = $this->terminal->read($stop);
                    if ($chunk === null) {
                        return $this->submit();
                    }
                    $this->buffer = $chunk;
                    $this->offset = 0;
                    continue;
                }
                $char = $this->buffer[$this->offset++];
                if ($this->skipLineFeed) {
                    $this->skipLineFeed = false;
                    if ($char === "\n") {
                        continue;
                    }
                }
                if ($this->interactive && $this->consumeEscape($char)) {
                    continue;
                }
                if ($char === "\r" || $char === "\n") {
                    $this->skipLineFeed = $char === "\r";
                    $submitted = $this->submit();
                    if ($submitted !== null) {
                        return $submitted;
                    }
                    continue;
                }
                if ($this->interactive && ($char === "\x03" || ($char === "\x04" && $this->line === ''))) {
                    $this->agent?->stop();
                    return null;
                }
                if ($this->interactive && $char === "\x04") {
                    return $this->submit();
                }
                $this->edit($char);
            }
        } catch (CancelledException $error) {
            if (!$active->isCancelled() || $cancellation->isRequested()) {
                throw $error;
            }

            return null;
        }
    }

    public function stop(): void
    {
        if ($this->active === null) {
            return;
        }
        $this->active->cancel();
        $this->active = null;
        $this->agent = null;
        try {
            $this->mode?->stop();
        } finally {
            $this->display->draft('');
            $this->display->stop();
        }
    }

    private function submit(): ?string
    {
        $line = $this->line;
        $this->line = '';
        if (trim($line) === '') {
            return null;
        }
        if (preg_match('//u', $line) !== 1) {
            throw new \UnexpectedValueException('Console input must be valid UTF-8.');
        }
        $this->display->submitted($line);

        return $line;
    }

    private function edit(string $char): void
    {
        if ($this->interactive && ($char === "\x7f" || $char === "\x08")) {
            $this->line = preg_replace('/\X\z/u', '', $this->line) ?? substr($this->line, 0, -1);
        } elseif ($this->interactive && $char === "\x15") {
            $this->line = '';
        } elseif ($char >= ' ' || $char === "\t") {
            $this->line .= $char;
        }
    }

    private function consumeEscape(string $char): bool
    {
        if ($char === "\x1b") {
            $this->escape = $char;
            return true;
        }
        if ($this->escape === "\x1b") {
            $this->escape = $char === '[' || $char === 'O' ? $char : '';
            return $this->escape !== '';
        }
        if ($this->escape !== '') {
            if ($char >= '@' && $char <= '~') {
                $this->escape = '';
            }
            return true;
        }

        return false;
    }
}
