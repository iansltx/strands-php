<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

/** @internal Restores the original terminal settings after live keyboard editing. */
final class ConsoleTerminalMode
{
    private ?string $original = null;

    public function start(): void
    {
        if ($this->original !== null || !stream_isatty(STDIN)) {
            return;
        }
        $original = self::stty(['-g']);
        if ($original !== null && $original !== '' && self::stty(['-icanon', '-echo', '-isig', 'min', '1', 'time', '0']) !== null) {
            $this->original = $original;
        }
    }

    public function stop(): void
    {
        if ($this->original !== null) {
            self::stty([$this->original]);
            $this->original = null;
        }
    }

    public function __destruct()
    {
        $this->stop();
    }

    /** @param list<string> $arguments */
    private static function stty(array $arguments): ?string
    {
        $process = @proc_open(['stty', ...$arguments], [STDIN, ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if ($process === false) {
            return null;
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 && $output !== false ? trim($output) : null;
    }
}
