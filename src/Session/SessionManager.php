<?php

declare(strict_types=1);

namespace Strands\Session;

use Strands\Agent\Snapshot;

interface SessionManager
{
    public function save(string $sessionId, Snapshot $snapshot, ?string $snapshotId = null): string;

    public function load(string $sessionId, string $snapshotId): Snapshot;

    public function loadLatest(string $sessionId): ?Snapshot;

    /** @return list<string> */
    public function list(string $sessionId): array;

    public function delete(string $sessionId): void;
}
