<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use Psr\Http\Message\UriInterface;
use Strands\Exceptions\ConfigurationException;

final class OpenAIModel extends OpenAICompatibleModel
{
    private ?BedrockMantleConfig $bedrockMantle = null;
    private ?UriInterface $customBaseUri = null;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = 'gpt-5.4',
        ?ClientInterface $client = null,
        array $additionalConfig = [],
        ?BedrockMantleConfig $bedrockMantle = null,
    ) {
        if ($bedrockMantle !== null) {
            if ($apiKey !== null) {
                throw new ConfigurationException(
                    "bedrockMantle cannot be combined with an OpenAI API key.",
                );
            }
            $this->bedrockMantle = $bedrockMantle;
            parent::__construct(
                modelId: $modelId,
                baseUri: BedrockMantle::origin(
                    BedrockMantle::region($bedrockMantle),
                    $bedrockMantle->endpoint,
                ),
                apiKey: null,
                client: $client,
                additionalConfig: $additionalConfig,
            );

            return;
        }

        if ($apiKey === null && $client === null) {
            $key = getenv('OPENAI_API_KEY');
            $apiKey = $key === false ? null : $key;
        }
        if ($apiKey === '' || ($apiKey === null && $client === null)) {
            throw new ConfigurationException(
                "OpenAI API key must be provided or set in OPENAI_API_KEY.",
            );
        }

        $this->customBaseUri = $client === null ? ProviderBaseUri::fromEnvironment('OPENAI_BASE_URL') : null;
        parent::__construct(
            modelId: $modelId,
            baseUri: (string) ($this->customBaseUri ?? 'https://api.openai.com'),
            apiKey: $apiKey,
            client: $client,
            additionalConfig: $additionalConfig,
        );
    }

    public function usesBedrock(): bool
    {
        return $this->bedrockMantle !== null;
    }

    public function providerName(): ?string
    {
        return $this->openAIUsageProvider($this->client);
    }

    protected function path(): string
    {
        if ($this->bedrockMantle !== null) {
            return BedrockMantle::basePath($this->modelId() ?? '', $this->bedrockMantle->endpoint) . '/chat/completions';
        }
        if ($this->customBaseUri !== null) {
            return ProviderBaseUri::appendPath($this->customBaseUri, 'chat/completions');
        }

        return parent::path();
    }

    protected function authorizationToken(): ?string
    {
        if ($this->bedrockMantle instanceof BedrockMantleConfig) {
            return BedrockMantle::bearerToken($this->bedrockMantle);
        }

        return parent::authorizationToken();
    }
}
