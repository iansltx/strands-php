<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Exceptions\ModelException;
use Strands\Messages\Message;

final class VercelModel extends Model
{
    /** @param array<string, mixed> $config V3 call options alongside modelId, modelInfo, maxTokens and cacheConfig. */
    public function __construct(private readonly VercelLanguageModel $provider, array $config = [])
    {
        parent::__construct($config + ['modelId' => $config['model_id'] ?? $provider->modelId()]);
    }

    public function modelId(): string
    {
        return parent::modelId() ?? $this->provider->modelId();
    }

    public function providerName(): ?string
    {
        $provider = explode('.', $this->provider->provider(), 2)[0];

        return match ($provider) {
            'amazon-bedrock' => 'bedrock',
            'google-vertex' => 'google',
            '' => null,
            default => $provider,
        };
    }

    public function usesBedrock(): bool
    {
        return $this->providerName() === 'bedrock';
    }

    protected function providerCapabilities(ModelInfo $known): ModelCapabilities
    {
        $id = strtolower($this->modelId());
        $caching = $this->usesBedrock() ? match (true) {
            BedrockCacheSupport::novaSupportsPoints($id) => 'cachePoints',
            BedrockCacheSupport::isOpenAIGpt($id), str_contains($id, 'xai.') => 'auto',
            default => null,
        } : null;

        return new ModelCapabilities(promptCaching: $caching, serverSideSummary: false, temporaryMessages: false);
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $cancellation = $options?->cancellationSignal;
        if ($cancellation?->isCancelled()) {
            return;
        }
        $trailing = $options->dynamicTrailingBlocks ?? 0;
        $messages = ModelRequest::withoutUnknownContent($messages, $trailing);
        $prompt = VercelPrompt::format($messages, $options?->systemPrompt);
        $tools = array_map(VercelPrompt::tool(...), $options->toolSpecs ?? []);
        $call = $this->config;
        unset($call['modelId'], $call['model_id'], $call['modelInfo'], $call['model_info'], $call['maxTokens'], $call['max_tokens']);
        unset($call['cacheConfig'], $call['cache_config'], $call['contextWindowLimit'], $call['context_window_limit']);
        unset($call['prompt'], $call['tools'], $call['toolChoice'], $call['abortSignal']);
        $maxTokens = $this->configValue('maxTokens', 'max_tokens');
        if (is_int($maxTokens)) {
            $call += ['maxOutputTokens' => $maxTokens];
        }
        $cache = CacheConfig::from($this->configValue('cacheConfig', 'cache_config'));
        if ($cache !== null) {
            VercelPromptCache::apply(
                $call,
                $prompt,
                $tools,
                $cache,
                explode('.', $this->provider->provider(), 2)[0],
                $this->modelId(),
                $this->modelInfo()->capabilities->promptCaching,
                $trailing,
            );
        }
        $call['prompt'] = $prompt;
        if ($options !== null) {
            $call['tools'] = $tools;
            $choice = $options->toolChoice;
            if ($choice !== null) {
                $call['toolChoice'] = match ($choice->type) {
                    'any' => ['type' => 'required'],
                    'tool' => ['type' => 'tool', 'toolName' => $choice->name],
                    default => ['type' => 'auto'],
                };
            }
        }

        $stream = new VercelStream();
        try {
            foreach ($this->provider->doStream($call, $cancellation) as $part) {
                if ($cancellation?->isCancelled()) {
                    return;
                }
                yield from $stream->accept($part);
            }
        } catch (\Throwable $exception) {
            if (!$cancellation?->isCancelled()) {
                throw $exception instanceof ModelException ? $exception : VercelStream::failure(['message' => $exception->getMessage()], $exception);
            }
        }
    }
}
