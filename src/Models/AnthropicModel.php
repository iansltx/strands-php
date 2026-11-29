<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\ModelException;
use Strands\Memory\AwsHttpClient;
use Strands\Support\AwsServiceEndpoint;
use Strands\Messages\CachePointBlock;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\InjectedBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolReferenceBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Support\Json;
use Strands\Support\Media;

final class AnthropicModel extends Model
{
    private const CURRENT_API_VERSION = '2026-10-21';

    private const BEDROCK_API_VERSION = 'bedrock-2023-05-31';

    private const TURN_SCOPED_SYSTEM_BETA = 'mid-conversation-system-clear-at-2026-08-21';

    private const array SAMPLING_PARAMETERS = ['temperature', 'top_k', 'top_p'];

    /** @var list<string> */
    private const TEXT_DOCUMENT_FORMATS = [
        "txt",
        "md",
        "markdown",
        "csv",
        "json",
        "xml",
        "html",
        "yml",
        "yaml",
        "js",
        "ts",
        "py",
    ];

    private ClientInterface $client;
    private ?string $apiKey;
    private ?string $dropStaleThinkingModelId = null;
    private ?AwsHttpClient $bedrockClient = null;
    private ?string $bedrockEndpoint = null;
    private ?string $bedrockBearerToken = null;
    private ?UriInterface $customBaseUri = null;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = 'claude-sonnet-4-6',
        ?ClientInterface $client = null,
        array $additionalConfig = [],
        ?BedrockInvokeModelConfig $bedrock = null,
    ) {
        parent::__construct(['modelId' => $modelId] + $additionalConfig);
        if ($bedrock !== null) {
            if ($apiKey !== null) {
                throw new ConfigurationException('Bedrock InvokeModel cannot use an Anthropic API key.');
            }
            $this->apiKey = null;
            $this->client = $client ?? $this->createHttpClient();
            $this->bedrockClient = new AwsHttpClient(
                $this->client,
                $bedrock->region,
                $bedrock->accessKeyId,
                $bedrock->secretAccessKey,
                $bedrock->sessionToken,
            );
            $this->bedrockEndpoint = $bedrock->endpoint
                ?? (getenv('ANTHROPIC_BEDROCK_BASE_URL') ?: getenv('AWS_ENDPOINT_URL_BEDROCK_RUNTIME') ?: getenv('AWS_ENDPOINT_URL')
                    ?: AwsServiceEndpoint::forRegion('bedrock-runtime', $this->bedrockClient->region()));
            $this->bedrockBearerToken = $bedrock->bearerToken;
            if ($this->bedrockBearerToken === null && $bedrock->accessKeyId === null && $bedrock->secretAccessKey === null) {
                $this->bedrockBearerToken = getenv('AWS_BEARER_TOKEN_BEDROCK') ?: null;
            }

            return;
        }
        if ($apiKey === null && $client === null) {
            $key = getenv('ANTHROPIC_API_KEY');
            $apiKey = $key === false ? null : $key;
        }
        if ($apiKey === '' || ($apiKey === null && $client === null)) {
            throw new ConfigurationException(
                "Anthropic API key must be provided or set in ANTHROPIC_API_KEY.",
            );
        }
        $this->apiKey = $apiKey;
        $this->customBaseUri = $client === null ? ProviderBaseUri::fromEnvironment('ANTHROPIC_BASE_URL') : null;
        $this->client = $client ?? $this->createHttpClient((string) ($this->customBaseUri ?? 'https://api.anthropic.com'));
    }

    public function usesBedrock(): bool
    {
        return $this->bedrockClient !== null;
    }

    protected function providerCapabilities(ModelInfo $known): ModelCapabilities
    {
        return new ModelCapabilities(
            reasoningProvider: 'anthropic',
            temporaryMessages: $known->capabilities->temporaryMessages ?? false,
            serverSideSummary: $known->capabilities->serverSideSummary ?? false,
            deferredToolLoading: $known->capabilities->deferredToolLoading === 'native' ? 'native' : null,
        );
    }

    public function supportsStructuredOutput(): bool
    {
        return true;
    }

    public function negotiatesStructuredOutput(): bool
    {
        return true;
    }

    /** @param list<Message> $messages */
    public function summarize(array $messages, ?SummarizeOptions $options = null): SummarizeResult
    {
        $options ??= new SummarizeOptions();
        if (!$this->supportsCompaction() || $options->cancellationSignal?->isCancelled()) {
            return parent::summarize($messages, $options);
        }
        try {
            $compaction = $this->compact($messages, $options);
        } catch (GuzzleException | ModelException | \Amp\ByteStream\StreamException) {
            $compaction = new SummarizeResult();
        }
        if ($compaction->content !== [] && !$options->cancellationSignal?->isCancelled()) {
            return $compaction;
        }

        $fallback = parent::summarize($messages, $options);
        return new SummarizeResult(
            $fallback->content,
            $compaction->usage === null ? $fallback->usage
                : $compaction->usage->plus($fallback->usage ?? new Usage()),
        );
    }

    /** @param list<Message> $messages */
    private function compact(array $messages, SummarizeOptions $options): SummarizeResult
    {
        $body = $this->anthropicRequest(ModelRequest::prepare($this, $messages), $options->streamOptions(), $this->streamingEnabled());
        unset($body['stop_sequences'], $body['context_management']);
        $choice = $body['tool_choice'] ?? null;
        if (is_array($choice) && in_array($choice['type'] ?? null, ['any', 'tool'], true)) {
            unset($body['tool_choice']);
        }
        if (is_array($body['output_config'] ?? null)) {
            unset($body['output_config']['format']);
            if ($body['output_config'] === []) {
                unset($body['output_config']);
            }
        }
        $body['compaction'] = ['type' => 'summarize'];
        if ($options->instructions !== null && $options->instructions !== '') {
            $body['compaction']['instructions'] = $options->instructions;
        }
        $response = $this->sendRequest('/v1/messages', $this->withBeta($body, AnthropicCompaction::BETA));
        $signal = $options->cancellationSignal;
        $stream = new ProviderResponseStream($response, $signal);
        try {
            if ($this->bedrockClient !== null && $stream->isAwsEventStream()) {
                $data = AnthropicCompaction::assemble($this->bedrockEvents($stream->awsEvents()));
            } elseif ($stream->isSse()) {
                $data = AnthropicCompaction::assemble($stream->sseEvents());
            } else {
                $raw = $stream->contents();
                if ($signal?->isCancelled()) {
                    return new SummarizeResult();
                }
                $data = Json::decodeObject($raw);
                $this->throwIfProviderErrorResponse($data, 'anthropic');
            }
        } finally {
            $stream->close();
        }
        $usage = is_array($data['usage'] ?? null) && $data['usage'] !== [] ? $this->compactionUsage($data['usage']) : null;
        if (($data['stop_reason'] ?? null) === 'compaction' && is_array($data['content'] ?? null)) {
            foreach ($data['content'] as $block) {
                if (!is_array($block) || ($block['type'] ?? null) !== 'compaction' || !is_string($block['content'] ?? null) || $block['content'] === '') {
                    continue;
                }
                $signature = $block['signature'] ?? null;
                return new SummarizeResult([new SummaryBlock($block['content'], 'anthropic', is_string($signature) ? $signature : null)], $usage);
            }
        }

        return new SummarizeResult(usage: $usage);
    }

    /** @param array<string, mixed> $data */
    private function compactionUsage(array $data): Usage
    {
        $parts = $data['iterations'] ?? null;
        if (!is_array($parts) || $parts === []) {
            return $this->anthropicUsage($data);
        }
        $usage = new Usage();
        foreach ($parts as $part) {
            if (is_array($part)) {
                $usage = $usage->plus($this->anthropicUsage($part));
            }
        }

        return $usage;
    }

    private function supportsCompaction(): bool
    {
        return $this->modelInfo()->capabilities->serverSideSummary === true;
    }

    /** @param list<Message> $messages */
    public function countTokens(
        array $messages,
        ?StreamOptions $options = null,
    ): int {
        if (
            $this->bedrockClient !== null || !$this->configBool(
                "useNativeTokenCount",
                "use_native_token_count",
                false,
            )
        ) {
            return parent::countTokens($messages, $options);
        }

        try {
            $body = $this->anthropicRequest($messages, $options, false, countOnly: true);
            $body = array_intersect_key($body, array_flip(['model', 'messages', 'tools', 'tool_choice', 'system', 'extra_headers']));
            $response = $this->sendRequest("/v1/messages/count_tokens", $body);
            $data = Json::decodeObject((string) $response->getBody());

            $count = $data['input_tokens'] ?? null;
            if (is_int($count) && $count >= 0) {
                return $count;
            }
        } catch (\Throwable) {
        }

        return parent::countTokens($messages, $options);
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(
        array $messages,
        ?StreamOptions $options = null,
    ): iterable {
        if ($options?->cancellationSignal?->isCancelled()) {
            return;
        }
        $started = hrtime(true);
        if ($options?->structuredOutput === null) {
            $body = $this->anthropicRequest($messages, $options, $this->streamingEnabled());
            try {
                yield from $this->streamResponse($this->requestMessages($body), $started, $options);
            } catch (\Throwable $error) {
                throw $this->mapProviderException($error, 'anthropic');
            }
            return;
        }

        $negotiator = new StructuredOutputNegotiator(
            $this->bedrockClient === null ? 'anthropic' : 'anthropic-bedrock',
            $this,
            $options->structuredOutput,
        );
        foreach ($negotiator->attempts($options->toolChoice, $this->modelInfo()->capabilities) as $mechanism) {
            $attempt = $negotiator->options($options, $mechanism);
            $body = $this->anthropicRequest($messages, $attempt, $this->streamingEnabled());
            $body['tool_choice'] = $this->formatToolChoice($attempt);
            if ($mechanism === StructuredOutputMechanism::Forced) {
                unset($body['thinking']);
            } elseif ($mechanism === StructuredOutputMechanism::Native) {
                $output = $body['output_config'] ?? null;
                $body['output_config'] = array_replace(is_array($output) ? $output : [], [
                    'format' => ['type' => 'json_schema', 'schema' => $negotiator->nativeSchema],
                ]);
                $body['tool_choice'] = ['type' => 'none'];
            }
            $emitted = false;
            try {
                foreach ($this->streamResponse($this->requestMessages($body), $started, $attempt) as $event) {
                    $emitted = true;
                    yield $event;
                }
                return;
            } catch (\Throwable $error) {
                if ($emitted || !$negotiator->recordRejection($mechanism, $error)) {
                    throw $this->mapProviderException($error, 'anthropic');
                }
            }
        }
    }

    /** @return iterable<ModelStreamEvent> */
    private function streamResponse(ResponseInterface $response, int|float $started, ?StreamOptions $options): iterable
    {
        $signal = $options?->cancellationSignal;
        $stream = new ProviderResponseStream($response, $signal);
        try {
            if ($this->bedrockClient !== null && $stream->isAwsEventStream()) {
                yield from $this->streamAnthropicEvents($this->bedrockEvents($stream->awsEvents()), $started);
                return;
            }
            if ($stream->isSse()) {
                yield from $this->streamAnthropicEvents($stream->sseEvents(), $started);
                return;
            }
            $rawBody = $stream->contents();
            if ($signal?->isCancelled()) {
                return;
            }
            $data = Json::decodeObject($rawBody);
            $this->throwIfProviderErrorResponse($data, 'anthropic');
            yield from $this->emitAnthropicResponse($data, $started);
        } finally {
            $stream->close();
        }
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function headers(array $request = []): array
    {
        $headers = [
            "anthropic-version" => $this->defaultApiVersion(),
            "content-type" => "application/json",
        ];
        if ($this->apiKey !== null) {
            $headers['x-api-key'] = $this->apiKey;
        }
        $betas = $this->configArray("betas");
        if ($betas !== []) {
            $headers["anthropic-beta"] = implode(",", $betas);
        }
        $extraHeaders = $request["extra_headers"] ?? [];
        if (is_array($extraHeaders)) {
            foreach ($extraHeaders as $name => $value) {
                $headers[strtolower((string) $name)] = $value;
            }
        }

        return $headers;
    }

    private function defaultApiVersion(): string
    {
        $version = $this->configValue('anthropicVersion', 'anthropic_version');
        if (is_string($version)) {
            return $version;
        }
        $clientHeaders = $this->client->getConfig('headers');
        foreach (is_array($clientHeaders) ? $clientHeaders : [] as $name => $value) {
            if (strtolower((string) $name) === 'anthropic-version') {
                return self::headerVersion($value) ?? self::CURRENT_API_VERSION;
            }
        }

        return self::CURRENT_API_VERSION;
    }

    private static function headerVersion(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = end($value);
        }

        return is_string($value) ? $value : null;
    }

    /** @param array<string, mixed> $body */
    private function sendRequest(string $path, array $body): ResponseInterface
    {
        $headers = $this->headers($body);
        unset($body["extra_headers"]);
        if ($this->bedrockClient !== null && $this->bedrockEndpoint !== null) {
            return $this->sendBedrockRequest($body, $headers, $this->bedrockClient, $this->bedrockEndpoint);
        }
        $options = ["headers" => $headers, "json" => $body];
        if (($body["stream"] ?? false) === true) {
            $options["stream"] = true;
        }

        $uri = $this->customBaseUri === null ? $path : ProviderBaseUri::appendPath($this->customBaseUri, $path);

        return $this->client->request('POST', $uri, $options);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $anthropicHeaders
     */
    private function sendBedrockRequest(
        array $body,
        array $anthropicHeaders,
        AwsHttpClient $client,
        string $endpoint,
    ): ResponseInterface {
        $stream = ($body['stream'] ?? false) === true;
        $modelId = $this->modelId();
        if ($modelId === null || $modelId === '') {
            throw new ConfigurationException('Bedrock InvokeModel requires a model ID.');
        }
        $path = '/model/' . rawurlencode($modelId) . '/' . ($stream ? 'invoke-with-response-stream' : 'invoke');
        unset($body['model'], $body['stream']);
        $body['anthropic_version'] ??= self::BEDROCK_API_VERSION;
        $header = $anthropicHeaders['anthropic-beta'] ?? null;
        if (is_string($header) && $header !== '') {
            $existing = is_array($body['anthropic_beta'] ?? null) ? $body['anthropic_beta'] : [];
            $body['anthropic_beta'] = array_values(array_unique([...array_filter($existing, is_string(...)), ...explode(',', $header)]));
        }
        $serialized = Json::encode($body);
        $headers = [
            'accept' => $stream ? 'application/vnd.amazon.eventstream' : 'application/json',
        ];
        if ($stream) {
            $headers['x-amzn-bedrock-accept'] = 'application/json';
        }
        if ($this->bedrockBearerToken !== null && $this->bedrockBearerToken !== '') {
            return $this->client->request('POST', rtrim($endpoint, '/') . $path, [
                'headers' => $headers + [
                    'authorization' => 'Bearer ' . $this->bedrockBearerToken,
                    'content-type' => 'application/json',
                ],
                'body' => $serialized,
                'stream' => $stream,
            ]);
        }

        return $client->request('bedrock', $endpoint, 'POST', $path, $serialized, 'application/json', $headers, $stream);
    }

    /**
     * @param iterable<string> $events
     * @return iterable<array{event: null, data: string}>
     */
    private function bedrockEvents(iterable $events): iterable
    {
        foreach ($events as $encoded) {
            $event = Json::decodeObject($encoded);
            $bytes = $event['chunk']['bytes'] ?? null;
            if (is_string($bytes)) {
                $decoded = base64_decode($bytes, true);
                if ($decoded === false) {
                    throw new ModelException('Bedrock returned a malformed Anthropic event chunk.');
                }
                yield ['event' => null, 'data' => $decoded];
            }
        }
    }

    /** @param array<string, mixed> $body */
    private function requestMessages(array $body): ResponseInterface
    {
        try {
            return $this->sendRequest("/v1/messages", $body);
        } catch (RequestException $error) {
            $retry = $error->getResponse()?->getStatusCode() === 400 && ThinkingBinding::isError($error)
                ? $this->requestWithDropBlock($body)
                : null;
            if ($retry === null) {
                throw $error;
            }
        }

        $this->dropStaleThinkingModelId = $this->modelId();

        return $this->sendRequest("/v1/messages", $retry);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    private function requestWithDropBlock(array $request): ?array
    {
        $thinking = ThinkingBinding::withDropBlock($request["thinking"] ?? null);
        if ($thinking === null) {
            return null;
        }
        $request['thinking'] = $thinking;

        return $this->withBeta($request, ThinkingBinding::BETA);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function withBeta(array $request, string $beta): array
    {
        $configured = $this->headers($request)["anthropic-beta"] ?? null;
        if ($configured === null || $configured === "" || $configured === []) {
            $clientHeaders = $this->client->getConfig("headers");
            foreach (is_array($clientHeaders) ? $clientHeaders : [] as $name => $value) {
                if (strtolower((string) $name) === "anthropic-beta") {
                    $configured = $value;
                    break;
                }
            }
        }
        $extraHeaders = is_array($request["extra_headers"] ?? null) ? $request["extra_headers"] : [];
        foreach (array_keys($extraHeaders) as $name) {
            if (strtolower((string) $name) === "anthropic-beta") {
                unset($extraHeaders[$name]);
            }
        }
        $extraHeaders["anthropic-beta"] = ThinkingBinding::betaHeader($configured, $beta);
        $request["extra_headers"] = $extraHeaders;

        return $request;
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function anthropicRequest(
        array $messages,
        ?StreamOptions $options,
        bool $streaming,
        bool $countOnly = false,
    ): array {
        $options ??= new StreamOptions();
        $deferred = $options->deferredTools !== [] && $this->modelInfo()->capabilities->deferredToolLoading === 'native'
            ? $options->deferredTools : [];
        $messages = ToolReferences::render($messages, $options->toolSpecs, $deferred);
        $maxTokens = $countOnly ? null : $this->resolvedMaxTokens();
        $body = Json::omitNull([
            "model" => $this->modelId(),
            "max_tokens" => $maxTokens,
            "tools" => $this->formatTools($options, $deferred),
            "tool_choice" => $this->formatToolChoice($options),
            "stream" => $streaming ? true : null,
        ]);

        $cache = CacheConfig::from($this->configValue("cacheConfig", "cache_config"));
        $systemMarked = false;
        if (is_string($options->systemPrompt)) {
            $system = [["type" => "text", "text" => $options->systemPrompt]];
        } elseif (is_array($options->systemPrompt)) {
            $system = [];
            foreach ($options->systemPrompt as $block) {
                if ($block instanceof CachePointBlock) {
                    $systemMarked = $this->attachCacheControl($system, $block->ttl ?? $cache?->ttlForSystem()) || $systemMarked;
                } else {
                    $formatted = $this->formatContentBlock($block);
                    if ($formatted !== null) {
                        $system[] = $formatted;
                    }
                }
            }
        } else {
            $system = [];
        }
        if ($system !== [] && !$systemMarked && $cache !== null && $cache->systemPromptTtl !== false) {
            $this->attachCacheControl($system, $cache->ttlForSystem());
        }
        if ($system !== []) {
            $body["system"] = $cache === null && is_string($options->systemPrompt) ? $options->systemPrompt : $system;
        }

        foreach (
            [
                "temperature" => "temperature",
                "topK" => "top_k",
                "topP" => "top_p",
                "stopSequences" => "stop_sequences",
            ] as $configKey => $requestKey
        ) {
            $snakeKey = strtolower(
                (string) preg_replace("/[A-Z]/", "_\\0", $configKey),
            );
            $value = $this->configValue($configKey, $snakeKey);
            if ($value !== null) {
                $body[$requestKey] = $value;
            }
        }

        $merged = $this->requestFields($body);
        $currentApi = $this->usesCurrentApiVersion($merged);
        if ($currentApi) {
            $sampling = array_intersect(self::SAMPLING_PARAMETERS, array_keys($merged));
            if ($sampling !== []) {
                throw new ConfigurationException(
                    'Anthropic API versions from ' . self::CURRENT_API_VERSION . ' reject ' . implode(', ', $sampling)
                    . '. Remove these parameters or pin anthropicVersion to 2023-06-01.',
                );
            }
        }
        if (!array_key_exists('messages', $merged)) {
            $merged['messages'] = $this->formatMessages($messages, $options->dynamicTrailingBlocks, $currentApi, !$countOnly);
        }
        if ($maxTokens !== null) {
            $merged["max_tokens"] = $maxTokens;
        }
        // Native server tools from params are combined by formatTools rather than replacing function tools.
        if (isset($body["tools"])) {
            $merged["tools"] = $body["tools"];
        } else {
            unset($merged["tools"]);
        }

        if (($merged['messages'][0]['content'][0]['type'] ?? null) === 'compaction') {
            $merged = $this->withBeta($merged, AnthropicCompaction::BETA);
        }
        foreach (is_array($merged['messages']) ? $merged['messages'] : [] as $message) {
            if (is_array($message) && array_key_exists('clear_at', $message)) {
                $merged = $this->withBeta($merged, self::TURN_SCOPED_SYSTEM_BETA);
                break;
            }
        }
        if ($this->dropStaleThinkingModelId !== null && $this->dropStaleThinkingModelId === $this->modelId()) {
            $merged = $this->requestWithDropBlock($merged) ?? $merged;
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function requestFields(array $body): array
    {
        $merged = $this->mergeProviderRequestFields($body);
        $extra = $merged['extra_body'] ?? null;
        unset($merged['extra_body']);
        if (!is_array($extra)) {
            return $merged;
        }
        $conflicts = array_intersect(self::SAMPLING_PARAMETERS, array_keys($merged), array_keys($extra));
        if ($conflicts !== []) {
            throw new ConfigurationException(
                'Anthropic sampling parameters were set both directly and in extra_body: ' . implode(', ', $conflicts),
            );
        }

        return array_replace($merged, $extra);
    }

    /** @param array<string, mixed> $request */
    private function usesCurrentApiVersion(array $request): bool
    {
        $version = $this->bedrockClient === null
            ? self::headerVersion($this->headers($request)['anthropic-version'])
            : ($request['anthropic_version'] ?? self::BEDROCK_API_VERSION);

        return is_string($version) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $version) === 1
            && strcmp($version, self::CURRENT_API_VERSION) >= 0;
    }

    private function resolvedMaxTokens(): int
    {
        $native = $this->additionalRequestFields()['max_tokens'] ?? $this->params()['max_tokens'] ?? null;
        $maxTokens = $native ?? $this->configuredMaxTokens();
        if (!is_int($maxTokens) || $maxTokens < 1) {
            throw new ConfigurationException(sprintf(
                'Anthropic requires a positive max_tokens for %s. Configure maxTokens when the model has no known output limit.',
                $this->modelId() ?? 'the configured model',
            ));
        }

        return $maxTokens;
    }

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    private function formatMessages(array $messages, int $dynamicTrailingBlocks, bool $currentApi, bool $logSkipped): array
    {
        $messages = ModelRequest::withoutUnknownContent($messages, $dynamicTrailingBlocks);
        if ($this->supportsCompaction()) {
            $messages = AnthropicCompaction::fromLatest($messages);
        }
        $cache = CacheConfig::from($this->configValue("cacheConfig", "cache_config"));
        $lastUser = null;
        foreach ($messages as $index => $message) {
            if ($message->role === Role::User) {
                $lastUser = $index;
            }
        }
        $formatted = [];
        $skipped = new SkippedProviderContent();
        $scopedSystems = [];
        $temporary = $this->modelInfo()->capabilities->temporaryMessages === true;
        foreach ($messages as $index => $message) {
            $content = [];
            $marked = false;
            $scoped = [];
            foreach ($message->content as $block) {
                if ($block instanceof InjectedBlock) {
                    if ($temporary && $message->role === Role::User) {
                        $scoped[] = ['type' => 'text', 'text' => $block->text];
                    }
                    continue;
                }
                if ($block instanceof CachePointBlock) {
                    if ($cache === null || $cache->messagesTtl === false || ($index === $lastUser && !$marked)) {
                        $marked = $this->attachCacheControl($content, $block->ttl ?? $cache?->ttlForMessages());
                    }
                    continue;
                }
                if (SkippedProviderContent::hasLocation($block)) {
                    $skipped->add('media location sources');
                    continue;
                }
                if ($currentApi && $message->role === Role::Assistant && $block instanceof DocumentBlock) {
                    continue;
                }
                $formattedBlock = $this->formatContentBlock($block);
                if ($formattedBlock !== null) {
                    $content[] = $formattedBlock;
                } elseif ($block instanceof ReasoningBlock) {
                    $skipped->add('unsigned or incompatible reasoning blocks');
                }
            }
            if ($cache !== null && $cache->messagesTtl !== false && $index === $lastUser && !$marked) {
                $this->attachCacheControl($content, $cache->ttlForMessages(), $dynamicTrailingBlocks);
            }
            if ($content !== []) {
                if ($scoped !== []) {
                    $scopedSystems[count($formatted)] = ['role' => 'system', 'content' => $scoped, 'clear_at' => 'next_user_message'];
                }
                $formatted[] = ["role" => $message->role->value, "content" => $content];
            }
        }

        if ($logSkipped) {
            $skipped->log('Anthropic');
        }
        if ($scopedSystems === []) {
            return $formatted;
        }
        $request = [];
        foreach ($formatted as $index => $message) {
            $request[] = $message;
            if (isset($scopedSystems[$index]) && ($formatted[$index + 1]['role'] ?? null) !== 'user') {
                $request[] = $scopedSystems[$index];
            }
        }

        return $request;
    }

    /** @param list<array<string, mixed>> $blocks */
    private function attachCacheControl(array &$blocks, ?string $ttl, int $trailing = 0): bool
    {
        for ($index = count($blocks) - 1 - $trailing; $index >= 0; --$index) {
            if (in_array($blocks[$index]["type"] ?? null, ["text", "image", "document", "tool_use", "tool_result"], true)) {
                if (!isset($blocks[$index]["cache_control"])) {
                    $blocks[$index]["cache_control"] = (new CacheConfig())->toAnthropicCacheControl($ttl);
                }

                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function formatContentBlock(ContentBlock $block): ?array
    {
        if ($block instanceof SummaryBlock) {
            return $block->provider === 'anthropic' && $this->supportsCompaction()
                ? Json::omitNull(['type' => 'compaction', 'content' => $block->text, 'signature' => $block->signature])
                : ['type' => 'text', 'text' => $block->text];
        }
        if ($block instanceof ReasoningBlock) {
            $block = $block->forProvider('anthropic');
            if ($block === null) {
                return null;
            }
            if ($block->signature !== null && $block->signature !== "") {
                return ["type" => "thinking", "thinking" => $block->text ?? "", "signature" => $block->signature];
            }
            if ($block->redactedContent !== null && $block->redactedContent !== "") {
                return ["type" => "redacted_thinking", "data" => $block->redactedContent];
            }

            return null;
        }
        if ($block instanceof TextBlock) {
            return ["type" => "text", "text" => $block->text];
        }
        if ($block instanceof CitationsBlock) {
            $text = "";
            foreach ($block->content as $item) {
                $text .= $item["text"];
            }

            return ["type" => "text", "text" => $text];
        }

        if ($block instanceof JsonBlock) {
            return ["type" => "text", "text" => Json::encode($block->json)];
        }

        if ($block instanceof ImageBlock) {
            $formatted = $this->formatAnthropicImageBlock($block);
            if ($formatted !== null) {
                return $formatted;
            }
        }

        if ($block instanceof DocumentBlock) {
            $formatted = $this->formatAnthropicDocumentBlock($block);
            if ($formatted !== null) {
                return $formatted;
            }
        }

        if ($block instanceof VideoBlock) {
            return [
                "type" => "text",
                "text" => Json::encode($block->toArray()),
            ];
        }

        if ($block instanceof ToolUseBlock) {
            return [
                "type" => "tool_use",
                "id" => $block->toolUseId,
                "name" => $block->name,
                "input" => $block->input,
            ];
        }

        if ($block instanceof ToolResultBlock) {
            return Json::omitNull([
                "type" => "tool_result",
                "tool_use_id" => $block->toolUseId,
                "content" => $this->formatAnthropicToolResultContent(
                    $block->content,
                ),
                "is_error" => $block->status === "error" ? true : null,
            ]);
        }

        return ["type" => "text", "text" => Json::encode($block->toArray())];
    }

    /** @return array<string, mixed>|null */
    private function formatAnthropicImageBlock(ImageBlock $block): ?array
    {
        $types = ["jpg" => "image/jpeg", "jpeg" => "image/jpeg", "png" => "image/png", "gif" => "image/gif", "webp" => "image/webp"];
        if (!isset($types[$block->format])) {
            throw new \InvalidArgumentException("Unsupported Anthropic image format: " . $block->format);
        }
        if (isset($block->source["url"])) {
            return ["type" => "image", "source" => ["type" => "url", "url" => $block->source["url"]]];
        }
        if (!isset($block->source["bytes"])) {
            return null;
        }

        return ["type" => "image", "source" => ["type" => "base64", "media_type" => $types[$block->format],
            "data" => Media::encodeBase64($block->source["bytes"])]];
    }

    /** @return array<string, mixed>|null */
    private function formatAnthropicDocumentBlock(DocumentBlock $block): ?array
    {
        if ($block->format !== "pdf" && !in_array($block->format, self::TEXT_DOCUMENT_FORMATS, true)) {
            throw new \InvalidArgumentException("Unsupported Anthropic document format: " . $block->format);
        }
        $text = $this->anthropicDocumentText($block);
        if ($text === null && isset($block->source["bytes"]) && $block->format !== "pdf") {
            $text = $block->source["bytes"];
        }
        if ($text !== null) {
            if (preg_match('//u', $text) !== 1) {
                throw new \InvalidArgumentException("Anthropic text documents must contain valid UTF-8.");
            }
            $source = ["type" => "text", "media_type" => "text/plain", "data" => $text];
        } elseif (isset($block->source["bytes"])) {
            $source = ["type" => "base64", "media_type" => "application/pdf", "data" => Media::encodeBase64($block->source["bytes"])];
        } else {
            return null;
        }

        return Json::omitNull(["type" => "document", "title" => $block->name, "source" => $source, "citations" => $block->citations]);
    }

    private function anthropicDocumentText(DocumentBlock $block): ?string
    {
        if (
            isset($block->source["text"]) &&
            is_string($block->source["text"])
        ) {
            return $block->source["text"];
        }

        if (
            isset($block->source["content"]) &&
            is_array($block->source["content"])
        ) {
            $text = "";
            foreach ($block->source["content"] as $content) {
                if (is_array($content) && is_string($content["text"] ?? null)) {
                    $text .= $content["text"];
                }
            }

            return $text;
        }

        if (
            in_array(
                strtolower($block->format),
                self::TEXT_DOCUMENT_FORMATS,
                true,
            ) &&
            isset($block->source["bytes"]) &&
            is_string($block->source["bytes"])
        ) {
            return $block->source["bytes"];
        }

        return null;
    }

    /**
     * @param list<ContentBlock> $blocks
     * @return string|list<array<string, mixed>>
     */
    private function formatAnthropicToolResultContent(
        array $blocks,
    ): string|array {
        $content = [];
        foreach ($blocks as $block) {
            if ($block instanceof ToolReferenceBlock) {
                $content[] = ['type' => 'tool_reference', 'tool_name' => $block->name];
                continue;
            }
            if (
                $block instanceof ToolUseBlock ||
                $block instanceof ToolResultBlock
            ) {
                $content[] = [
                    "type" => "text",
                    "text" => Json::encode($block->toArray()),
                ];
                continue;
            }

            $formatted = $this->formatContentBlock($block);
            if ($formatted !== null) {
                $content[] = $formatted;
            }
        }

        if (count($content) === 1 && ($content[0]["type"] ?? null) === "text") {
            return (string) ($content[0]["text"] ?? "");
        }

        return $content;
    }

    /**
     * @param list<string> $deferred
     * @return list<array<string, mixed>>|null
     */
    private function formatTools(StreamOptions $options, array $deferred): ?array
    {
        $deferredNames = array_fill_keys($deferred, true);
        $loadable = [];
        foreach ($options->toolSpecs as $spec) {
            if (isset($deferredNames[$spec->name])) {
                $loadable[] = '- ' . $spec->name . ': ' . $spec->description;
            }
        }
        $tools = [];
        foreach ($options->toolSpecs as $spec) {
            $description = $spec->description;
            if ($spec->name === ToolReferences::LOADER && $loadable !== []) {
                $description .= "\n\nTools you can load:\n" . implode("\n", $loadable);
            }
            $tool = [
                'name' => $spec->name,
                'description' => $description,
                'input_schema' => $this->strictToolsEnabled() ? $this->strictJsonSchema($spec->inputSchema) : $spec->inputSchema,
            ];
            if (isset($deferredNames[$spec->name])) {
                $tool['defer_loading'] = true;
            }
            $tools[] = $tool;
        }
        $native = $this->configValue("anthropicTools", "anthropic_tools", []);
        $params = $this->params();
        $serverTools = array_merge(is_array($native) ? $native : [], is_array($params["tools"] ?? null) ? $params["tools"] : []);
        if ($options->toolChoice === null || $options->toolChoice->type === "auto") {
            foreach ($serverTools as $tool) {
                if (!is_array($tool) || !is_string($tool["type"] ?? null) || !is_string($tool["name"] ?? null)) {
                    throw new \InvalidArgumentException("Anthropic server tools require string type and name.");
                }
                $tools[] = $tool;
            }
        }
        $cache = CacheConfig::from($this->configValue("cacheConfig", "cache_config"));
        $legacy = $this->configValue("cacheTools", "cache_tools");
        $enabled = $cache !== null && $cache->toolsTtl !== null ? $cache->toolsTtl !== false : (bool) $legacy;
        if ($enabled) {
            for ($index = count($tools) - 1; $index >= 0; $index--) {
                if (($tools[$index]['defer_loading'] ?? false) !== true) {
                    $tools[$index]['cache_control'] = ($cache ?? new CacheConfig())->toAnthropicCacheControl($cache?->ttlForTools());
                    break;
                }
            }
        }

        return $tools === [] ? null : $tools;
    }

    /**
     * @param mixed $citations
     * @return iterable<ModelStreamEvent>
     */
    private function anthropicCitationDeltas(mixed $citations): iterable
    {
        if (!is_array($citations)) {
            return;
        }
        foreach ($citations as $citation) {
            if (!is_array($citation)) {
                continue;
            }
            $formatted = $this->formatAnthropicCitation($citation);
            if ($formatted === null) {
                continue;
            }
            yield new ModelContentBlockDeltaEvent([
                "type" => "citationsDelta",
                "citations" => [$formatted],
                "content" => [],
            ]);
        }
    }

    /**
     * @param array<string, mixed> $citation
     * @return array<string, mixed>|null
     */
    private function formatAnthropicCitation(array $citation): ?array
    {
        $formatted = [];
        $title = $citation["title"] ?? ($citation["document_title"] ?? null);
        if (is_string($title) && $title !== "") {
            $formatted["title"] = $title;
        }
        $citedText = $citation["cited_text"] ?? null;
        if (is_string($citedText) && $citedText !== "") {
            $formatted["sourceContent"] = [["text" => $citedText]];
        }
        $location = $this->anthropicCitationLocation($citation);
        if ($location !== null) {
            $formatted["location"] = $location;
        }

        return $formatted === [] ? null : $formatted;
    }

    /**
     * @param array<string, mixed> $citation
     * @return array<string, mixed>|null
     */
    private function anthropicCitationLocation(array $citation): ?array
    {
        $type = $citation["type"] ?? null;
        if ($type === "web_search_result_location") {
            $url = is_string($citation["url"] ?? null) ? $citation["url"] : "";
            $web = ["url" => $url];
            $domain = parse_url($url, PHP_URL_HOST);
            if (is_string($domain) && $domain !== "") {
                $web["domain"] = $domain;
            }

            return ["web" => $web];
        }
        if ($type === "search_result_location") {
            return [
                "searchResultLocation" => [
                    "searchResultIndex" => $this->citationInt(
                        $citation,
                        "search_result_index",
                    ),
                    "start" => $this->citationInt($citation, "start_block_index"),
                    "end" => $this->citationInt($citation, "end_block_index"),
                ],
            ];
        }
        if ($type === "char_location") {
            return [
                "documentChar" => [
                    "documentIndex" => $this->citationInt(
                        $citation,
                        "document_index",
                    ),
                    "start" => $this->citationInt($citation, "start_char_index"),
                    "end" => $this->citationInt($citation, "end_char_index"),
                ],
            ];
        }
        if ($type === "page_location") {
            return [
                "documentPage" => [
                    "documentIndex" => $this->citationInt(
                        $citation,
                        "document_index",
                    ),
                    "start" => $this->citationInt($citation, "start_page_number"),
                    "end" => $this->citationInt($citation, "end_page_number"),
                ],
            ];
        }
        if ($type === "content_block_location") {
            return [
                "documentChunk" => [
                    "documentIndex" => $this->citationInt(
                        $citation,
                        "document_index",
                    ),
                    "start" => $this->citationInt($citation, "start_block_index"),
                    "end" => $this->citationInt($citation, "end_block_index"),
                ],
            ];
        }

        return null;
    }

    /** @param array<string, mixed> $citation */
    private function citationInt(array $citation, string $key): int
    {
        $value = $citation[$key] ?? 0;

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    private function formatToolChoice(?StreamOptions $options): mixed
    {
        $toolChoice = $options?->toolChoice;
        if ($toolChoice === null) {
            return null;
        }

        return match ($toolChoice->type) {
            "auto" => ["type" => "auto"],
            "any" => ["type" => "any"],
            default => ["type" => "tool", "name" => $toolChoice->name],
        };
    }

    /**
     * @param array<string, mixed> $data
     * @return iterable<ModelStreamEvent>
     */
    private function emitAnthropicResponse(
        array $data,
        int|float $started,
    ): iterable {
        yield new ModelMessageStartEvent(Role::Assistant);
        $toolUse = false;
        foreach ($data["content"] ?? [] as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block["type"] ?? null) === "text") {
                yield new ModelContentBlockStartEvent();
                yield new ModelContentBlockDeltaEvent([
                    "type" => "textDelta",
                    "text" => (string) ($block["text"] ?? ""),
                ]);
                yield from $this->anthropicCitationDeltas($block["citations"] ?? []);
                yield new ModelContentBlockStopEvent();
            }
            if (in_array($block["type"] ?? null, ["thinking", "redacted_thinking"], true)) {
                yield new ModelContentBlockStartEvent();
                yield new ModelContentBlockDeltaEvent($this->tagSignedReasoning(Json::omitNull([
                    "type" => "reasoningContentDelta", "text" => $block["thinking"] ?? null,
                    "signature" => $block["signature"] ?? null, "redactedContent" => $block["data"] ?? null,
                ]), 'anthropic'));
                yield new ModelContentBlockStopEvent();
            }
            if (($block["type"] ?? null) === "tool_use") {
                $toolUse = true;
                yield new ModelContentBlockStartEvent([
                    "type" => "toolUseStart",
                    "name" => (string) ($block["name"] ?? ""),
                    "toolUseId" =>
                        (string) ($block["id"] ?? uniqid("tool_", true)),
                ]);
                yield new ModelContentBlockDeltaEvent([
                    "type" => "toolUseInputDelta",
                    "input" => Json::encode($block["input"] ?? []),
                ]);
                yield new ModelContentBlockStopEvent();
            }
        }

        yield new ModelMessageStopEvent(
            $toolUse
                ? StopReason::ToolUse
                : StopReason::fromProvider(
                    (string) ($data["stop_reason"] ?? "end_turn"),
                ),
            $this->extractAdditionalResponseFields($data),
        );
        if (is_array($data["usage"] ?? null)) {
            yield new ModelMetadataEvent(
                $this->anthropicUsage($data["usage"]),
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function anthropicUsage(array $data): Usage
    {
        $usage = Usage::fromProviderPayload($data);
        $cacheRead = $usage->cacheReadInputTokens ?? 0;
        $cacheWrite = $usage->cacheWriteInputTokens ?? 0;

        // Anthropic's input_tokens excludes tokens read from or written to the cache, so
        // inputTokens stays bare and the billed total is the sum of all four counters.
        // That keeps this usage on the disjoint convention shared with Bedrock, which is
        // what TelemetryUsage infers the cache convention from.
        return new Usage(
            inputTokens: $usage->inputTokens,
            outputTokens: $usage->outputTokens,
            cacheReadInputTokens: $usage->cacheReadInputTokens,
            cacheWriteInputTokens: $usage->cacheWriteInputTokens,
            providerTotalTokens: $usage->inputTokens + $usage->outputTokens + $cacheRead + $cacheWrite,
        );
    }

    /**
     * @param iterable<array{event: string|null, data: string}> $events
     * @return iterable<ModelStreamEvent>
     */
    private function streamAnthropicEvents(
        iterable $events,
        int|float $started,
    ): iterable {
        $messageStarted = false;
        $stopReason = "end_turn";
        $usageData = [];
        $toolUse = false;
        $lastPayload = [];
        $ignoredBlock = false;

        foreach ($events as $event) {
            if ($event["data"] === "[DONE]") {
                break;
            }

            $payload = Json::decodeObject($event["data"]);
            $this->throwIfProviderErrorResponse($payload, "anthropic");
            $lastPayload = $payload;
            $eventName = $event["event"] ?? (string) ($payload["type"] ?? "");

            if ($eventName === "message_start") {
                $messageStarted = true;
                yield new ModelMessageStartEvent(Role::Assistant);
                $message = is_array($payload["message"] ?? null)
                    ? $payload["message"]
                    : [];
                if (is_array($message["usage"] ?? null)) {
                    $usageData = array_replace($usageData, $message["usage"]);
                }
                continue;
            }

            if (!$messageStarted) {
                $messageStarted = true;
                yield new ModelMessageStartEvent(Role::Assistant);
            }

            if ($eventName === "content_block_start") {
                $block = is_array($payload["content_block"] ?? null)
                    ? $payload["content_block"]
                    : [];
                $ignoredBlock = !in_array($block["type"] ?? null, ["text", "thinking", "redacted_thinking", "tool_use"], true);
                if ($ignoredBlock) {
                    continue;
                }
                if (($block["type"] ?? null) === "tool_use") {
                    $toolUse = true;
                    yield new ModelContentBlockStartEvent([
                        "type" => "toolUseStart",
                        "name" => (string) ($block["name"] ?? ""),
                        "toolUseId" =>
                            (string) ($block["id"] ?? uniqid("tool_", true)),
                    ]);
                } else {
                    yield new ModelContentBlockStartEvent();
                    if (($block["type"] ?? null) === "redacted_thinking") {
                        yield new ModelContentBlockDeltaEvent($this->tagSignedReasoning([
                            "type" => "reasoningContentDelta",
                            "redactedContent" => $block["data"] ?? "",
                        ], 'anthropic'));
                    }
                }
                continue;
            }

            if ($eventName === "content_block_delta") {
                if ($ignoredBlock) {
                    continue;
                }
                $delta = is_array($payload["delta"] ?? null)
                    ? $payload["delta"]
                    : [];
                if (($delta["type"] ?? null) === "text_delta") {
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "textDelta",
                        "text" => (string) ($delta["text"] ?? ""),
                    ]);
                }
                if (in_array($delta["type"] ?? null, ["thinking_delta", "signature_delta"], true)) {
                    yield new ModelContentBlockDeltaEvent($this->tagSignedReasoning(Json::omitNull([
                        "type" => "reasoningContentDelta",
                        "text" => $delta["thinking"] ?? null,
                        "signature" => $delta["signature"] ?? null,
                    ]), 'anthropic'));
                }
                if (($delta["type"] ?? null) === "citations_delta") {
                    yield from $this->anthropicCitationDeltas([
                        $delta["citation"] ?? [],
                    ]);
                }
                if (($delta["type"] ?? null) === "input_json_delta") {
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "toolUseInputDelta",
                        "input" => (string) ($delta["partial_json"] ?? ""),
                    ]);
                }
                continue;
            }

            if ($eventName === "content_block_stop") {
                if ($ignoredBlock) {
                    $ignoredBlock = false;
                    continue;
                }
                yield new ModelContentBlockStopEvent();
                continue;
            }

            if ($eventName === "message_delta") {
                $delta = is_array($payload["delta"] ?? null)
                    ? $payload["delta"]
                    : [];
                if (isset($delta["stop_reason"])) {
                    $stopReason = (string) $delta["stop_reason"];
                }
                if (is_array($payload["usage"] ?? null)) {
                    $usageData = array_replace($usageData, $payload["usage"]);
                }
            }
        }

        if (!$messageStarted) {
            yield new ModelMessageStartEvent(Role::Assistant);
        }

        yield new ModelMessageStopEvent(
            $toolUse
                ? StopReason::ToolUse
                : StopReason::fromProvider($stopReason),
            $this->extractAdditionalResponseFields($lastPayload),
        );
        if ($usageData !== []) {
            yield new ModelMetadataEvent(
                $this->anthropicUsage($usageData),
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
            );
        }
    }
}
