<?php

declare(strict_types=1);

namespace Strands\Storage\Search;

use PDO;
use PDOException;
use PDOStatement;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\NamespacedStorage;
use Strands\Storage\Storage;
use Strands\Storage\StorageSearchResult;

/**
 * A persistent SQLite FTS5 index populated only by index(), never by scanning storage.
 *
 * Uses the canonical host directory, not storage object identity. Native local
 * namespace backends retain relative keys and each directory gets its own index;
 * NamespacedStorage also exposes that directory for direct strategy calls.
 */
final class Bm25SearchStrategy implements SearchStrategy
{
    private const array STOP_WORDS = [
        'a', 'about', 'above', 'after', 'again', 'all', 'although', 'an', 'and', 'any',
        'are', 'as', 'at', 'be', 'because', 'been', 'before', 'being', 'below', 'between',
        'both', 'but', 'by', 'can', 'could', 'dare', 'did', 'do', 'does', 'during',
        'each', 'either', 'every', 'few', 'for', 'from', 'further', 'had', 'has', 'have',
        'he', 'her', 'him', 'his', 'how', 'i', 'if', 'in', 'into', 'is', 'it', 'its',
        'just', 'may', 'me', 'might', 'more', 'most', 'my', 'need', 'neither', 'no',
        'nor', 'not', 'of', 'off', 'on', 'once', 'only', 'or', 'other', 'ought', 'our',
        'out', 'over', 'own', 'same', 'shall', 'she', 'should', 'since', 'so', 'some',
        'such', 'than', 'that', 'the', 'their', 'them', 'then', 'these', 'they', 'this',
        'those', 'though', 'through', 'to', 'too', 'under', 'unless', 'until', 'up',
        'us', 'used', 'very', 'was', 'we', 'were', 'what', 'when', 'where', 'which',
        'while', 'who', 'whom', 'why', 'will', 'with', 'would', 'yet', 'you', 'your',
    ];

    public readonly bool $requiresHostFs;

    private readonly Bm25SearchStrategyConfig $config;

    /** @var array<string, PDO> */
    private array $connections = [];

    public function __construct(?Bm25SearchStrategyConfig $config = null)
    {
        $this->config = $config ?? new Bm25SearchStrategyConfig();
        $this->requiresHostFs = true;
    }

    public function index(Storage $storage, string $key, string $data): void
    {
        if (str_starts_with(basename($key), '.')) {
            return;
        }

        $connection = $this->ensureConnection($storage);
        $content = self::decodeUtf8($data);
        $contentHash = md5($data);
        $hash = self::execute($connection, 'SELECT hash FROM doc_hashes WHERE key = ?', [$key])->fetchColumn();
        if ($hash === $contentHash) {
            return;
        }

        $connection->beginTransaction();
        try {
            self::execute($connection, 'DELETE FROM documents WHERE key = ?', [$key]);
            self::execute($connection, 'INSERT INTO documents (key, content) VALUES (?, ?)', [$key, $content]);
            self::execute(
                $connection,
                'INSERT OR REPLACE INTO doc_hashes (key, hash) VALUES (?, ?)',
                [$key, $contentHash],
            );
            $connection->commit();
        } catch (\Throwable $error) {
            $connection->rollBack();
            throw $error;
        }
    }

    /** @return list<StorageSearchResult> */
    public function search(Storage $storage, string $query): array
    {
        $ftsQuery = self::buildQuery($query);
        if ($ftsQuery === null) {
            return [];
        }

        $statement = self::execute(
            $this->ensureConnection($storage),
            'SELECT key, rank FROM documents WHERE documents MATCH ? ORDER BY rank, rowid',
            [$ftsQuery],
        );
        /** @var list<array{key: string, rank: float}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $results = [];
        foreach ($rows as $row) {
            $rawScore = abs($row['rank']);
            $results[] = new StorageSearchResult($row['key'], $rawScore / (1.0 + $rawScore));
        }

        return $results;
    }

    public function close(): void
    {
        // No statements are cached, so releasing these references closes every PDO connection.
        $this->connections = [];
    }

    public static function buildQuery(string $query): ?string
    {
        $terms = array_values(array_filter(
            KeywordSearchStrategy::tokenize($query),
            static fn(string $term): bool => mb_strlen($term, 'UTF-8') > 1
                && !in_array($term, self::STOP_WORDS, true),
        ));
        if ($terms === []) {
            return null;
        }
        sort($terms, SORT_STRING);

        return implode(' ', array_map(static fn(string $term): string => $term . '*', $terms));
    }

    private function ensureConnection(Storage $storage): PDO
    {
        $storagePath = $storage instanceof LocalFileStorage || $storage instanceof NamespacedStorage
            ? $storage->localDirectory()
            : null;
        if ($storagePath === null) {
            throw new \InvalidArgumentException(
                'Bm25SearchStrategy requires LocalFileStorage or a local namespace with a host filesystem directory; '
                . 'remote, in-memory and sandboxed storage cannot be indexed.',
            );
        }
        if (isset($this->connections[$storagePath])) {
            return $this->connections[$storagePath];
        }

        $dbPath = $this->config->dbPath;
        if ($dbPath !== null && $this->connections !== []) {
            $boundPath = array_key_first($this->connections);
            throw new \InvalidArgumentException(
                "Bm25SearchStrategy dbPath '{$dbPath}' already indexes '{$boundPath}' and cannot also index "
                . "'{$storagePath}'. Omit dbPath to keep one index per directory, or use one strategy per storage.",
            );
        }
        if (!class_exists(PDO::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new \RuntimeException(
                'Bm25SearchStrategy requires the optional ext-pdo_sqlite extension (PDO SQLite driver) with FTS5 support.',
            );
        }
        if (!is_dir($storagePath) && !@mkdir($storagePath, 0700, true) && !is_dir($storagePath)) {
            throw new \RuntimeException("Unable to create BM25 storage directory '{$storagePath}'.");
        }
        $dbPath ??= dirname($storagePath) . '/.__strands_' . basename($storagePath) . '-fts5.sqlite';
        $connection = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        try {
            $connection->exec('CREATE VIRTUAL TABLE IF NOT EXISTS documents USING fts5(key, content)');
        } catch (PDOException $error) {
            if (str_contains($error->getMessage(), 'no such module: fts5')) {
                throw new \RuntimeException('SQLite build lacks FTS5 support.', 0, $error);
            }
            throw $error;
        }
        $connection->exec('CREATE TABLE IF NOT EXISTS doc_hashes (key TEXT PRIMARY KEY, hash TEXT NOT NULL)');

        return $this->connections[$storagePath] = $connection;
    }

    /** @param list<string> $parameters */
    private static function execute(PDO $connection, string $sql, array $parameters): PDOStatement
    {
        $statement = $connection->prepare($sql);
        if ($statement === false) {
            throw new \RuntimeException('Unable to prepare BM25 index query.');
        }
        $statement->execute($parameters);

        return $statement;
    }

    private static function decodeUtf8(string $data): string
    {
        $substitute = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return mb_convert_encoding($data, 'UTF-8', 'UTF-8');
        } finally {
            mb_substitute_character($substitute);
        }
    }
}
