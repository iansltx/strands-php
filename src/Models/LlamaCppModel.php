<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use Strands\Messages\Message;
use Strands\Support\Json;

final class LlamaCppModel extends OpenAICompatibleModel
{
    /** @var list<string> */
    private const TOP_LEVEL_PARAMS = [
        'grammar',
        'json_schema',
        'repeat_penalty',
        'top_k',
        'min_p',
        'typical_p',
        'tfs_z',
        'top_a',
        'mirostat',
        'mirostat_lr',
        'mirostat_ent',
        'penalty_last_n',
        'n_probs',
        'min_keep',
        'ignore_eos',
        'logit_bias',
        'cache_prompt',
        'slot_id',
        'samplers',
    ];

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        string $modelId = 'local-model',
        string $baseUri = 'http://localhost:8080',
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct($modelId, $baseUri, null, null, $client, $additionalConfig);
    }

    /** @param list<Message> $messages */
    public function countTokens(array $messages, ?StreamOptions $options = null): int
    {
        if ($this->configBool('useNativeTokenCount', 'use_native_token_count')) {
            try {
                $body = array_intersect_key($this->chatCompletionRequest($messages, $options), ['messages' => true, 'tools' => true]);
                $response = $this->client->request('POST', '/tokenize', ['json' => $body]);
                $payload = Json::decodeObject((string) $response->getBody());
                $tokens = $payload['tokens'] ?? null;
                if (is_array($tokens) && array_is_list($tokens)) {
                    return count($tokens);
                }
            } catch (\Throwable) {
            }
        }

        return parent::countTokens($messages, $options);
    }

    /**
     * @param list<\Strands\Messages\Message> $messages
     * @return array<string, mixed>
     */
    protected function chatCompletionRequest(array $messages, ?StreamOptions $options): array
    {
        $request = $options?->structuredOutput;
        if ($request === null) {
            return $this->hoistSamplerParameters(parent::chatCompletionRequest($messages, $options));
        }
        $body = $this->hoistSamplerParameters(parent::chatCompletionRequest(
            $messages,
            $options->withSystemPrompt($request->schemaInstructions($options->systemPrompt)),
        ));
        unset($body['response_format'], $body['grammar']);
        $body['json_schema'] = $request->schema;
        $body['cache_prompt'] = true;

        return $body;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function hoistSamplerParameters(array $body): array
    {
        $extra = $body['extra_body'] ?? null;
        if (!is_array($extra)) {
            return $body;
        }

        foreach (self::TOP_LEVEL_PARAMS as $key) {
            if (!array_key_exists($key, $extra)) {
                continue;
            }
            if (!array_key_exists($key, $body)) {
                $body[$key] = $extra[$key];
            }
            unset($extra[$key]);
        }

        if ($extra === []) {
            unset($body['extra_body']);
        } else {
            $body['extra_body'] = $extra;
        }

        return $body;
    }
}
