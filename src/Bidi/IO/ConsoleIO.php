<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\WritableStream;

use function Amp\ByteStream\getStdin;
use function Amp\ByteStream\getStdout;

/** A shared terminal input and streamed display for a live Bidi agent. */
final class ConsoleIO
{
    private readonly ConsoleDisplay $display;
    private readonly bool $interactive;
    private ?ConsoleInputStream $input = null;

    public function __construct(
        private readonly ConsoleIOConfig $config = new ConsoleIOConfig(),
        private readonly ?ReadableStream $terminalInput = null,
        ?WritableStream $terminalOutput = null,
        ?bool $interactive = null,
    ) {
        $this->interactive = $interactive ?? (
            $terminalInput === null && $terminalOutput === null
            && defined('STDIN') && defined('STDOUT') && stream_isatty(STDIN) && stream_isatty(STDOUT)
        );
        $this->display = new ConsoleDisplay($terminalOutput ?? getStdout(), $this->config->placeholder, $this->interactive);
    }

    public function input(): InputStream
    {
        return $this->input ??= new ConsoleInputStream(
            $this->terminalInput ?? getStdin(),
            $this->display,
            $this->interactive,
            $this->interactive && $this->terminalInput === null && PHP_OS_FAMILY !== 'Windows' ? new ConsoleTerminalMode() : null,
        );
    }

    public function output(): OutputStream
    {
        return new ConsoleOutputStream($this->display, $this->config);
    }
}
