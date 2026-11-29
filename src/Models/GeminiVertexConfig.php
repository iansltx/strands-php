<?php

declare(strict_types=1);

namespace Strands\Models;

use Google\Auth\FetchAuthTokenInterface;

/** Connect GeminiModel to Vertex AI instead of the Gemini Developer API. */
final readonly class GeminiVertexConfig
{
    public function __construct(
        public ?string $project = null,
        public ?string $location = null,
        public ?string $accessToken = null,
        public ?string $endpoint = null,
        public ?FetchAuthTokenInterface $credentials = null,
    ) {
    }
}
