<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Exceptions\ConfigurationException;
use Strands\Support\AwsCredentialProvider;
use Strands\Support\AwsServiceEndpoint;

final class BedrockMantle
{
    /** @var list<string> */
    public const OPENAI_PATH_PREFIXES = [
        "openai.gpt-5.",
        "openai.gpt-6-",
        "openai.gpt-6.",
        "xai.grok-4.",
        "google.gemma-4-",
    ];

    public static function basePath(string $modelId, string $endpoint): string
    {
        self::assertEndpoint($endpoint);
        if ($endpoint === "bedrock-runtime") {
            return "/openai/v1";
        }

        foreach (self::OPENAI_PATH_PREFIXES as $prefix) {
            if (str_starts_with($modelId, $prefix)) {
                return "/openai/v1";
            }
        }

        return "/v1";
    }

    public static function origin(string $region, string $endpoint): string
    {
        self::assertEndpoint($endpoint);
        $region = self::validateRegion($region);
        if ($endpoint === "bedrock-runtime") {
            return AwsServiceEndpoint::forRegion('bedrock-runtime', $region);
        }

        return "https://bedrock-mantle." . $region . ".api.aws";
    }

    public static function region(BedrockMantleConfig $config): string
    {
        $region = AwsCredentialProvider::region($config->region);
        if ($region === '') {
            throw new ConfigurationException(
                "Could not resolve an AWS region for Amazon Bedrock. Pass 'region' in bedrockMantle, set AWS_REGION, or configure an AWS profile.",
            );
        }

        return self::validateRegion($region);
    }

    public static function bearerToken(
        BedrockMantleConfig $config,
        ?\DateTimeImmutable $now = null,
    ): string {
        if ($config->bearerToken !== null && $config->bearerToken !== "") {
            return $config->bearerToken;
        }

        $region = self::region($config);
        $credentials = $config->awsCredentials();
        $now ??= new \DateTimeImmutable();
        $expiry = $config->expiresInSeconds ?? 43200;
        $credentialExpiry = $credentials->getExpiration();
        if ($expiry > 0 && $expiry <= 43200 && $credentialExpiry !== null) {
            $expiry = min($expiry, $credentialExpiry - $now->getTimestamp());
        }

        return self::mint(
            $credentials->getAccessKeyId(),
            $credentials->getSecretKey(),
            $region,
            $credentials->getSecurityToken(),
            $expiry,
            $now,
        );
    }

    public static function mint(
        #[\SensitiveParameter] string $accessKeyId,
        #[\SensitiveParameter] string $secretAccessKey,
        string $region,
        #[\SensitiveParameter] ?string $sessionToken = null,
        int $expiresInSeconds = 43200,
        ?\DateTimeImmutable $now = null,
    ): string {
        if ($expiresInSeconds <= 0 || $expiresInSeconds > 43200) {
            throw new ConfigurationException(
                "Bedrock bearer token expiry must be greater than zero and at most 12 hours.",
            );
        }

        $region = self::validateRegion($region);
        $now ??= new \DateTimeImmutable("now", new \DateTimeZone("UTC"));
        $amzDate = $now
            ->setTimezone(new \DateTimeZone("UTC"))
            ->format("Ymd\\THis\\Z");
        $date = substr($amzDate, 0, 8);
        $scope = $date . "/" . $region . "/bedrock/aws4_request";
        $credential = $accessKeyId . "/" . $scope;
        $params = [
            "Action" => "CallWithBearerToken",
            "X-Amz-Algorithm" => "AWS4-HMAC-SHA256",
            "X-Amz-Credential" => $credential,
            "X-Amz-Date" => $amzDate,
            "X-Amz-Expires" => (string) $expiresInSeconds,
            "X-Amz-SignedHeaders" => "host",
        ];
        if ($sessionToken !== null && $sessionToken !== "") {
            $params["X-Amz-Security-Token"] = $sessionToken;
        }
        ksort($params);
        $query = self::canonicalQuery($params);
        $canonicalRequest = implode("\n", [
            "POST",
            "/",
            $query,
            "host:bedrock.amazonaws.com\n",
            "host",
            "UNSIGNED-PAYLOAD",
        ]);
        $stringToSign = implode("\n", [
            "AWS4-HMAC-SHA256",
            $amzDate,
            $scope,
            hash("sha256", $canonicalRequest),
        ]);
        $signature = hash_hmac(
            "sha256",
            $stringToSign,
            self::signingKey($secretAccessKey, $date, $region),
        );
        $presigned =
            "bedrock.amazonaws.com/?" .
            $query .
            "&X-Amz-Signature=" .
            $signature .
            "&Version=1";

        return "bedrock-api-key-" . base64_encode($presigned);
    }

    private static function assertEndpoint(string $endpoint): void
    {
        if (
            $endpoint !== "bedrock-mantle" &&
            $endpoint !== "bedrock-runtime"
        ) {
            throw new ConfigurationException(
                "Unknown Bedrock endpoint '" .
                    $endpoint .
                    "' in bedrockMantle. Use 'bedrock-mantle' or 'bedrock-runtime'.",
            );
        }
    }

    private static function validateRegion(string $region): string
    {
        if (preg_match("/\\A[a-z]{2}(?:-[a-z]+)+-[0-9]+\\z/", $region) !== 1) {
            throw new ConfigurationException("Invalid AWS region: " . $region);
        }

        return $region;
    }

    /** @param array<string, string> $params */
    private static function canonicalQuery(array $params): string
    {
        $pairs = [];
        foreach ($params as $name => $value) {
            $pairs[] = self::awsEncode($name) . "=" . self::awsEncode($value);
        }

        return implode("&", $pairs);
    }

    private static function awsEncode(string $value): string
    {
        return str_replace("%7E", "~", rawurlencode($value));
    }

    private static function signingKey(
        string $secretAccessKey,
        string $date,
        string $region,
    ): string {
        $dateKey = hash_hmac("sha256", $date, "AWS4" . $secretAccessKey, true);
        $regionKey = hash_hmac("sha256", $region, $dateKey, true);
        $serviceKey = hash_hmac("sha256", "bedrock", $regionKey, true);

        return hash_hmac("sha256", "aws4_request", $serviceKey, true);
    }
}
