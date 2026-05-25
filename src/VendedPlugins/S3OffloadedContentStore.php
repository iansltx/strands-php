<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Support\Json;

final class S3OffloadedContentStore implements OffloadedContentStore
{
    private ClientInterface $client;
    private string $region;
    private string $accessKeyId;
    private string $secretAccessKey;
    private ?string $sessionToken;
    private string $endpoint;

    /** @var Closure(): string */
    private Closure $referenceGenerator;

    /** @var Closure(): \DateTimeInterface */
    private Closure $clock;

    public function __construct(
        private readonly string $bucket,
        private readonly string $prefix = "",
        ?string $region = null,
        ?string $accessKeyId = null,
        ?string $secretAccessKey = null,
        ?string $sessionToken = null,
        ?ClientInterface $client = null,
        ?string $endpoint = null,
        ?callable $referenceGenerator = null,
        ?callable $clock = null,
    ) {
        if ($this->bucket === "") {
            throw new \InvalidArgumentException("S3 bucket cannot be empty.");
        }

        $this->region = $region ?? ($this->env("AWS_REGION") ?? "us-east-1");
        $this->accessKeyId = $accessKeyId ?? ($this->env("AWS_ACCESS_KEY_ID") ?? "");
        $this->secretAccessKey = $secretAccessKey ?? ($this->env("AWS_SECRET_ACCESS_KEY") ?? "");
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
        $this->referenceGenerator = Closure::fromCallable(
            $referenceGenerator ?? static fn(): string => bin2hex(random_bytes(8)),
        );
        $this->clock = Closure::fromCallable(
            $clock ??
                static fn(): \DateTimeImmutable => new \DateTimeImmutable(
                    "now",
                    new \DateTimeZone("UTC"),
                ),
        );
    }

    /** @param list<array<string, mixed>> $content */
    public function put(
        string $status,
        array $content,
        string $contentType = OffloadedContent::DEFAULT_CONTENT_TYPE,
    ): string {
        $referenceId = $this->sanitizeReference(($this->referenceGenerator)());
        $key = $this->objectKey($referenceId);
        $reference = sprintf("s3://%s/%s", $this->bucket, $key);
        $offloaded = new OffloadedContent(
            reference: $reference,
            status: $status,
            content: $content,
            contentType: $contentType,
        );

        $response = $this->request(
            "PUT",
            $this->objectPath($key),
            body: Json::encode($offloaded->jsonSerialize()),
            headers: [
                "content-type" => $contentType,
                "x-amz-meta-strands-content-type" => $contentType,
                "x-amz-meta-strands-status" => $status,
            ],
        );
        $this->assertSuccessful(
            $response,
            sprintf('Unable to save offloaded content "%s" to S3.', $reference),
        );

        return $reference;
    }

    public function get(string $reference): ?OffloadedContent
    {
        $key = $this->keyFromReference($reference);
        if ($key === null) {
            return null;
        }

        $response = $this->request("GET", $this->objectPath($key));
        if ($response->getStatusCode() === 404) {
            return null;
        }

        $this->assertSuccessful(
            $response,
            sprintf('Unable to load offloaded content "%s" from S3.', $reference),
        );

        $contentType = $response->getHeaderLine("x-amz-meta-strands-content-type");
        if ($contentType === "") {
            $contentType = $response->getHeaderLine("content-type");
        }

        return $this->offloadedFromPayload(
            Json::decodeObject((string) $response->getBody()),
            $reference,
            $contentType === "" ? OffloadedContent::DEFAULT_CONTENT_TYPE : $contentType,
        );
    }

    public function remove(string $reference): void
    {
        $key = $this->keyFromReference($reference);
        if ($key === null) {
            return;
        }

        $response = $this->request("DELETE", $this->objectPath($key));
        if ($response->getStatusCode() === 404) {
            return;
        }

        $this->assertSuccessful(
            $response,
            sprintf('Unable to delete offloaded content "%s" from S3.', $reference),
        );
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
                "S3 offloaded content store clock must return DateTimeInterface.",
            );
        }

        return \DateTimeImmutable::createFromInterface($now)
            ->setTimezone(new \DateTimeZone("UTC"))
            ->format("Ymd\\THis\\Z");
    }

    private function sanitizeReference(string $reference): string
    {
        $sanitized = str_replace(["..", "/", "\\"], "_", $reference);
        $sanitized = preg_replace('/[^A-Za-z0-9_.-]+/', "_", $sanitized) ?? "";
        $sanitized = trim($sanitized, "_");

        return $sanitized === "" ? bin2hex(random_bytes(8)) : $sanitized;
    }

    private function keyFromReference(string $reference): ?string
    {
        if (str_starts_with($reference, "s3://")) {
            $expectedPrefix = sprintf("s3://%s/", $this->bucket);
            if (!str_starts_with($reference, $expectedPrefix)) {
                return null;
            }

            return substr($reference, strlen($expectedPrefix));
        }

        $trimmed = ltrim($reference, "/");
        if ($trimmed === "") {
            return null;
        }

        if (str_ends_with($trimmed, ".json") || str_contains($trimmed, "/")) {
            return $trimmed;
        }

        return $this->objectKey($this->sanitizeReference($trimmed));
    }

    private function objectKey(string $referenceId): string
    {
        $prefix = trim($this->prefix, "/");
        $fileName = $referenceId . ".json";

        return $prefix === "" ? $fileName : $prefix . "/" . $fileName;
    }

    private function objectPath(string $key): string
    {
        $segments = array_map(
            static fn(string $segment): string => rawurlencode($segment),
            explode("/", $key),
        );

        return "/" . rawurlencode($this->bucket) . "/" . implode("/", $segments);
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

    /**
     * @param array<string, mixed> $payload
     */
    private function offloadedFromPayload(
        array $payload,
        string $fallbackReference,
        string $fallbackContentType,
    ): OffloadedContent {
        $content = [];
        if (isset($payload["content"]) && is_array($payload["content"])) {
            foreach ($payload["content"] as $block) {
                if (!is_array($block)) {
                    continue;
                }

                /** @var array<string, mixed> $block */
                $content[] = $block;
            }
        }

        $contentType = $payload["contentType"] ?? ($payload["content_type"] ?? null);

        return new OffloadedContent(
            reference: is_string($payload["reference"] ?? null)
                ? $payload["reference"]
                : $fallbackReference,
            status: is_string($payload["status"] ?? null)
                ? $payload["status"]
                : "success",
            content: $content,
            contentType: is_string($contentType) ? $contentType : $fallbackContentType,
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
