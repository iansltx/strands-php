<?php

declare(strict_types=1);

namespace Strands\Storage\Search;

use Strands\Storage\Storage;
use Strands\Storage\StorageError;
use Strands\Storage\StorageSearchResult;

final class KeywordSearchStrategy implements SearchStrategy
{
    public function index(Storage $storage, string $key, string $data): void
    {
    }

    /** @return list<StorageSearchResult> */
    public function search(Storage $storage, string $query): array
    {
        $queryTokens = self::tokenize($query);
        if ($queryTokens === []) {
            return [];
        }
        $results = [];
        foreach ($storage->list() as $key) {
            try {
                $data = $storage->read($key);
            } catch (StorageError) {
                continue;
            }
            if ($data === null) {
                continue;
            }
            $score = count(array_intersect($queryTokens, self::tokenize($key . ' ' . $data)));
            if ($score > 0) {
                $results[] = new StorageSearchResult($key, $score, $data);
            }
        }
        usort($results, static fn(StorageSearchResult $a, StorageSearchResult $b): int => $b->score <=> $a->score);

        return $results;
    }

    /** @return list<string> */
    public static function tokenize(string $text): array
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        return array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}_]+/u', mb_strtolower($text, 'UTF-8')) ?: [],
            static fn(string $word): bool => $word !== '',
        )));
    }
}
