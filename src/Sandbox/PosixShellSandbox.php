<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use Generator;
use Strands\Tools\Tool;
use Strands\VendedTools\FileEditor;
use Strands\VendedTools\Shell;

/**
 * Shell-backed defaults for remote runtimes. Subclasses implement executeStreaming()
 * and must honor timeout, cwd, env, and cancellation there.
 */
abstract class PosixShellSandbox extends AbstractSandbox
{
    /** @return list<Tool> */
    protected function remoteTools(string $location, ?string $workingDirectory): array
    {
        $cwd = $workingDirectory === null ? '' : ' Working directory: ' . $workingDirectory . '.';

        return [
            FileEditor::forSandbox($this, FileEditor::DESCRIPTION . ' Files are ' . $location . '.'),
            Shell::make($this, 'sandbox_shell', Shell::DESCRIPTION . ' Runs ' . $location . '.' . $cwd),
        ];
    }

    public function executeCodeStreaming(string $code, string $language, ?ExecuteOptions $options = null): Generator
    {
        PosixShell::validateLanguage($language);
        $eof = self::eofMarker();
        $encoded = base64_encode($code);
        yield from $this->executeStreaming("base64 -d << '{$eof}' | {$language}\n{$encoded}\n{$eof}", $options);
    }

    public function readFile(string $path): string
    {
        $quoted = PosixShell::quotePath($path);
        // Classify the failure remotely so local permissions and translated stderr are irrelevant.
        $command = '{ test -e ' . $quoted . ' || { p=' . $quoted . '; '
            . 'while p=$(dirname -- "$p" && printf .); do p=${p%.}; p=${p%?}; test -d "$p" && break; done; '
            . 'test -x "$p" || exit 79; exit 77; }; '
            . 'test -r ' . $quoted . ' || exit 79; test -d ' . $quoted . ' && exit 78; base64 < ' . $quoted . '; }';
        $result = $this->execute($command);
        if ($result->exitCode !== 0) {
            throw match ($result->exitCode) {
                77 => new SandboxPathNotFoundError($path),
                78 => new SandboxIsADirectoryError($path),
                79 => new SandboxPermissionError($path),
                default => new SandboxError($result->stderr !== '' ? $result->stderr : "Failed to read file: {$path}"),
            };
        }
        $decoded = base64_decode(preg_replace('/\s+/', '', $result->stdout) ?? '', true);
        if ($decoded === false) {
            throw new SandboxError("Failed to decode base64 contents of file: {$path}");
        }

        return $decoded;
    }

    public function writeFile(string $path, string $content): void
    {
        $quoted = PosixShell::quotePath($path);
        $eof = self::eofMarker();
        $encoded = base64_encode($content);
        // A sentinel prevents command substitution from stripping parent-name
        // newlines. Remove the sentinel and exactly dirname's one output newline.
        $command = 'strands_parent=$(dirname ' . $quoted . " && printf '.') || exit\n"
            . 'strands_parent=${strands_parent%?}' . "\n"
            . 'strands_parent=${strands_parent%?}' . "\n"
            . 'mkdir -p "$strands_parent" && base64 -d << '
            . "'{$eof}' > {$quoted}\n{$encoded}\n{$eof}";
        $result = $this->execute($command);
        if ($result->exitCode !== 0) {
            throw new SandboxError($result->stderr !== '' ? $result->stderr : "Failed to write file: {$path}");
        }
    }

    public function removeFile(string $path): void
    {
        $result = $this->execute('rm ' . PosixShell::quotePath($path));
        if ($result->exitCode !== 0) {
            throw new SandboxError($result->stderr !== '' ? $result->stderr : "Failed to remove file: {$path}");
        }
    }

    public function listFiles(string $path): array
    {
        $quoted = PosixShell::quotePath($path);
        // Exit 77 denotes a missing directory. ls is only a permission/I/O check;
        // names travel as base64 records so no valid filename is a delimiter.
        $command = "test -d {$quoted} || exit 77; ls -a {$quoted} >/dev/null || exit\n"
            . "for entry in {$quoted}/* {$quoted}/.[!.]* {$quoted}/..?*; do\n"
            . <<<'SH'
    [ -e "$entry" ] || [ -L "$entry" ] || continue
    if [ -d "$entry" ]; then printf 'd\t'; else printf 'f\t'; fi
    printf '%s' "${entry##*/}" | base64 | tr -d '\r\n'
    printf '\n'
done
SH;
        $result = $this->execute($command);
        if ($result->exitCode === 77) {
            throw new SandboxPathNotFoundError($path);
        }
        if ($result->exitCode !== 0) {
            throw new SandboxError($result->stderr !== '' ? $result->stderr : "Failed to list directory: {$path}");
        }
        if ($result->stdout !== '' && !str_ends_with($result->stdout, "\n")) {
            throw new SandboxError("Incomplete directory listing record: {$path}");
        }
        $entries = [];
        foreach (explode("\n", $result->stdout) as $raw) {
            $line = rtrim($raw, "\r");
            if ($line === '') {
                continue;
            }
            if (preg_match('/\A([df])\t([a-zA-Z0-9+\/]+={0,2})\z/', $line, $record) !== 1) {
                throw new SandboxError("Invalid directory listing record: {$path}");
            }
            $name = base64_decode($record[2], true);
            if (
                $name === false || $name === '' || $name === '.' || $name === '..'
                || str_contains($name, '/') || str_contains($name, "\0")
            ) {
                throw new SandboxError("Invalid directory listing filename: {$path}");
            }
            $entries[] = new FileInfo($name, $record[1] === 'd');
        }
        usort($entries, static fn(FileInfo $left, FileInfo $right): int => strcmp($left->name, $right->name));

        return $entries;
    }

    private static function eofMarker(): string
    {
        return 'STRANDS_EOF_' . bin2hex(random_bytes(8));
    }
}
