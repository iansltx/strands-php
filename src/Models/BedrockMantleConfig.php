<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class BedrockMantleConfig
{
    public function __construct(
        public ?string $region = null,
        public string $endpoint = "bedrock-mantle",
        public ?string $accessKeyId = null,
        public ?string $secretAccessKey = null,
        public ?string $sessionToken = null,
        public ?int $expiresInSeconds = null,
        public ?string $bearerToken = null,
    ) {
    }
}
