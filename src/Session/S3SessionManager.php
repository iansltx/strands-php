<?php

declare(strict_types=1);

namespace Strands\Session;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Strands\Agent\Snapshot;
use Strands\Exceptions\ConfigurationException;
use Strands\Support\Json;

final readonly class S3SessionManager implements
    SessionManager,
    SessionRepository
{
    private RepositorySessionManager $manager;
    private ClientInterface $client;
    private string $region;
    private string $accessKeyId;
    private string $secretAccessKey;
    private ?string $sessionToken;
    private string $endpoint;

    /** @var Closure(): \DateTimeInterface */
    private Closure $clock;

    public function __construct(
        private string $bucket,
        private string $prefix = "",
        ?string $region = null,
        ?string $accessKeyId = null,
        ?string $secretAccessKey = null,
        ?string $sessionToken = null,
        ?ClientInterface $client = null,
        ?string $endpoint = null,
        ?callable $snapshotIdGenerator = null,
        ?callable $clock = null,
    ) {
        $this->region = $region ?? ($this->env("AWS_REGION") ?? "us-east-1");
        $this->accessKeyId =
            $accessKeyId ?? ($this->env("AWS_ACCESS_KEY_ID") ?? "");
        $this->secretAccessKey =
            $secretAccessKey ?? ($this->env("AWS_SECRET_ACCESS_KEY") ?? "");
        $this->sessionToken = $sessionToken ?? $this->env("AWS_SESSION_TOKEN");
        if ($this->accessKeyId === "" || $this->secretAccessKey === "") {
            throw new ConfigurationException(
                "AWS credentials must be provided or set in AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY.",
            );
        }

        $this->endpoint = rtrim(
            $endpoint ?? "https://s3." . $this->region . ".amazonaws.com",
            "/",
        );
        $this->client = $client ?? new Client(["base_uri" => $this->endpoint]);
        $this->manager = new RepositorySessionManager(
            $this,
            $snapshotIdGenerator,
        );
        $this->clock =
            $clock instanceof Closure
                ? $clock
                : Closure::fromCallable(
                    $clock ??
                        static fn(): \DateTimeImmutable => new \DateTimeImmutable(
                            "now",
                            new \DateTimeZone("UTC"),
                        ),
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
        if ($this->readSession($session->sessionId) instanceof Session) {
            throw new \RuntimeException(
                sprintf('Session "%s" already exists.', $session->sessionId),
            );
        }

        $this->putJson(
            $this->storedSessionKey($session->sessionId, "session.json"),
            $session->toDict(),
            sprintf(
                'Unable to create session "%s" in S3.',
                $session->sessionId,
            ),
        );

        return $session;
    }

    public function readSession(string $sessionId): ?Session
    {
        $data = $this->getJson(
            $this->storedSessionKey($sessionId, "session.json"),
        );

        return $data === null ? null : Session::fromDict($data);
    }

    public function createAgent(
        string $sessionId,
        SessionAgent $sessionAgent,
    ): void {
        $this->putJson(
            $this->storedAgentKey(
                $sessionId,
                $sessionAgent->agentId,
                "agent.json",
            ),
            $sessionAgent->toDict(),
            sprintf(
                'Unable to create agent "%s" in session "%s" in S3.',
                $sessionAgent->agentId,
                $sessionId,
            ),
        );
    }

    public function readAgent(string $sessionId, string $agentId): ?SessionAgent
    {
        $data = $this->getJson(
            $this->storedAgentKey($sessionId, $agentId, "agent.json"),
        );

        return $data === null ? null : SessionAgent::fromDict($data);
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

        $this->putJson(
            $this->storedAgentKey(
                $sessionId,
                $sessionAgent->agentId,
                "agent.json",
            ),
            $sessionAgent->withCreatedAt($previous->createdAt)->toDict(),
            sprintf(
                'Unable to update agent "%s" in session "%s" in S3.',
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
        $this->putJson(
            $this->storedMessageKey(
                $sessionId,
                $agentId,
                $sessionMessage->messageId,
            ),
            $sessionMessage->toDict(),
            sprintf(
                'Unable to create message "%d" for agent "%s" in S3.',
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
        $data = $this->getJson(
            $this->storedMessageKey($sessionId, $agentId, $messageId),
        );

        return $data === null ? null : SessionMessage::fromDict($data);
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

        $this->putJson(
            $this->storedMessageKey(
                $sessionId,
                $agentId,
                $sessionMessage->messageId,
            ),
            $sessionMessage->withCreatedAt($previous->createdAt)->toDict(),
            sprintf(
                'Unable to update message "%d" for agent "%s" in S3.',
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

        $keys = $this->listObjectKeys(
            $this->storedAgentPrefix($sessionId, $agentId) . "messages/",
        );
        $messageKeys = [];
        foreach ($keys as $key) {
            if (preg_match('/message_(\d+)\.json$/', $key, $matches) !== 1) {
                continue;
            }

            $messageKeys[(int) $matches[1]] = $key;
        }

        ksort($messageKeys, SORT_NUMERIC);
        $paged = array_slice(
            array_values($messageKeys),
            max(0, $offset),
            $limit,
        );
        $messages = [];
        foreach ($paged as $key) {
            $data = $this->getJson($key);
            if ($data !== null) {
                $messages[] = SessionMessage::fromDict($data);
            }
        }

        return $messages;
    }

    public function createMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void {
        $id = $this->multiAgentId($multiAgent);
        $this->putJson(
            $this->storedMultiAgentKey($sessionId, $id),
            $this->serializeMultiAgent($multiAgent),
            sprintf(
                'Unable to create multi-agent "%s" in session "%s" in S3.',
                $id,
                $sessionId,
            ),
        );
    }

    /** @return array<string, mixed>|null */
    public function readMultiAgent(
        string $sessionId,
        string $multiAgentId,
    ): ?array {
        return $this->getJson(
            $this->storedMultiAgentKey($sessionId, $multiAgentId),
        );
    }

    public function updateMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void {
        $id = $this->multiAgentId($multiAgent);
        if ($this->readMultiAgent($sessionId, $id) === null) {
            throw new \RuntimeException(
                sprintf(
                    'Multi-agent "%s" does not exist in session "%s".',
                    $id,
                    $sessionId,
                ),
            );
        }

        $this->putJson(
            $this->storedMultiAgentKey($sessionId, $id),
            $this->serializeMultiAgent($multiAgent),
            sprintf(
                'Unable to update multi-agent "%s" in session "%s" in S3.',
                $id,
                $sessionId,
            ),
        );
    }

    public function saveSnapshot(
        string $sessionId,
        string $snapshotId,
        Snapshot $snapshot,
    ): void {
        $response = $this->request(
            "PUT",
            $this->objectPath($this->snapshotKey($sessionId, $snapshotId)),
            body: Json::encode($snapshot->toArray()),
            headers: ["content-type" => "application/json"],
        );
        $this->assertSuccessful(
            $response,
            sprintf(
                'Unable to save snapshot "%s" for session "%s" to S3.',
                $snapshotId,
                $sessionId,
            ),
        );
    }

    public function loadSnapshot(
        string $sessionId,
        string $snapshotId,
    ): ?Snapshot {
        $response = $this->request(
            "GET",
            $this->objectPath($this->snapshotKey($sessionId, $snapshotId)),
        );
        if ($response->getStatusCode() === 404) {
            return null;
        }

        $this->assertSuccessful(
            $response,
            sprintf(
                'Unable to load snapshot "%s" for session "%s" from S3.',
                $snapshotId,
                $sessionId,
            ),
        );

        return Snapshot::fromArray(
            Json::decodeObject((string) $response->getBody()),
        );
    }

    /** @return list<string> */
    public function listSnapshotIds(string $sessionId): array
    {
        $response = $this->request(
            "GET",
            $this->bucketPath(),
            query: [
                "list-type" => "2",
                "prefix" => $this->sessionPrefix($sessionId),
            ],
        );
        $this->assertSuccessful(
            $response,
            sprintf(
                'Unable to list snapshots for session "%s" from S3.',
                $sessionId,
            ),
        );

        return $this->parseSnapshotIds(
            (string) $response->getBody(),
            $sessionId,
        );
    }

    public function saveScopedSnapshot(
        SnapshotLocation $location,
        string $snapshotId,
        Snapshot $snapshot,
        bool $isLatest = false,
    ): void {
        $key = $isLatest
            ? $this->scopedLatestSnapshotKey($location)
            : $this->scopedHistorySnapshotKey($location, $snapshotId);
        $this->putJson(
            $key,
            $snapshot->toStorageArray(),
            sprintf(
                'Unable to save scoped snapshot "%s" for session "%s" to S3.',
                $snapshotId,
                $location->sessionId,
            ),
        );
    }

    public function loadScopedSnapshot(
        SnapshotLocation $location,
        ?string $snapshotId = null,
    ): ?Snapshot {
        $key =
            $snapshotId === null
                ? $this->scopedLatestSnapshotKey($location)
                : $this->scopedHistorySnapshotKey($location, $snapshotId);
        $data = $this->getJson($key);

        return $data === null ? null : Snapshot::fromArray($data);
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

        $prefix = $this->scopedSnapshotPrefix($location) . "immutable_history/";
        $ids = [];
        foreach ($this->listObjectKeys($prefix) as $key) {
            if (
                preg_match(
                    '/snapshot_(.+)\.json$/',
                    basename($key),
                    $matches,
                ) !== 1
            ) {
                continue;
            }

            $ids[] = rawurldecode($matches[1]);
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
        $data = $this->getJson($this->scopedManifestKey($location));

        return $data === null
            ? SnapshotManifest::default()
            : SnapshotManifest::fromArray($data);
    }

    public function saveManifest(
        SnapshotLocation $location,
        SnapshotManifest $manifest,
    ): void {
        $this->putJson(
            $this->scopedManifestKey($location),
            $manifest->toArray(),
            sprintf(
                'Unable to save snapshot manifest for session "%s" to S3.',
                $location->sessionId,
            ),
        );
    }

    public function deleteSession(string $sessionId): void
    {
        foreach ($this->listSnapshotIds($sessionId) as $snapshotId) {
            $response = $this->request(
                "DELETE",
                $this->objectPath($this->snapshotKey($sessionId, $snapshotId)),
            );
            $statusCode = $response->getStatusCode();
            if ($statusCode === 404) {
                continue;
            }

            $this->assertSuccessful(
                $response,
                sprintf(
                    'Unable to delete snapshot "%s" for session "%s" from S3.',
                    $snapshotId,
                    $sessionId,
                ),
            );
        }
    }

    /** @param array<string, mixed> $data */
    private function putJson(
        string $key,
        array $data,
        string $errorMessage,
    ): void {
        $response = $this->request(
            "PUT",
            $this->objectPath($key),
            body: Json::encode($data),
            headers: ["content-type" => "application/json"],
        );
        $this->assertSuccessful($response, $errorMessage);
    }

    /** @return array<string, mixed>|null */
    private function getJson(string $key): ?array
    {
        $response = $this->request("GET", $this->objectPath($key));
        if ($response->getStatusCode() === 404) {
            return null;
        }

        $this->assertSuccessful(
            $response,
            sprintf('Unable to read JSON object "%s" from S3.', $key),
        );

        return Json::decodeObject((string) $response->getBody());
    }

    /** @return list<string> */
    private function listObjectKeys(string $prefix): array
    {
        $response = $this->request(
            "GET",
            $this->bucketPath(),
            query: [
                "list-type" => "2",
                "prefix" => $prefix,
            ],
        );
        $this->assertSuccessful(
            $response,
            sprintf('Unable to list S3 objects with prefix "%s".', $prefix),
        );

        return $this->parseObjectKeys((string) $response->getBody());
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function request(
        string $method,
        string $path,
        array $query = [],
        ?string $body = null,
        array $headers = [],
    ): ResponseInterface {
        $payload = $body ?? "";

        return $this->client->request($method, $path, [
            "headers" => $this->signedHeaders(
                $method,
                $path,
                $query,
                $payload,
                $headers,
            ),
            "query" => $query,
            "body" => $body,
            "http_errors" => false,
        ]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function signedHeaders(
        string $method,
        string $path,
        array $query,
        string $payload,
        array $headers,
    ): array {
        $timestamp = $this->currentTimestamp();
        $date = substr($timestamp, 0, 8);
        $payloadHash = hash("sha256", $payload);
        $canonicalHeaders = array_change_key_case($headers, CASE_LOWER) + [
            "host" => $this->hostHeader(),
            "x-amz-content-sha256" => $payloadHash,
            "x-amz-date" => $timestamp,
        ];
        if ($this->sessionToken !== null && $this->sessionToken !== "") {
            $canonicalHeaders["x-amz-security-token"] = $this->sessionToken;
        }

        ksort($canonicalHeaders);
        $canonicalHeaderLines = "";
        foreach ($canonicalHeaders as $name => $value) {
            $canonicalHeaderLines .= $name . ":" . trim($value) . "\n";
        }

        $signedHeaders = implode(";", array_keys($canonicalHeaders));
        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $path,
            $this->canonicalQuery($query),
            $canonicalHeaderLines,
            $signedHeaders,
            $payloadHash,
        ]);
        $credentialScope = $date . "/" . $this->region . "/s3/aws4_request";
        $stringToSign = implode("\n", [
            "AWS4-HMAC-SHA256",
            $timestamp,
            $credentialScope,
            hash("sha256", $canonicalRequest),
        ]);
        $canonicalHeaders["authorization"] = sprintf(
            "AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s",
            $this->accessKeyId,
            $credentialScope,
            $signedHeaders,
            hash_hmac("sha256", $stringToSign, $this->signingKey($date)),
        );

        return $canonicalHeaders;
    }

    /** @param array<string, string> $query */
    private function canonicalQuery(array $query): string
    {
        if ($query === []) {
            return "";
        }

        ksort($query);
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode($name) . "=" . rawurlencode($value);
        }

        return implode("&", $pairs);
    }

    private function signingKey(string $date): string
    {
        $dateKey = hash_hmac(
            "sha256",
            $date,
            "AWS4" . $this->secretAccessKey,
            true,
        );
        $dateRegionKey = hash_hmac("sha256", $this->region, $dateKey, true);
        $dateRegionServiceKey = hash_hmac("sha256", "s3", $dateRegionKey, true);

        return hash_hmac("sha256", "aws4_request", $dateRegionServiceKey, true);
    }

    private function currentTimestamp(): string
    {
        $now = ($this->clock)();
        if (!$now instanceof \DateTimeInterface) {
            throw new \RuntimeException(
                "S3 session clock must return an instance of DateTimeInterface.",
            );
        }

        return \DateTimeImmutable::createFromInterface($now)
            ->setTimezone(new \DateTimeZone("UTC"))
            ->format("Ymd\\THis\\Z");
    }

    /** @return list<string> */
    private function parseSnapshotIds(string $xml, string $sessionId): array
    {
        $previousUseInternalErrors = libxml_use_internal_errors(true);
        $document = simplexml_load_string(
            $xml,
            \SimpleXMLElement::class,
            LIBXML_NONET,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseInternalErrors);

        if (!$document instanceof \SimpleXMLElement) {
            throw new \RuntimeException(
                sprintf(
                    'Unable to parse S3 snapshot listing for session "%s".',
                    $sessionId,
                ),
            );
        }

        $snapshotIds = [];
        $sessionPrefix = $this->sessionPrefix($sessionId);
        foreach ($document->Contents as $content) {
            $key = trim((string) ($content->Key ?? ""));
            if (
                $key === "" ||
                !str_starts_with($key, $sessionPrefix) ||
                !str_ends_with($key, ".json")
            ) {
                continue;
            }

            $relative = substr($key, strlen($sessionPrefix));
            if (str_contains($relative, "/")) {
                continue;
            }

            $snapshotIds[] = rawurldecode(substr(basename($key), 0, -5));
        }

        rsort($snapshotIds, SORT_STRING);

        return array_values(array_unique($snapshotIds));
    }

    /** @return list<string> */
    private function parseObjectKeys(string $xml): array
    {
        $previousUseInternalErrors = libxml_use_internal_errors(true);
        $document = simplexml_load_string(
            $xml,
            \SimpleXMLElement::class,
            LIBXML_NONET,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseInternalErrors);

        if (!$document instanceof \SimpleXMLElement) {
            throw new \RuntimeException("Unable to parse S3 object listing.");
        }

        $keys = [];
        foreach ($document->Contents as $content) {
            $key = trim((string) ($content->Key ?? ""));
            if ($key !== "") {
                $keys[] = $key;
            }
        }

        sort($keys, SORT_STRING);

        return $keys;
    }

    private function hostHeader(): string
    {
        $parts = parse_url($this->endpoint);
        if (!is_array($parts) || !is_string($parts["host"] ?? null)) {
            throw new \RuntimeException(
                sprintf('Invalid S3 endpoint "%s".', $this->endpoint),
            );
        }

        return isset($parts["port"])
            ? $parts["host"] . ":" . $parts["port"]
            : $parts["host"];
    }

    private function bucketPath(): string
    {
        return "/" . rawurlencode($this->bucket);
    }

    private function objectPath(string $key): string
    {
        return $this->bucketPath() . "/" . ltrim($key, "/");
    }

    private function snapshotKey(string $sessionId, string $snapshotId): string
    {
        return $this->sessionPrefix($sessionId) .
            rawurlencode($snapshotId) .
            ".json";
    }

    private function storedSessionKey(
        string $sessionId,
        string $filename,
    ): string {
        return $this->storedSessionPrefix($sessionId) . $filename;
    }

    private function storedAgentPrefix(
        string $sessionId,
        string $agentId,
    ): string {
        return $this->storedSessionPrefix($sessionId) .
            "agents/agent_" .
            rawurlencode($agentId) .
            "/";
    }

    private function storedAgentKey(
        string $sessionId,
        string $agentId,
        string $filename,
    ): string {
        return $this->storedAgentPrefix($sessionId, $agentId) . $filename;
    }

    private function storedMessageKey(
        string $sessionId,
        string $agentId,
        int $messageId,
    ): string {
        if ($messageId < 0) {
            throw new \InvalidArgumentException(
                "Session message id must not be negative.",
            );
        }

        return $this->storedAgentPrefix($sessionId, $agentId) .
            "messages/message_" .
            $messageId .
            ".json";
    }

    private function storedMultiAgentKey(
        string $sessionId,
        string $multiAgentId,
    ): string {
        return $this->storedSessionPrefix($sessionId) .
            "multi_agents/multi_agent_" .
            rawurlencode($multiAgentId) .
            "/multi_agent.json";
    }

    private function storedSessionPrefix(string $sessionId): string
    {
        return $this->prefixSegments() .
            "session_" .
            rawurlencode($sessionId) .
            "/";
    }

    private function scopedSnapshotPrefix(SnapshotLocation $location): string
    {
        return $this->sessionPrefix($location->sessionId) .
            "scopes/" .
            rawurlencode($location->scope->value) .
            "/" .
            rawurlencode($location->scopeId) .
            "/snapshots/";
    }

    private function scopedLatestSnapshotKey(SnapshotLocation $location): string
    {
        return $this->scopedSnapshotPrefix($location) . "snapshot_latest.json";
    }

    private function scopedHistorySnapshotKey(
        SnapshotLocation $location,
        string $snapshotId,
    ): string {
        return $this->scopedSnapshotPrefix($location) .
            "immutable_history/snapshot_" .
            rawurlencode($snapshotId) .
            ".json";
    }

    private function scopedManifestKey(SnapshotLocation $location): string
    {
        return $this->scopedSnapshotPrefix($location) . "manifest.json";
    }

    private function sessionPrefix(string $sessionId): string
    {
        return $this->prefixSegments() . rawurlencode($sessionId) . "/";
    }

    private function prefixSegments(): string
    {
        $segments = [];
        $trimmedPrefix = trim($this->prefix, "/");
        if ($trimmedPrefix !== "") {
            foreach (explode("/", $trimmedPrefix) as $segment) {
                if ($segment === "") {
                    continue;
                }

                $segments[] = rawurlencode($segment);
            }
        }

        return $segments === [] ? "" : implode("/", $segments) . "/";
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

    private function assertSuccessful(
        ResponseInterface $response,
        string $message,
    ): void {
        $statusCode = $response->getStatusCode();
        if ($statusCode >= 200 && $statusCode < 300) {
            return;
        }

        throw new \RuntimeException(
            sprintf("%s Received HTTP %d.", $message, $statusCode),
        );
    }

    private function env(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false || $value === "") {
            return null;
        }

        return (string) $value;
    }
}
