<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Support\Json;

/** Shared model catalog from the upstream Python and TypeScript SDKs. */
final class ModelMetadata
{
    public const int DEFAULT_CONTEXT_WINDOW_LIMIT = 200_000;

    /** @var array<string, ModelInfo>|null */
    private static ?array $models = null;

    public static function contextWindowLimit(string $modelId): ?int
    {
        return self::lookup($modelId)?->limits->contextWindow;
    }

    public static function lookup(string $modelId): ?ModelInfo
    {
        $models = self::$models ??= self::load();
        $candidate = $modelId;
        while (true) {
            $unversioned = preg_replace('/-(?:v\d+(?::\d+)?|\d+:\d+)$/D', '', $candidate) ?? $candidate;
            $undated = preg_replace('/[-@](?:\d{8}|\d{4}-\d{2}-\d{2})$/D', '', $unversioned) ?? $unversioned;
            $found = $models[$candidate] ?? $models[$unversioned] ?? $models[$undated] ?? null;
            if ($found !== null) {
                return $found;
            }
            $dot = strpos($candidate, '.');
            if ($dot === false) {
                return null;
            }
            $candidate = substr($candidate, $dot + 1);
        }
    }

    /** @return array<string, ModelInfo> */
    private static function load(): array
    {
        $json = file_get_contents(__DIR__ . '/model-info.json');
        if ($json === false) {
            throw new \RuntimeException('The Strands model catalog could not be read.');
        }
        $data = Json::decodeObject($json);
        $entries = $data['models'] ?? null;
        if (!is_array($entries)) {
            throw new \UnexpectedValueException('The Strands model catalog does not contain a models map.');
        }

        $models = [];
        foreach ($entries as $id => $entry) {
            if (is_string($id) && is_array($entry)) {
                $models[$id] = ModelInfo::fromArray($entry);
            }
        }

        return $models;
    }
}
