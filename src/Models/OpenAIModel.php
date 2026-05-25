<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use Strands\Exceptions\ConfigurationException;

final class OpenAIModel extends OpenAICompatibleModel
{
    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = "gpt-4o-mini",
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        $apiKey ??=
            getenv("OPENAI_API_KEY") !== false
                ? (string) getenv("OPENAI_API_KEY")
                : null;
        if ($apiKey === null || $apiKey === "") {
            throw new ConfigurationException(
                "OpenAI API key must be provided or set in OPENAI_API_KEY.",
            );
        }

        parent::__construct(
            modelId: $modelId,
            baseUri: "https://api.openai.com",
            apiKey: $apiKey,
            client: $client,
            additionalConfig: $additionalConfig,
        );
    }
}
