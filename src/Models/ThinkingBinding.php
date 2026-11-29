<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\Exception\RequestException;

/** @internal Recovery for thinking blocks invalidated by edits to preceding history. */
final class ThinkingBinding
{
    public const string BETA = 'thinking-binding-controls-2026-08-01';

    /** @return array<string, mixed>|null */
    public static function withDropBlock(mixed $thinking): ?array
    {
        if (!is_array($thinking) || array_is_list($thinking) || array_key_exists('block_binding', $thinking)) {
            return null;
        }

        return $thinking + ['block_binding' => ['prefix_mismatch_behavior' => 'drop_block']];
    }

    public static function isError(RequestException $error): bool
    {
        $body = (string) $error->getResponse()?->getBody();

        return str_contains($error->getMessage() . $body, 'bound to a different conversation');
    }

    public static function betaHeader(mixed $configured, string $required = self::BETA): string
    {
        $betas = [];
        foreach (is_array($configured) ? $configured : [$configured] as $value) {
            if (!is_string($value)) {
                continue;
            }
            foreach (explode(',', $value) as $beta) {
                if (trim($beta) !== '') {
                    $betas[] = trim($beta);
                }
            }
        }
        if (!in_array($required, $betas, true)) {
            $betas[] = $required;
        }

        return implode(',', $betas);
    }
}
