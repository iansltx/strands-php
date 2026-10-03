<?php

declare(strict_types=1);

namespace Strands\Storage;

interface Storage
{
    public function write(string $key, string $data): void;

    public function read(string $key): ?string;

    public function delete(string $key): void;

    /** @return list<string> */
    public function list(string $query = ''): array;

    /** @return list<StorageSearchResult> */
    public function search(string $query): array;

    public function namespace(string $prefix): Storage;

    public function isEphemeral(): bool;
}
