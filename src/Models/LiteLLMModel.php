<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;

final class LiteLLMModel extends OpenAICompatibleModel
{
    private const array CACHE_CONTROL_PROVIDERS = ['anthropic', 'bedrock', 'vertex_ai'];
    private const array GATEWAYS = ['litellm_proxy', 'openrouter'];
    private const int MAX_CACHE_POINTS = 4;
    private const string THOUGHT_SEPARATOR = '__thought__';

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        string $modelId,
        string $baseUri = 'http://localhost:4000',
        ?string $apiKey = null,
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct($modelId, $baseUri, $apiKey, 'LITELLM_API_KEY', $client, $additionalConfig);
    }

    protected function providerCapabilities(ModelInfo $known): ModelCapabilities
    {
        [$provider, $model] = $this->backend();
        $caching = ModelMetadata::lookup($model)?->capabilities->promptCaching ?? $known->capabilities->promptCaching;
        $translates = in_array($provider, self::CACHE_CONTROL_PROVIDERS, true);
        if ($caching === 'cachePoints' && !$translates) {
            $caching = 'auto';
        } elseif ($caching === null && $translates && str_contains(strtolower($model), 'claude')) {
            $caching = 'cachePoints';
        }

        return new ModelCapabilities(
            promptCaching: $caching,
            nativeStructuredOutput: $this->supportsStructuredOutput() ? true : null,
            serverSideSummary: false,
            temporaryMessages: false,
        );
    }

    /** @return array{?string, string} */
    private function backend(): array
    {
        $model = $this->modelId() ?? '';
        $clientArgs = $this->configArray('clientArgs', 'client_args');
        $configured = $clientArgs['custom_llm_provider'] ?? $clientArgs['customLlmProvider'] ?? null;
        if (is_string($configured) && $configured !== '') {
            return [$configured, str_starts_with($model, $configured . '/') ? substr($model, strlen($configured) + 1) : $model];
        }

        $parts = explode('/', $model, 2);
        if (count($parts) === 1) {
            $catalog = ModelMetadata::lookup($model);
            $provider = match (true) {
                str_starts_with($model, 'claude-') => 'anthropic',
                str_contains($model, 'anthropic.claude-') => 'bedrock',
                str_starts_with($model, 'gemini-') => 'gemini',
                $catalog !== null && preg_match('/^(?:gpt-|o[1-9])/', $model) === 1 => 'openai',
                default => null,
            };

            return [$provider, $model];
        }

        [$provider, $model] = $parts;
        if ($provider === 'litellm_proxy' && str_contains($model, '/')) {
            [$provider, $model] = explode('/', $model, 2);
        }

        return [$provider, $model];
    }

    private function cacheConfig(): ?CacheConfig
    {
        return CacheConfig::from($this->configValue('cacheConfig', 'cache_config'));
    }

    private function takesCachePoints(?CacheConfig $cache): bool
    {
        $mode = $this->modelInfo()->capabilities->promptCaching;
        if ($mode === 'cachePoints') {
            return true;
        }
        if ($cache?->strategy !== 'anthropic' || $mode === 'unsupported') {
            return false;
        }

        [$provider, $model] = $this->backend();
        $model = strtolower($model);
        if (str_contains($model, 'gemini')) {
            return false;
        }
        if (str_contains($model, 'claude') || $provider === 'anthropic') {
            return true;
        }

        return $mode !== 'auto'
            && ($provider === null || in_array($provider, self::GATEWAYS, true))
            && !str_contains($model, '/') && ModelMetadata::lookup($model) === null;
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    protected function chatCompletionRequest(array $messages, ?StreamOptions $options): array
    {
        $body = parent::chatCompletionRequest($messages, $options);
        $cache = $this->cacheConfig();
        $takesPoints = $this->takesCachePoints($cache);
        if ($takesPoints) {
            if ($cache?->toolsTtl !== null && $cache->toolsTtl !== false && is_array($body['tools'] ?? null)) {
                $last = array_key_last($body['tools']);
                if ($last !== null && is_array($body['tools'][$last])) {
                    $body['tools'][$last]['cache_control'] = (new CacheConfig())->toAnthropicCacheControl($cache->ttlForTools());
                }
            }
            self::limitCachePoints($body);
        }

        [$provider] = $this->backend();
        $clientArgs = $this->configArray('clientArgs', 'client_args');
        $allowed = $clientArgs['allowed_openai_params'] ?? $clientArgs['allowedOpenaiParams'] ?? [];
        if (
            ($takesPoints || in_array($provider, [...self::CACHE_CONTROL_PROVIDERS, 'gemini', 'vertex_ai_beta'], true))
            && !(is_array($allowed) && in_array('prompt_cache_key', $allowed, true))
            && !array_key_exists('prompt_cache_key', $this->params())
            && !array_key_exists('prompt_cache_key', $this->additionalRequestFields())
        ) {
            unset($body['prompt_cache_key']);
        }
        if ($takesPoints && !array_key_exists('prompt_cache_retention', $this->params()) && !array_key_exists('prompt_cache_retention', $this->additionalRequestFields())) {
            unset($body['prompt_cache_retention']);
        }

        return $body;
    }

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    protected function formatMessages(array $messages, ?StreamOptions $options): array
    {
        $messages = self::withThoughtSignatures($messages);
        $cache = $this->cacheConfig();
        $takesPoints = $this->takesCachePoints($cache);
        $system = self::formatSystemPrompt($options?->systemPrompt, $takesPoints, $cache);
        if (!$takesPoints) {
            return [...$system, ...parent::formatMessages($messages, null)];
        }

        $dynamicTrailing = $options === null ? 0 : max(0, $options->dynamicTrailingBlocks);
        $latestUser = null;
        if ($cache !== null && $cache->messagesTtl !== false) {
            for ($index = count($messages) - 1; $index >= 0; --$index) {
                if ($messages[$index]->role === Role::User) {
                    $latestUser = $index;
                    break;
                }
            }
        }

        [$provider] = $this->backend();
        $afterDocuments = in_array($provider, ['anthropic', 'vertex_ai'], true);
        $formatted = [];
        foreach ($messages as $index => $message) {
            $point = null;
            $boundary = 0;
            foreach ($message->content as $position => $block) {
                if ($block instanceof CachePointBlock) {
                    $point = $block;
                    $boundary = $position;
                    break;
                }
            }
            if ($point === null && $index === $latestUser) {
                $point = new CachePointBlock();
                $boundary = count($message->content) - $dynamicTrailing;
            }
            if ($point !== null && !$afterDocuments) {
                while ($boundary > 0 && self::blocksCachePoint($message->content[$boundary - 1])) {
                    --$boundary;
                }
            }
            if ($point === null || $boundary <= 0) {
                array_push($formatted, ...parent::formatMessages([$message], null));
                continue;
            }

            $ttl = $cache === null ? $point->ttl : $cache->ttlForMessages();
            $this->appendMessageWithCachePoint($formatted, $message, $boundary, $ttl);
        }

        return [...$system, ...$formatted];
    }

    /** @param array<array-key, mixed> $providerFields */
    protected function chatToolReasoningSignature(string $id, array $providerFields): ?string
    {
        $signature = $providerFields['thought_signature'] ?? null;
        if (is_string($signature) && $signature !== '') {
            return $signature;
        }
        $signature = explode(self::THOUGHT_SEPARATOR, $id, 2)[1] ?? '';

        return $signature === '' ? null : $signature;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    private static function withThoughtSignatures(array $messages): array
    {
        $ids = [];
        foreach ($messages as $messageIndex => $message) {
            $content = $message->content;
            foreach ($content as $index => $block) {
                if (
                    $block instanceof ToolUseBlock && $block->reasoningSignature !== null && $block->reasoningSignature !== ''
                    && !str_contains($block->toolUseId, self::THOUGHT_SEPARATOR)
                ) {
                    $id = $block->toolUseId . self::THOUGHT_SEPARATOR . $block->reasoningSignature;
                    $ids[$block->toolUseId] = $id;
                    $content[$index] = new ToolUseBlock($block->name, $id, $block->input, $block->reasoningSignature);
                } elseif ($block instanceof ToolResultBlock && isset($ids[$block->toolUseId])) {
                    $content[$index] = new ToolResultBlock($ids[$block->toolUseId], $block->status, $block->content, $block->error);
                }
            }
            if ($message->content !== $content) {
                $messages[$messageIndex] = new Message($message->role, $content, $message->metadata, $message->trackingId);
            }
        }

        return $messages;
    }

    private static function blocksCachePoint(ContentBlock $block): bool
    {
        return $block instanceof DocumentBlock && strtolower($block->format) !== 'pdf';
    }

    /**
     * @param string|list<ContentBlock>|null $systemPrompt
     * @return list<array<string, mixed>>
     */
    private static function formatSystemPrompt(string|array|null $systemPrompt, bool $takesPoints, ?CacheConfig $cache): array
    {
        $blocks = is_string($systemPrompt) ? [new TextBlock($systemPrompt)] : ($systemPrompt ?? []);
        $content = [];
        $placed = false;
        foreach ($blocks as $block) {
            if ($block instanceof TextBlock) {
                $content[] = ['type' => 'text', 'text' => $block->text];
            } elseif ($takesPoints && $block instanceof CachePointBlock) {
                $placed = true;
                $last = array_key_last($content);
                if ($last !== null) {
                    $ttl = $block->ttl ?? $cache?->ttlForSystem();
                    $content[$last]['cache_control'] = (new CacheConfig())->toAnthropicCacheControl($ttl);
                }
            }
        }

        if ($content === []) {
            return [];
        }
        if ($takesPoints && !$placed && $cache !== null && $cache->systemPromptTtl !== false) {
            $content[array_key_last($content)]['cache_control'] = (new CacheConfig())->toAnthropicCacheControl($cache->ttlForSystem());
        }

        return [[
            'role' => 'system',
            'content' => !$takesPoints && is_string($systemPrompt) ? $systemPrompt : $content,
        ]];
    }

    /** @param list<array<string, mixed>> $formatted */
    private function appendMessageWithCachePoint(array &$formatted, Message $message, int $boundary, ?string $ttl): void
    {
        $durable = array_slice($message->content, 0, $boundary);
        $tail = array_slice($message->content, $boundary);
        if (array_any($tail, static fn(ContentBlock $block): bool => $block instanceof ToolResultBlock)) {
            $durableIds = [];
            foreach ($durable as $block) {
                if ($block instanceof ToolResultBlock) {
                    $durableIds[$block->toolUseId] = true;
                }
            }
            $wire = parent::formatMessages([$message], null);
            self::markLastPart($wire, $ttl, $durableIds);
            array_push($formatted, ...$wire);
            return;
        }

        $before = parent::formatMessages([new Message($message->role, $durable)], null);
        if (!self::markLastPart($before, $ttl)) {
            self::markLastPart($formatted, $ttl);
        }
        $after = parent::formatMessages([new Message($message->role, $tail)], null);
        $last = array_key_last($before);
        if ($last !== null && ($before[$last]['role'] ?? null) === 'user' && ($after[0]['role'] ?? null) === 'user') {
            $before[$last]['content'] = [...self::wireParts($before[$last]), ...self::wireParts($after[0])];
            array_shift($after);
        }
        array_push($formatted, ...$before, ...$after);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<array-key, true>|null $toolIds
     */
    private static function markLastPart(array &$messages, ?string $ttl, ?array $toolIds = null): bool
    {
        for ($index = count($messages) - 1; $index >= 0; --$index) {
            $message = $messages[$index];
            $toolId = $message['tool_call_id'] ?? null;
            if ($toolIds !== null && (!is_string($toolId) || !isset($toolIds[$toolId]))) {
                continue;
            }
            $content = self::wireParts($message);
            if ($content === []) {
                continue;
            }
            $content[array_key_last($content)]['cache_control'] = (new CacheConfig())->toAnthropicCacheControl($ttl);
            $messages[$index]['content'] = $content;
            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $message
     * @return list<array<string, mixed>>
     */
    private static function wireParts(array $message): array
    {
        $content = $message['content'] ?? null;
        if (is_string($content) && $content !== '') {
            return [['type' => 'text', 'text' => $content]];
        }

        return is_array($content) ? array_values(array_filter($content, is_array(...))) : [];
    }

    /** @param array<string, mixed> $body */
    private static function limitCachePoints(array &$body): void
    {
        $marked = [];
        if (is_array($body['tools'] ?? null)) {
            foreach ($body['tools'] as &$tool) {
                if (is_array($tool) && isset($tool['cache_control'])) {
                    $marked[] = &$tool;
                }
            }
            unset($tool);
        }
        if (is_array($body['messages'] ?? null)) {
            foreach ($body['messages'] as &$message) {
                if (!is_array($message['content'] ?? null)) {
                    continue;
                }
                foreach ($message['content'] as &$part) {
                    if (is_array($part) && isset($part['cache_control'])) {
                        $marked[] = &$part;
                    }
                }
                unset($part);
            }
            unset($message);
        }
        for ($index = self::MAX_CACHE_POINTS - 1; $index < count($marked) - 1; ++$index) {
            unset($marked[$index]['cache_control']);
        }
    }
}
