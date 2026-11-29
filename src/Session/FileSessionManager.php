<?php

declare(strict_types=1);

namespace Strands\Session;

use Strands\Agent\Snapshot;
use Strands\Support\Identifier;
use Strands\Support\Json;

final readonly class FileSessionManager implements
    SessionManager,
    SessionRepository
{
    private RepositorySessionManager $manager;

    private string $baseDirectory;

    public function __construct(
        string $baseDirectory,
        ?callable $snapshotIdGenerator = null,
    ) {
        if (is_link($baseDirectory)) {
            throw new \RuntimeException(
                sprintf(
                    'Session directory "%s" must not be a symlink.',
                    $baseDirectory,
                ),
            );
        }
        if (
            !is_dir($baseDirectory) &&
            !mkdir($baseDirectory, 0700, true) &&
            !is_dir($baseDirectory)
        ) {
            throw new \RuntimeException(
                sprintf(
                    'Unable to create session directory "%s".',
                    $baseDirectory,
                ),
            );
        }

        $canonical = realpath($baseDirectory);
        if ($canonical === false) {
            throw new \RuntimeException(
                sprintf(
                    'Unable to resolve session directory "%s".',
                    $baseDirectory,
                ),
            );
        }
        $this->baseDirectory = $canonical;
        if (DIRECTORY_SEPARATOR === '/') {
            $permissions = fileperms($canonical);
            if ($permissions !== false && ($permissions & 0o077) !== 0) {
                trigger_error(sprintf(
                    'Session storage directory "%s" is accessible by group or others (mode %04o). Use chmod 700 to restrict access.',
                    $canonical,
                    $permissions & 0o777,
                ), E_USER_WARNING);
            }
        }

        $this->manager = new RepositorySessionManager(
            $this,
            $snapshotIdGenerator,
        );
    }

    public function save(
        string $sessionId,
        Snapshot $snapshot,
        ?string $snapshotId = null,
    ): string {
        return $this->manager->save($sessionId, $snapshot, $snapshotId);
    }

    public function load(string $sessionId, string $snapshotId): Snapshot
    {
        return $this->manager->load($sessionId, $snapshotId);
    }

    public function loadLatest(string $sessionId): ?Snapshot
    {
        return $this->manager->loadLatest($sessionId);
    }

    /** @return list<string> */
    public function list(string $sessionId): array
    {
        return $this->manager->list($sessionId);
    }

    public function delete(string $sessionId): void
    {
        $this->manager->delete($sessionId);
    }

    public function createSession(Session $session): Session
    {
        $directory = $this->storedSessionDirectory($session->sessionId);
        $this->containedPath($directory . "/session.json");
        if (is_dir($directory)) {
            throw new \RuntimeException(
                sprintf('Session "%s" already exists.', $session->sessionId),
            );
        }

        $this->ensureDirectory($directory . "/agents");
        $this->ensureDirectory($directory . "/multi_agents");
        $this->writeJsonFile(
            $directory . "/session.json",
            $session->toDict(),
            sprintf('Unable to create session "%s".', $session->sessionId),
        );

        return $session;
    }

    public function readSession(string $sessionId): ?Session
    {
        $path = $this->storedSessionDirectory($sessionId) . "/session.json";
        if (!is_file($path)) {
            return null;
        }

        return Session::fromDict($this->readJsonFile($path));
    }

    public function createAgent(
        string $sessionId,
        SessionAgent $sessionAgent,
    ): void {
        $directory = $this->storedAgentDirectory(
            $sessionId,
            $sessionAgent->agentId,
        );
        $this->ensureDirectory($directory . "/messages");
        $this->writeJsonFile(
            $directory . "/agent.json",
            $sessionAgent->toDict(),
            sprintf(
                'Unable to create agent "%s" in session "%s".',
                $sessionAgent->agentId,
                $sessionId,
            ),
        );
    }

    public function readAgent(string $sessionId, string $agentId): ?SessionAgent
    {
        $path =
            $this->storedAgentDirectory($sessionId, $agentId) . "/agent.json";
        if (!is_file($path)) {
            return null;
        }

        return SessionAgent::fromDict($this->readJsonFile($path));
    }

    public function updateAgent(
        string $sessionId,
        SessionAgent $sessionAgent,
    ): void {
        $previous = $this->readAgent($sessionId, $sessionAgent->agentId);
        if (!$previous instanceof SessionAgent) {
            throw new \RuntimeException(
                sprintf(
                    'Agent "%s" does not exist in session "%s".',
                    $sessionAgent->agentId,
                    $sessionId,
                ),
            );
        }

        $path =
            $this->storedAgentDirectory($sessionId, $sessionAgent->agentId) .
            "/agent.json";
        $this->writeJsonFile(
            $path,
            $sessionAgent->withCreatedAt($previous->createdAt)->toDict(),
            sprintf(
                'Unable to update agent "%s" in session "%s".',
                $sessionAgent->agentId,
                $sessionId,
            ),
        );
    }

    public function createMessage(
        string $sessionId,
        string $agentId,
        SessionMessage $sessionMessage,
    ): void {
        $this->writeJsonFile(
            $this->storedMessagePath(
                $sessionId,
                $agentId,
                $sessionMessage->messageId,
            ),
            $sessionMessage->toDict(),
            sprintf(
                'Unable to create message "%d" for agent "%s".',
                $sessionMessage->messageId,
                $agentId,
            ),
        );
    }

    public function readMessage(
        string $sessionId,
        string $agentId,
        int $messageId,
    ): ?SessionMessage {
        $path = $this->storedMessagePath($sessionId, $agentId, $messageId);
        if (!is_file($path)) {
            return null;
        }

        return SessionMessage::fromDict($this->readJsonFile($path));
    }

    public function updateMessage(
        string $sessionId,
        string $agentId,
        SessionMessage $sessionMessage,
    ): void {
        $previous = $this->readMessage(
            $sessionId,
            $agentId,
            $sessionMessage->messageId,
        );
        if (!$previous instanceof SessionMessage) {
            throw new \RuntimeException(
                sprintf(
                    'Message "%d" does not exist for agent "%s" in session "%s".',
                    $sessionMessage->messageId,
                    $agentId,
                    $sessionId,
                ),
            );
        }

        $this->writeJsonFile(
            $this->storedMessagePath(
                $sessionId,
                $agentId,
                $sessionMessage->messageId,
            ),
            $sessionMessage->withCreatedAt($previous->createdAt)->toDict(),
            sprintf(
                'Unable to update message "%d" for agent "%s".',
                $sessionMessage->messageId,
                $agentId,
            ),
        );
    }

    /** @return list<SessionMessage> */
    public function listMessages(
        string $sessionId,
        string $agentId,
        ?int $limit = null,
        int $offset = 0,
    ): array {
        if ($limit !== null && $limit <= 0) {
            return [];
        }

        $directory =
            $this->storedAgentDirectory($sessionId, $agentId) . "/messages";
        $this->containedPath($directory);
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if (preg_match('/^message_(\d+)\.json$/', $entry, $matches) !== 1) {
                continue;
            }

            $files[(int) $matches[1]] = $entry;
        }

        ksort($files, SORT_NUMERIC);
        $paged = array_slice(array_values($files), max(0, $offset), $limit);
        $messages = [];
        foreach ($paged as $entry) {
            $messages[] = SessionMessage::fromDict(
                $this->readJsonFile($directory . "/" . $entry),
            );
        }

        return $messages;
    }

    public function redactMessage(
        string $sessionId,
        string $agentId,
        int $messageId,
        \Strands\Messages\Message $redactMessage,
    ): void {
        $message = $this->readMessage($sessionId, $agentId, $messageId);
        if (!$message instanceof SessionMessage) {
            throw new \RuntimeException(
                sprintf('Message "%d" does not exist.', $messageId),
            );
        }

        $this->updateMessage(
            $sessionId,
            $agentId,
            $message->withRedaction($redactMessage),
        );
    }

    public function createMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void {
        $multiAgentId = $this->multiAgentId($multiAgent);
        $directory = $this->storedMultiAgentDirectory(
            $sessionId,
            $multiAgentId,
        );
        $this->ensureDirectory($directory);
        $this->writeJsonFile(
            $directory . "/multi_agent.json",
            $this->serializeMultiAgent($multiAgent),
            sprintf(
                'Unable to create multi-agent "%s" in session "%s".',
                $multiAgentId,
                $sessionId,
            ),
        );
    }

    /** @return array<string, mixed>|null */
    public function readMultiAgent(
        string $sessionId,
        string $multiAgentId,
    ): ?array {
        $path =
            $this->storedMultiAgentDirectory($sessionId, $multiAgentId) .
            "/multi_agent.json";
        if (!is_file($path)) {
            return null;
        }

        return $this->readJsonFile($path);
    }

    public function updateMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void {
        $multiAgentId = $this->multiAgentId($multiAgent);
        if ($this->readMultiAgent($sessionId, $multiAgentId) === null) {
            throw new \RuntimeException(
                sprintf(
                    'Multi-agent "%s" does not exist in session "%s".',
                    $multiAgentId,
                    $sessionId,
                ),
            );
        }

        $this->writeJsonFile(
            $this->storedMultiAgentDirectory($sessionId, $multiAgentId) .
                "/multi_agent.json",
            $this->serializeMultiAgent($multiAgent),
            sprintf(
                'Unable to update multi-agent "%s" in session "%s".',
                $multiAgentId,
                $sessionId,
            ),
        );
    }

    public function saveSnapshot(
        string $sessionId,
        string $snapshotId,
        Snapshot $snapshot,
    ): void {
        $this->writeJsonFile(
            $this->snapshotPath($sessionId, $snapshotId),
            $snapshot->toArray(),
            sprintf('Unable to save snapshot "%s" for session "%s".', $snapshotId, $sessionId),
        );
    }

    public function loadSnapshot(
        string $sessionId,
        string $snapshotId,
    ): ?Snapshot {
        $path = $this->snapshotPath($sessionId, $snapshotId);
        $this->containedPath($path);
        if (!is_file($path)) {
            return null;
        }

        return Snapshot::fromArray($this->readJsonFile($path));
    }

    /** @return list<string> */
    public function listSnapshotIds(string $sessionId): array
    {
        $directory = $this->sessionDirectory($sessionId);
        $this->containedPath($directory);
        if (!is_dir($directory)) {
            return [];
        }

        $snapshots = [];
        foreach (scandir($directory, SCANDIR_SORT_DESCENDING) ?: [] as $entry) {
            if (!str_ends_with($entry, ".json")) {
                continue;
            }

            $snapshots[] = substr($entry, 0, -5);
        }

        return $snapshots;
    }

    public function saveScopedSnapshot(
        SnapshotLocation $location,
        string $snapshotId,
        Snapshot $snapshot,
        bool $isLatest = false,
    ): void {
        $path = $isLatest
            ? $this->scopedLatestSnapshotPath($location)
            : $this->scopedHistorySnapshotPath($location, $snapshotId);
        $this->writeJsonFile(
            $path,
            $snapshot->toStorageArray(),
            sprintf(
                'Unable to save scoped snapshot "%s" for session "%s".',
                $snapshotId,
                $location->sessionId,
            ),
        );
    }

    public function loadScopedSnapshot(
        SnapshotLocation $location,
        ?string $snapshotId = null,
    ): ?Snapshot {
        $path =
            $snapshotId === null
                ? $this->scopedLatestSnapshotPath($location)
                : $this->scopedHistorySnapshotPath($location, $snapshotId);
        if (!is_file($path)) {
            return null;
        }

        return Snapshot::fromArray($this->readJsonFile($path));
    }

    /** @return list<string> */
    public function listScopedSnapshotIds(
        SnapshotLocation $location,
        ?int $limit = null,
        ?string $startAfter = null,
    ): array {
        if ($limit !== null && $limit <= 0) {
            return [];
        }

        $directory =
            $this->scopedSnapshotDirectory($location) . "/immutable_history";
        $this->containedPath($directory);
        if (!is_dir($directory)) {
            return [];
        }

        $ids = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if (preg_match('/^snapshot_(.+)\.json$/', $entry, $matches) !== 1) {
                continue;
            }

            $ids[] = $matches[1];
        }

        sort($ids, SORT_STRING);
        if ($startAfter !== null) {
            $ids = array_values(
                array_filter(
                    $ids,
                    static fn(string $id): bool => $id > $startAfter,
                ),
            );
        }

        if ($limit !== null) {
            $ids = array_slice($ids, 0, $limit);
        }

        return $ids;
    }

    public function loadManifest(SnapshotLocation $location): SnapshotManifest
    {
        $path = $this->scopedSnapshotDirectory($location) . "/manifest.json";
        if (!is_file($path)) {
            return SnapshotManifest::default();
        }

        return SnapshotManifest::fromArray($this->readJsonFile($path));
    }

    public function saveManifest(
        SnapshotLocation $location,
        SnapshotManifest $manifest,
    ): void {
        $this->writeJsonFile(
            $this->scopedSnapshotDirectory($location) . "/manifest.json",
            $manifest->toArray(),
            sprintf(
                'Unable to save snapshot manifest for session "%s".',
                $location->sessionId,
            ),
        );
    }

    public function deleteSession(string $sessionId): void
    {
        $directories = [
            $this->sessionDirectory($sessionId),
            $this->storedSessionDirectory($sessionId),
        ];

        foreach (array_unique($directories) as $directory) {
            $this->containedPath($directory);
            if (!is_dir($directory)) {
                continue;
            }

            $this->deleteDirectoryContents($directory);

            if (!rmdir($directory)) {
                throw new \RuntimeException(
                    sprintf(
                        'Unable to delete session directory "%s".',
                        $directory,
                    ),
                );
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function writeJsonFile(
        string $path,
        array $data,
        string $errorMessage,
    ): void {
        $this->containedPath($path);
        $this->ensureDirectory(dirname($path));
        $json = Json::encode($data);
        $temporaryPath = dirname($path) . '/.strands-' . bin2hex(random_bytes(16)) . '.tmp';
        $file = @fopen($temporaryPath, 'xb');
        if ($file === false) {
            throw new \RuntimeException($errorMessage);
        }
        $installed = false;
        try {
            if (DIRECTORY_SEPARATOR === '/' && !@chmod($temporaryPath, 0600)) {
                throw new \RuntimeException($errorMessage);
            }
            if (@fwrite($file, $json) !== strlen($json) || !@fflush($file)) {
                throw new \RuntimeException($errorMessage);
            }
            fclose($file);
            $this->containedPath($path);
            $installed = @rename($temporaryPath, $path);
            if (!$installed) {
                throw new \RuntimeException($errorMessage);
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (!$installed) {
                @unlink($temporaryPath);
            }
        }
    }

    /** @return array<string, mixed> */
    private function readJsonFile(string $path): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->containedPath($path);
            $expected = @lstat($path);
            if ($expected === false || ($expected['mode'] & 0o170000) !== 0o100000) {
                break;
            }
            $file = @fopen($path, 'rb');
            if ($file === false) {
                continue;
            }
            try {
                // Confirm the open handle before reading any bytes. Another writer may have replaced the file.
                $opened = fstat($file);
                $this->containedPath($path);
                if (
                    $opened === false || ($opened['mode'] & 0o170000) !== 0o100000
                    || $opened['dev'] !== $expected['dev'] || $opened['ino'] !== $expected['ino']
                ) {
                    continue;
                }
                $contents = stream_get_contents($file);
                if ($contents !== false) {
                    return SessionCodec::decodeSavedJson($contents);
                }
            } finally {
                fclose($file);
            }
        }

        throw new \RuntimeException(sprintf('Unable to read JSON file "%s".', $path));
    }

    private function ensureDirectory(string $directory): void
    {
        $this->containedPath($directory);
        if (
            !is_dir($directory) &&
            !mkdir($directory, 0700, true) &&
            !is_dir($directory)
        ) {
            throw new \RuntimeException(
                sprintf('Unable to create directory "%s".', $directory),
            );
        }
    }

    private function deleteDirectoryContents(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === "." || $entry === "..") {
                continue;
            }

            $path = $directory . "/" . $entry;
            if (is_link($path)) {
                if (!unlink($path)) {
                    throw new \RuntimeException(
                        sprintf('Unable to delete symlink "%s".', $path),
                    );
                }

                continue;
            }

            if (is_dir($path)) {
                $this->deleteDirectoryContents($path);
                if (!rmdir($path)) {
                    throw new \RuntimeException(
                        sprintf('Unable to delete directory "%s".', $path),
                    );
                }

                continue;
            }

            if (!unlink($path)) {
                throw new \RuntimeException(
                    sprintf('Unable to delete snapshot file "%s".', $path),
                );
            }
        }
    }

    private function containedPath(string $path): void
    {
        $this->assertBaseDirectory();
        $root = $this->baseDirectory;
        if ($path !== $root && !str_starts_with($path, $root . "/")) {
            throw new \RuntimeException(
                sprintf(
                    'Session path "%s" must stay inside "%s".',
                    $path,
                    $root,
                ),
            );
        }

        $resolved = $root;
        foreach (
            explode("/", substr($path, strlen($root) + 1)) as $component
        ) {
            if ($component === "" || $component === ".") {
                continue;
            }

            if ($component === "..") {
                throw new \RuntimeException(
                    sprintf(
                        'Session path "%s" must not traverse outside "%s".',
                        $path,
                        $root,
                    ),
                );
            }

            $resolved .= "/" . $component;
            clearstatcache(true, $resolved);
            if (is_link($resolved)) {
                throw new \RuntimeException(
                    sprintf(
                        "Refusing to follow symlink at \"%s\". This may indicate a symlink attack or session tampering.",
                        $resolved,
                    ),
                );
            }
        }
    }

    private function assertBaseDirectory(): void
    {
        clearstatcache(true, $this->baseDirectory);
        if (is_link($this->baseDirectory)) {
            throw new \RuntimeException(
                sprintf(
                    "Session directory \"%s\" must not be replaced by a symlink.",
                    $this->baseDirectory,
                ),
            );
        }
    }

    private function sessionDirectory(string $sessionId): string
    {
        return
            $this->baseDirectory .
            "/" .
            rawurlencode(Identifier::validate($sessionId));
    }

    private function storedSessionDirectory(string $sessionId): string
    {
        return
            $this->baseDirectory .
            "/session_" .
            rawurlencode(Identifier::validate($sessionId));
    }

    private function storedAgentDirectory(
        string $sessionId,
        string $agentId,
    ): string {
        return
            $this->storedSessionDirectory($sessionId) .
            "/agents/agent_" .
            rawurlencode(Identifier::validate($agentId));
    }

    private function storedMessagePath(
        string $sessionId,
        string $agentId,
        int $messageId,
    ): string {
        if ($messageId < 0) {
            throw new \InvalidArgumentException(
                "Session message id must not be negative.",
            );
        }

        return
            $this->storedAgentDirectory($sessionId, $agentId) .
            "/messages/message_" .
            $messageId .
            ".json";
    }

    private function storedMultiAgentDirectory(
        string $sessionId,
        string $multiAgentId,
    ): string {
        return
            $this->storedSessionDirectory($sessionId) .
            "/multi_agents/multi_agent_" .
            rawurlencode(Identifier::validate($multiAgentId));
    }

    private function snapshotPath(
        string $sessionId,
        string $snapshotId,
    ): string {
        return
            $this->sessionDirectory($sessionId) .
            "/" .
            Identifier::validate($snapshotId) .
            ".json";
    }

    private function scopedSnapshotDirectory(SnapshotLocation $location): string
    {
        return
            $this->sessionDirectory($location->sessionId) .
            "/scopes/" .
            rawurlencode($location->scope->value) .
            "/" .
            rawurlencode(Identifier::validate($location->scopeId)) .
            "/snapshots";
    }

    private function scopedLatestSnapshotPath(
        SnapshotLocation $location,
    ): string {
        return $this->scopedSnapshotDirectory($location) .
            "/snapshot_latest.json";
    }

    private function scopedHistorySnapshotPath(
        SnapshotLocation $location,
        string $snapshotId,
    ): string {
        return
            $this->scopedSnapshotDirectory($location) .
            "/immutable_history/snapshot_" .
            rawurlencode(Identifier::validate($snapshotId)) .
            ".json";
    }

    private function multiAgentId(object $multiAgent): string
    {
        if (method_exists($multiAgent, "id")) {
            $id = $multiAgent->id();
            if (is_string($id) && $id !== "") {
                return $id;
            }
        }

        if (isset($multiAgent->id) && is_string($multiAgent->id)) {
            return $multiAgent->id;
        }

        throw new \InvalidArgumentException(
            "Multi-agent object must expose a non-empty id.",
        );
    }

    /** @return array<string, mixed> */
    private function serializeMultiAgent(object $multiAgent): array
    {
        if (method_exists($multiAgent, "serializeState")) {
            $state = $multiAgent->serializeState();
            if (is_array($state)) {
                /** @var array<string, mixed> $state */
                return $state;
            }
        }

        if (isset($multiAgent->state) && is_array($multiAgent->state)) {
            /** @var array<string, mixed> $state */
            $state = $multiAgent->state;
            return $state;
        }

        throw new \InvalidArgumentException(
            "Multi-agent object must expose serializeState().",
        );
    }
}
