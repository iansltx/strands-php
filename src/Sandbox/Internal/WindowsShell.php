<?php

declare(strict_types=1);

namespace Strands\Sandbox\Internal;

use Strands\Sandbox\PosixShell;
use Strands\Sandbox\SandboxError;

/** @internal The current upstream PowerShell command and environment semantics. */
final class WindowsShell
{
    /** @return list<string> */
    public static function args(string $command): array
    {
        $script = implode("\n", [
            '[Console]::OutputEncoding = [System.Text.Encoding]::UTF8',
            '$OutputEncoding = [System.Text.UTF8Encoding]::new($false)',
            $command,
            '$ok = $?',
            'if (-not $ok) { if ($LASTEXITCODE) { exit $LASTEXITCODE } else { exit 1 } }',
        ]);
        // The input is text, so reject invalid UTF-8 rather than silently corrupting the script.
        if (preg_match('//u', $script) !== 1) {
            throw new SandboxError('PowerShell commands must be valid UTF-8');
        }
        $utf16 = '';
        preg_match_all('/./us', $script, $characters);
        foreach ($characters[0] as $character) {
            $bytes = array_values(unpack('C*', $character) ?: []);
            $point = match (count($bytes)) {
                1 => $bytes[0],
                2 => (($bytes[0] & 0x1f) << 6) | ($bytes[1] & 0x3f),
                3 => (($bytes[0] & 0x0f) << 12) | (($bytes[1] & 0x3f) << 6) | ($bytes[2] & 0x3f),
                default => (($bytes[0] & 7) << 18) | (($bytes[1] & 0x3f) << 12) | (($bytes[2] & 0x3f) << 6) | ($bytes[3] & 0x3f),
            };
            if ($point < 0x10000) {
                $utf16 .= pack('v', $point);
            } else {
                $point -= 0x10000;
                $utf16 .= pack('v2', 0xd800 | ($point >> 10), 0xdc00 | ($point & 0x3ff));
            }
        }

        // EncodedCommand avoids Windows argv quoting, but still has the OS command-line size limit.
        return ['-NoProfile', '-NonInteractive', '-EncodedCommand', base64_encode($utf16)];
    }

    /**
     * @param array<string, string> $host
     * @param array<string, string>|null $extra
     * @return array<string, string>
     */
    public static function hostEnvWith(array $host, ?array $extra = null): array
    {
        PosixShell::validateEnvKeys($extra ?? []);
        foreach ($extra ?? [] as $key => $value) {
            foreach (array_keys($host) as $existing) {
                if (strcasecmp($existing, $key) === 0) {
                    unset($host[$existing]);
                }
            }
            $host[$key] = $value;
        }

        return $host;
    }
}
