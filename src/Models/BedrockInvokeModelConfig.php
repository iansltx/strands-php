<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class BedrockInvokeModelConfig
{
    public function __construct(
        public ?string $region = null,
        public ?string $endpoint = null,
        public ?string $accessKeyId = null,
        public ?string $secretAccessKey = null,
        public ?string $sessionToken = null,
        public ?string $bearerToken = null,
    ) {
    }
}
