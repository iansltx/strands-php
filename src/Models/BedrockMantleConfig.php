<?php

declare(strict_types=1);

namespace Strands\Models;

use Aws\Credentials\CredentialsInterface;
use Strands\Support\AwsCredentialProvider;

final readonly class BedrockMantleConfig
{
    private AwsCredentialProvider $credentials;

    public function __construct(
        public ?string $region = null,
        public string $endpoint = "bedrock-mantle",
        #[\SensitiveParameter] public ?string $accessKeyId = null,
        #[\SensitiveParameter] public ?string $secretAccessKey = null,
        #[\SensitiveParameter] public ?string $sessionToken = null,
        public ?int $expiresInSeconds = null,
        #[\SensitiveParameter] public ?string $bearerToken = null,
    ) {
        $this->credentials = new AwsCredentialProvider($accessKeyId, $secretAccessKey, $sessionToken, $region);
    }

    /** @internal */
    public function awsCredentials(): CredentialsInterface
    {
        return $this->credentials->credentials();
    }
}
