<?php

declare(strict_types=1);

namespace Strands\Harness;

use GuzzleHttp\ClientInterface;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockInvokeModelConfig;
use Strands\Models\BedrockMantleConfig;
use Strands\Models\BedrockModel;
use Strands\Models\CacheConfig;
use Strands\Models\GeminiModel;
use Strands\Models\LiteLLMModel;
use Strands\Models\Model;
use Strands\Models\ModelMetadata;
use Strands\Models\OllamaModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\Routing\ModelRouter;
use Strands\Models\Routing\RoutingCandidate;
use Strands\Plugins\ModelDecorator;

final class ModelResolver
{
    private const array PROVIDERS = ['bedrock', 'bedrock-mantle', 'anthropic', 'openai', 'google', 'ollama', 'litellm'];
    private const array CLAUDE_LEVELS = ['low', 'medium', 'high', 'xhigh', 'max'];
    private const array OPENAI_LEVELS = ['minimal', 'low', 'medium', 'high', 'xhigh', 'none'];
    private const array BASIC_LEVELS = ['low', 'medium', 'high'];
    private const array WEB_FETCH_MODELS = [
        'bedrock-mantle' => 'openai.gpt-5.6-luna',
        'anthropic' => 'claude-haiku-4-5-20251001',
        'openai' => 'gpt-5.6-luna',
        'google' => 'gemini-3.5-flash',
    ];
    private const array DIRECT_ENDPOINT_ENV = ['anthropic' => 'ANTHROPIC_BASE_URL', 'openai' => 'OPENAI_BASE_URL'];
    private const array CLAUDE_BUDGETS = ['low' => 2048, 'medium' => 8192, 'high' => 16384, 'xhigh' => 32768, 'max' => 49152];

    public static function resolve(
        string|Model|null $model = null,
        string $effort = 'auto',
        bool $webSearch = false,
        bool $caching = true,
        bool $cachingExplicit = false,
        ?ClientInterface $client = null,
        bool $cooperativeHttp = false,
    ): Model {
        if (!in_array($effort, Defaults::EFFORT_LEVELS, true)) {
            throw new \InvalidArgumentException('Unknown reasoning effort: ' . $effort);
        }
        if ($model instanceof Model) {
            return $model;
        }
        [$provider, $id] = self::split($model ?? Defaults::DEFAULT_MODEL);
        $family = self::bedrockFamily($id);
        if ($provider === 'ollama' || ($provider === 'bedrock' && str_starts_with($family, 'anthropic.claude-3-haiku-'))) {
            if ($caching && $cachingExplicit) {
                throw new \InvalidArgumentException('Prompt caching is unavailable for ' . $provider . '/' . $id . '.');
            }
            $caching = false;
        }
        $level = self::effort($provider, $id, $family, $effort);
        $nativeSearch = $webSearch && self::supportsNativeSearch($model ?? Defaults::DEFAULT_MODEL);
        $cache = $caching ? new CacheConfig(toolsTtl: true) : null;
        $http = $cooperativeHttp ? ['cooperativeHttp' => true] : [];
        $common = $cache === null ? $http : $http + ['cacheConfig' => $cache];

        return match ($provider) {
            'bedrock' => str_starts_with($family, 'anthropic.claude-')
                ? self::claude($id, $level, false, $common, $client, new BedrockInvokeModelConfig())
                : new BedrockModel(
                    $id,
                    client: $client,
                    additionalConfig: $common + ['additionalRequestFields' => self::bedrockThinking($family, $level)],
                ),
            'anthropic' => self::claude($id, $level, $nativeSearch, $common, $client),
            'openai', 'bedrock-mantle' => new OpenAIResponsesModel(
                modelId: $id,
                client: $client,
                additionalConfig: $common + ['params' => self::responsesParams($provider, $level, $nativeSearch)],
                bedrockMantle: $provider === 'bedrock-mantle' ? new BedrockMantleConfig() : null,
            ),
            'google' => new GeminiModel(modelId: $id, client: $client, additionalConfig: $http + array_filter([
                'generationConfig' => $level === null ? null : ['thinkingConfig' => ['thinkingLevel' => strtoupper($level)]],
                'geminiTools' => $nativeSearch ? [['googleSearch' => new \stdClass()]] : null,
            ])),
            'ollama' => new OllamaModel($id, baseUri: getenv('OLLAMA_HOST') ?: 'http://127.0.0.1:11434', client: $client, additionalConfig: $http),
            'litellm' => new LiteLLMModel($id, baseUri: getenv('LITELLM_BASE_URL') ?: 'http://localhost:4000', client: $client, additionalConfig: $http),
        };
    }

    public static function supportsNativeSearch(string $model): bool
    {
        [$provider, $id] = self::split($model);

        return in_array($provider, ['anthropic', 'openai', 'google'], true)
            || ($provider === 'bedrock-mantle' && preg_match('/^(?:openai\.)?gpt-(?:5[.\-]|6[.\-]|daybreak-)/', $id) === 1);
    }

    public static function supportsWebSearch(string|Model|null $model = null): bool
    {
        return self::webSearchKind($model) !== null;
    }

    public static function supportsThinking(string|Model|null $model = null): bool
    {
        if ($model instanceof Model) {
            return true;
        }
        [$provider, $id] = self::split($model ?? Defaults::DEFAULT_MODEL);

        return self::effortLevels($provider, $id, self::bedrockFamily($id)) !== [];
    }

    /** @internal Whether the harness read tool can return media for every possible model. */
    public static function supportsMedia(Model $model): bool
    {
        while ($model instanceof ModelDecorator) {
            $model = $model->innerModel();
        }
        if ($model instanceof ModelRouter) {
            return array_all($model->candidates(), static fn (RoutingCandidate $candidate): bool => self::supportsMedia($candidate->model));
        }

        return !$model instanceof BedrockModel || !str_starts_with(self::bedrockFamily($model->modelId() ?? ''), 'openai.');
    }

    /** @return 'native'|'agentcore'|null */
    public static function webSearchKind(string|Model|null $model = null): ?string
    {
        if ($model instanceof Model) {
            return $model->usesBedrock() ? 'agentcore' : null;
        }
        $model ??= Defaults::DEFAULT_MODEL;
        if (self::supportsNativeSearch($model)) {
            return 'native';
        }
        [$provider] = self::split($model);

        return in_array($provider, ['bedrock', 'bedrock-mantle'], true) ? 'agentcore' : null;
    }

    public static function resolveWebFetch(string|Model $main, string|Model|null $configured = null, bool $cooperativeHttp = false): Model
    {
        $selected = $configured ?? $main;
        if ($selected instanceof Model) {
            return $selected instanceof ModelRouter ? $selected->defaultModel() : $selected;
        }
        if ($configured !== null) {
            return self::resolve($selected, effort: 'off', caching: false, cooperativeHttp: $cooperativeHttp);
        }
        [$provider, $id] = self::split($selected);
        $small = self::WEB_FETCH_MODELS[$provider] ?? null;
        $endpointVariable = self::DIRECT_ENDPOINT_ENV[$provider] ?? null;
        if ($endpointVariable !== null && trim(getenv($endpointVariable) ?: '') !== '') {
            $small = null;
        }
        if ($provider === 'bedrock') {
            $family = self::bedrockFamily($id);
            $small = match (true) {
                str_starts_with($family, 'anthropic.') => 'global.anthropic.claude-haiku-4-5-20251001-v1:0',
                str_starts_with($family, 'openai.') => (str_starts_with($id, 'arn:') ? '' : substr($id, 0, strlen($id) - strlen($family)))
                    . 'openai.' . self::WEB_FETCH_MODELS['openai'],
                str_starts_with($family, 'amazon.') => 'amazon.nova-lite-v1:0',
                str_starts_with($family, 'mistral.') => 'mistral.mistral-small-2402-v1:0',
                default => null,
            };
        }

        return self::resolve($provider . '/' . ($small ?? $id), effort: 'off', caching: false, cooperativeHttp: $cooperativeHttp);
    }

    /** @return array{0: 'bedrock'|'bedrock-mantle'|'anthropic'|'openai'|'google'|'ollama'|'litellm', 1: string} */
    public static function split(string $model): array
    {
        $parts = explode('/', $model, 2);
        [$provider, $id] = count($parts) === 1 || str_starts_with($model, 'arn:aws:')
            ? ['bedrock', $model] : $parts;
        if (!in_array($provider, self::PROVIDERS, true) || $id === '') {
            throw new \InvalidArgumentException('Unknown model provider or empty model ID: ' . $model);
        }

        return [$provider, $id];
    }

    private static function effort(string $provider, string $id, string $family, string $effort): ?string
    {
        $levels = self::effortLevels($provider, $id, $family);
        if ($effort === 'off') {
            return in_array('none', $levels, true) ? 'none' : null;
        }
        if ($effort === 'auto') {
            $recommended = ModelMetadata::lookup($id)?->capabilities->defaultEffort;

            return in_array($recommended, $levels, true) ? $recommended : ($levels === [] ? null : 'high');
        }
        if (!in_array($effort, $levels, true)) {
            throw new \InvalidArgumentException(sprintf(
                "Effort '%s' is unavailable for %s/%s. Supported levels: %s.",
                $effort,
                $provider,
                $id,
                implode(', ', ['auto', 'off', ...array_diff($levels, ['none'])]),
            ));
        }

        return $effort;
    }

    /** @return list<string> */
    private static function effortLevels(string $provider, string $id, string $family): array
    {
        return match ($provider) {
            'bedrock' => self::bedrockLevels($family),
            'anthropic' => self::claudeThinkingMode($id) === null ? [] : self::CLAUDE_LEVELS,
            'bedrock-mantle' => str_starts_with($id, 'google.gemma-4-') ? ['none', 'high'] : self::OPENAI_LEVELS,
            'openai' => self::OPENAI_LEVELS,
            'google' => match (true) {
                str_starts_with($id, 'gemini-3.1-flash-lite-image') => ['minimal', 'high'],
                preg_match('/^gemini-(?:3\.6-flash|3\.5-flash|3-flash-preview|robotics-er-2-preview)/', $id) === 1
                    => ['minimal', ...self::BASIC_LEVELS],
                default => self::BASIC_LEVELS,
            },
            default => [],
        };
    }

    private static function bedrockFamily(string $id): string
    {
        $name = str_starts_with($id, 'arn:') ? basename($id) : $id;

        return preg_replace('/^(?:global|apac|us|eu|au|jp)\./', '', $name) ?? $name;
    }

    /** @return list<string> */
    private static function bedrockLevels(string $family): array
    {
        return match (true) {
            str_starts_with($family, 'anthropic.') => self::claudeThinkingMode($family) === null ? [] : self::CLAUDE_LEVELS,
            str_starts_with($family, 'amazon.nova-2'), str_starts_with($family, 'openai.gpt-oss-') => self::BASIC_LEVELS,
            preg_match('/^openai\.gpt-5\.[45](?:\D|$)/', $family) === 1 => ['none', ...self::BASIC_LEVELS, 'xhigh'],
            str_starts_with($family, 'openai.gpt-6-astra'), str_starts_with($family, 'openai.gpt-6.1-sol') => self::CLAUDE_LEVELS,
            preg_match('/^openai\.gpt-(?:5\.|6[.\-]|daybreak-)/', $family) === 1 => ['none', ...self::CLAUDE_LEVELS],
            str_starts_with($family, 'qwen.') => ['none', 'minimal', ...self::CLAUDE_LEVELS],
            str_starts_with($family, 'xai.') => [...self::BASIC_LEVELS, 'xhigh'],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    private static function bedrockThinking(string $family, ?string $level): array
    {
        if ($level === null) {
            return [];
        }
        if (str_starts_with($family, 'amazon.nova-2')) {
            return ['reasoningConfig' => ['type' => 'enabled', 'maxReasoningEffort' => $level]];
        }
        if (preg_match('/^openai\.gpt-(?:5\.|6[.\-]|daybreak-)/', $family) === 1) {
            return ['reasoning' => ['effort' => $level]];
        }

        return ['reasoning_effort' => $level];
    }

    /** @param array<string, mixed> $common */
    private static function claude(
        string $id,
        ?string $level,
        bool $nativeSearch,
        array $common,
        ?ClientInterface $client,
        ?BedrockInvokeModelConfig $bedrock = null,
    ): AnthropicModel {
        $params = [];
        $maxTokens = ModelMetadata::lookup($id)?->limits->maxOutputTokens ?? 64_000;
        if ($level !== null) {
            if (self::claudeThinkingMode($id) === 'extended') {
                $params['thinking'] = [
                    'type' => 'enabled',
                    'budget_tokens' => min(self::CLAUDE_BUDGETS[$level] ?? 2048, $maxTokens - 1),
                ];
            } else {
                $params['thinking'] = ['type' => 'adaptive', 'display' => 'summarized'];
                $params['output_config'] = ['effort' => $level];
            }
        }
        $common['params'] = $params;
        $common['maxTokens'] = $maxTokens;
        if ($nativeSearch) {
            $common['anthropicTools'] = [['type' => 'web_search_20250305', 'name' => 'web_search']];
        }

        return new AnthropicModel(modelId: $id, client: $client, additionalConfig: $common, bedrock: $bedrock);
    }

    private static function claudeThinkingMode(string $id): ?string
    {
        if (preg_match('/claude-(?:(\d{1,2})(?:[-.](\d{1,2}))?-)?(opus|sonnet|haiku)(?:[-.](\d{1,2}))?(?:[-.](\d{1,2}))?(?!\d)/', $id, $match) !== 1) {
            return 'adaptive';
        }
        $major = ($match[4] ?? '') !== '' ? $match[4] : $match[1];
        if ($major === '') {
            return 'adaptive';
        }
        $minor = ($match[4] ?? '') !== '' ? ($match[5] ?? '0') : $match[2];
        $version = [(int) $major, (int) $minor];
        if ($version >= ($match[3] === 'haiku' ? [5, 5] : [4, 6])) {
            return 'adaptive';
        }

        return $version >= [4, 5] ? 'extended' : null;
    }

    /** @return array<string, mixed> */
    private static function responsesParams(string $provider, ?string $level, bool $search): array
    {
        $params = $level === null ? [] : ['reasoning' => ['effort' => $level]];
        if ($search) {
            $tool = $provider === 'bedrock-mantle' ? ['external_web_access' => true] : [];
            $params['tools'] = [['type' => 'web_search'] + $tool];
        }

        return $params;
    }
}
