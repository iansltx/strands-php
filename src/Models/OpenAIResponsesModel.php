<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\CachePointBlock;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\ReasoningProviderData;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;
use Strands\Support\Media;

final class OpenAIResponsesModel extends Model
{
    private const string REASONING_PROVIDER = 'openai_responses';
    private const string ENCRYPTED_REASONING = 'reasoning.encrypted_content';
    private const array CACHE_LIFETIMES = ['30m', '12h'];
    private const array CACHEABLE_INPUT_TYPES = ['input_text', 'input_image', 'input_file'];

    private ClientInterface $client;
    private ?string $apiKey;
    private ?BedrockMantleConfig $bedrockMantle = null;
    private string $requestPath = '/v1/responses';
    private ?UriInterface $customBaseUri = null;
    private ?string $rejectedReasoningModelId = null;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = 'gpt-5.4',
        ?ClientInterface $client = null,
        array $additionalConfig = [],
        ?BedrockMantleConfig $bedrockMantle = null,
    ) {
        parent::__construct(["modelId" => $modelId] + $additionalConfig);
        if ($bedrockMantle !== null) {
            if ($apiKey !== null) {
                throw new ConfigurationException(
                    "bedrockMantle cannot be combined with an OpenAI API key.",
                );
            }
            $this->bedrockMantle = $bedrockMantle;
            $this->apiKey = null;
            $this->requestPath = BedrockMantle::basePath($modelId, $bedrockMantle->endpoint) . '/responses';
            $this->client = $client ?? $this->createHttpClient(BedrockMantle::origin(BedrockMantle::region($bedrockMantle), $bedrockMantle->endpoint));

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
        $this->apiKey = $apiKey;
        $this->customBaseUri = $client === null ? ProviderBaseUri::fromEnvironment('OPENAI_BASE_URL') : null;
        $this->client = $client ?? $this->createHttpClient((string) ($this->customBaseUri ?? 'https://api.openai.com'));
    }

    public function usesBedrock(): bool
    {
        return $this->bedrockMantle !== null;
    }

    public function providerName(): ?string
    {
        return $this->openAIUsageProvider($this->client);
    }

    private function bearerToken(): ?string
    {
        if ($this->bedrockMantle instanceof BedrockMantleConfig) {
            return BedrockMantle::bearerToken($this->bedrockMantle);
        }

        return $this->apiKey;
    }

    public function isStateful(): bool
    {
        return $this->configBool("stateful");
    }

    /** @param array<string, mixed> $config */
    public function updateConfig(array $config): void
    {
        // The Agent chooses history retention and context management when it is constructed.
        unset($config["stateful"]);
        parent::updateConfig($config);
        if ($this->bedrockMantle !== null && $this->modelId() !== null) {
            $this->requestPath = BedrockMantle::basePath($this->modelId(), $this->bedrockMantle->endpoint) . '/responses';
        }
    }

    public function supportsStructuredOutput(): bool
    {
        return true;
    }

    /** @param list<Message> $messages */
    public function countTokens(array $messages, ?StreamOptions $options = null): int
    {
        if ($this->configBool('useNativeTokenCount', 'use_native_token_count')) {
            try {
                $body = array_intersect_key($this->responsesRequest($messages, $options), array_flip(['model', 'input', 'instructions', 'tools']));
                $response = $this->client->request('POST', $this->requestUri('/input_tokens'), [
                    'headers' => $this->requestHeaders(),
                    'json' => $body,
                ]);
                $payload = Json::decodeObject((string) $response->getBody());
                $count = $payload['input_tokens'] ?? null;
                if (is_int($count) && $count >= 0) {
                    return $count;
                }
            } catch (\Throwable) {
            }
        }

        return parent::countTokens($messages, $options);
    }

    protected function providerCapabilities(ModelInfo $known): ModelCapabilities
    {
        return new ModelCapabilities(
            stateful: $this->isStateful(),
            nativeStructuredOutput: true,
            serverSideSummary: false,
            temporaryMessages: false,
            reasoningProvider: self::REASONING_PROVIDER,
        );
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(
        array $messages,
        ?StreamOptions $options = null,
    ): iterable {
        $signal = $options?->cancellationSignal;
        if ($signal?->isCancelled()) {
            return;
        }
        $started = hrtime(true);
        $body = $this->responsesRequest($messages, $options);
        try {
            $response = $this->requestWithReasoningFallback($body);
            $stream = new ProviderResponseStream($response, $signal);
            try {
                if ($stream->isSse()) {
                    yield from $this->streamResponsesSse($stream->sseEvents(), $started, $options);
                    return;
                }

                $rawBody = $stream->contents();
                if (!$signal?->isCancelled()) {
                    yield from $this->emitResponsesPayload(Json::decodeObject($rawBody), $started, $options);
                }
            } finally {
                $stream->close();
            }
        } catch (\Throwable $exception) {
            throw $this->mapProviderException($exception, "openai");
        }
    }

    /** @param array<string, mixed> $body */
    private function requestWithReasoningFallback(array $body): ResponseInterface
    {
        $options = ['headers' => $this->requestHeaders(), 'json' => $body];
        if (($body['stream'] ?? false) === true) {
            $options['stream'] = true;
        }
        $path = $this->requestUri();
        try {
            return $this->client->request('POST', $path, $options);
        } catch (ClientException $error) {
            $response = $error->getResponse();
            $input = $body['input'] ?? null;
            if ($response->getStatusCode() !== 400 || !is_array($input) || $this->isStateful()) {
                throw $error;
            }
            $withoutReasoning = array_values(array_filter(
                $input,
                static fn(mixed $item): bool => !is_array($item) || ($item['type'] ?? null) !== 'reasoning',
            ));
            $message = strtolower((string) $response->getBody());
            if (count($withoutReasoning) === count($input) || (!str_contains($message, 'reasoning') && !str_contains($message, 'encrypted'))) {
                throw $error;
            }

            $this->rejectedReasoningModelId = is_string($body['model'] ?? null) ? $body['model'] : $this->modelId();
            $options['json']['input'] = $withoutReasoning;

            return $this->client->request('POST', $path, $options);
        }
    }

    private function requestUri(string $suffix = ''): string
    {
        return $this->customBaseUri === null
            ? $this->requestPath . $suffix
            : ProviderBaseUri::appendPath($this->customBaseUri, '/responses' . $suffix);
    }

    /** @return array<string, string> */
    private function requestHeaders(): array
    {
        $headers = ['Content-Type' => 'application/json'];
        $token = $this->bearerToken();
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $headers;
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function responsesRequest(
        array $messages,
        ?StreamOptions $options,
    ): array {
        $native = $this->nativeResponsesFields();
        $nativeInput = array_key_exists('input', $native);
        $modelId = is_string($native['model'] ?? null) ? $native['model'] : $this->modelId();
        $info = $modelId === $this->modelId() ? $this->modelInfo() : ModelMetadata::lookup($modelId ?? '');
        $cache = CacheConfig::from($this->configValue('cacheConfig', 'cache_config'));
        $cachePoints = $cache !== null && $info?->capabilities->promptCaching === 'cachePoints';
        $explicitCache = false;
        $input = [];
        if (!$nativeInput) {
            $skipped = new SkippedProviderContent();
            $trailing = max(0, $options->dynamicTrailingBlocks ?? 0);
            $messages = ModelRequest::withoutUnknownContent($messages, $trailing);
            if ($cachePoints && $cache->messagesTtl !== false) {
                [$input, $explicitCache] = $this->formatCacheableMessages(
                    $messages,
                    $modelId,
                    $trailing,
                    $cache->messagesTtl,
                    $skipped,
                );
            } else {
                $input = $this->formatMessages($messages, $modelId, $skipped);
            }
            $skipped->log('OpenAI Responses');
        }
        $systemPrompt = self::systemText($options);
        $body = Json::omitNull([
            "model" => $this->modelId(),
            "input" => $input,
            "tool_choice" => $this->formatToolChoice($options),
            'instructions' => $systemPrompt,
        ]);
        if (
            $systemPrompt !== null && $systemPrompt !== '' && !$this->isStateful() && !$nativeInput
            && !array_key_exists('instructions', $native) && $info?->capabilities->systemPromptPlacement === 'message'
        ) {
            unset($body['instructions']);
            $body['input'] = [['role' => 'developer', 'content' => [['type' => 'input_text', 'text' => $systemPrompt]]], ...$input];
        }

        if ($options?->structuredOutput instanceof StructuredOutputRequest) {
            $body["text"] = [
                "format" => $options->structuredOutput->openAIResponsesTextFormat(),
            ];
        }

        if ($this->streamingEnabled()) {
            $body["stream"] = true;
        }

        $serviceTier = $this->configValue("serviceTier", "service_tier");
        if ($serviceTier !== null) {
            $body["service_tier"] = $serviceTier;
        }

        $body = array_replace($body, $native);
        $tools = $this->formatTools($options);
        if ($tools !== null) {
            $nativeTools = $body['tools'] ?? [];
            $body['tools'] = array_merge(is_array($nativeTools) ? array_values($nativeTools) : [], $tools);
        }
        $body["store"] = $this->isStateful();
        $previousResponseId = $options?->modelState?->get("response_id");
        if ($this->isStateful() && is_string($previousResponseId) && $previousResponseId !== "") {
            $body["previous_response_id"] = $previousResponseId;
        } elseif (!$this->isStateful()) {
            if (array_key_exists('include', $body) && $body['include'] === null) {
                unset($body['include']);
            } else {
                $include = $body['include'] ?? [];
                if (is_array($include) && !in_array(self::ENCRYPTED_REASONING, $include, true)) {
                    $body['include'] = [...array_values($include), self::ENCRYPTED_REASONING];
                }
            }
        }

        $body = $this->applyOpenAICacheConfig($body, $options);
        $cacheDefaults = $explicitCache ? ['mode' => 'explicit'] : [];
        if ($cachePoints && in_array($cache->ttl, self::CACHE_LIFETIMES, true)) {
            $cacheDefaults['ttl'] = $cache->ttl;
        }
        $nativeCache = $body['prompt_cache_options'] ?? [];
        if ($cacheDefaults !== [] && is_array($nativeCache)) {
            $body['prompt_cache_options'] = array_replace($cacheDefaults, $nativeCache);
        }

        return $body;
    }

    /** @return array<string, mixed> */
    private function nativeResponsesFields(): array
    {
        $native = $this->mergeProviderRequestFields([]);
        $extra = $native['extra_body'] ?? null;
        if (!is_array($extra)) {
            return $native;
        }
        unset($native['extra_body']);
        if (is_array($native['prompt_cache_options'] ?? null) && is_array($extra['prompt_cache_options'] ?? null)) {
            $extra['prompt_cache_options'] = array_replace($native['prompt_cache_options'], $extra['prompt_cache_options']);
        }

        return array_replace($native, $extra);
    }

    /**
     * @param list<Message> $messages
     * @return array{list<array<string, mixed>>, bool}
     */
    private function formatCacheableMessages(
        array $messages,
        ?string $modelId,
        int $trailing,
        bool|string|null $ttl,
        SkippedProviderContent $skipped,
    ): array {
        $input = [];
        $explicit = $trailing > 0;
        $point = ['mode' => 'explicit'];
        if (is_string($ttl) && in_array($ttl, self::CACHE_LIFETIMES, true)) {
            $point['ttl'] = $ttl;
        }
        $lastIndex = array_key_last($messages);
        foreach ($messages as $index => $message) {
            $dynamic = $message->role === Role::User && $index === $lastIndex ? $trailing : 0;
            $boundary = max(0, count($message->content) - $dynamic);
            $durable = $dynamic === 0 ? $message : Message::user(array_slice($message->content, 0, $boundary));
            $items = $this->formatMessages([$durable], $modelId, $skipped);
            self::normalizeToolOutputs($items);
            if ($message->role === Role::User && self::markLastInputPart($items, $point)) {
                $explicit = true;
            }
            if ($dynamic > 0) {
                $tail = $this->formatMessages([Message::user(array_slice($message->content, $boundary))], $modelId, $skipped);
                self::normalizeToolOutputs($tail);
                self::appendDynamicContent($items, $tail);
            }
            array_push($input, ...$items);
        }

        return [$input, $explicit];
    }

    /** @param list<array<string, mixed>> $items */
    private static function normalizeToolOutputs(array &$items): void
    {
        foreach ($items as &$item) {
            if (($item['type'] ?? null) === 'function_call_output' && is_string($item['output']) && $item['output'] !== '') {
                $item['output'] = [['type' => 'input_text', 'text' => $item['output']]];
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, string> $point
     */
    private static function markLastInputPart(array &$items, array $point): bool
    {
        for ($index = count($items) - 1; $index >= 0; $index--) {
            $field = ($items[$index]['type'] ?? null) === 'function_call_output' ? 'output' : 'content';
            $parts = $items[$index][$field] ?? null;
            if (!is_array($parts)) {
                continue;
            }
            foreach (array_reverse($parts, preserve_keys: true) as $partIndex => $part) {
                if (is_array($part) && in_array($part['type'] ?? null, self::CACHEABLE_INPUT_TYPES, true)) {
                    $items[$index][$field][$partIndex]['prompt_cache_breakpoint'] = $point;

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $tail
     */
    private static function appendDynamicContent(array &$items, array $tail): void
    {
        $last = array_key_last($items);
        if ($last !== null && isset($items[$last]['role'], $tail[0]['role'])) {
            $items[$last]['content'] = [...$items[$last]['content'], ...$tail[0]['content']];
            array_shift($tail);
        }
        array_push($items, ...$tail);
    }

    private function formatToolChoice(?StreamOptions $options): mixed
    {
        $toolChoice = $options?->toolChoice;
        if ($toolChoice === null) {
            return null;
        }

        return match ($toolChoice->type) {
            "auto" => "auto",
            "any" => "required",
            default => [
                "type" => "function",
                "name" => $toolChoice->name,
            ],
        };
    }

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    private function formatMessages(array $messages, ?string $modelId, SkippedProviderContent $skipped): array
    {
        $formatted = [];
        foreach ($messages as $message) {
            $parts = [];
            $toolCalls = [];
            $toolResults = [];
            $reasoning = [];
            foreach ($message->content as $block) {
                if ($block instanceof ReasoningBlock) {
                    $source = $block->providerData;
                    if (
                        !$this->isStateful() && $modelId !== $this->rejectedReasoningModelId
                        && $source?->provider === self::REASONING_PROVIDER && $source->modelId === $modelId
                    ) {
                        $reasoning[] = ['type' => 'reasoning', 'summary' => $source->data['summary'] ?? []]
                            + array_intersect_key($source->data, array_flip(['id', 'content', 'encrypted_content']));
                    } elseif (!$this->isStateful()) {
                        $skipped->add('incompatible reasoning blocks');
                    }
                    continue;
                }
                if ($block instanceof CachePointBlock) {
                    $skipped->add('cache points');
                    continue;
                }
                if (SkippedProviderContent::hasLocation($block)) {
                    $skipped->add('media location sources');
                    continue;
                }
                if ($block instanceof ToolResultBlock) {
                    $toolResults[] = [
                        "type" => "function_call_output",
                        "call_id" => $block->toolUseId,
                        "output" => $this->formatToolResultOutput($block),
                    ];
                    continue;
                }
                if ($block instanceof ToolUseBlock) {
                    $toolCalls[] = [
                        "type" => "function_call",
                        "call_id" => $block->toolUseId,
                        "name" => $block->name,
                        "arguments" => Json::encode($block->input),
                    ];
                    continue;
                }
                $part = $this->formatInputPart($block);
                if ($part !== null) {
                    $parts[] = $part;
                }
            }

            // Preserve adjacency between previous assistant calls and user tool results.
            array_push($formatted, ...$toolResults);
            if ($message->role === Role::Assistant) {
                $texts = [];
                foreach ($parts as $part) {
                    if (($part["type"] ?? null) === "input_text") {
                        $texts[] = (string) $part["text"];
                    }
                }
                $text = implode("\n", $texts);
                if ($text !== "" || $toolCalls !== []) {
                    array_push($formatted, ...$reasoning);
                }
                if ($text !== "") {
                    $formatted[] = ["role" => "assistant", "content" => $text];
                }
            } elseif ($parts !== []) {
                $formatted[] = ["role" => $message->role->value, "content" => $parts];
            }
            array_push($formatted, ...$toolCalls);
        }

        return $formatted;
    }

    /** @return array<string, mixed>|null */
    private function formatInputPart(ContentBlock $block): ?array
    {
        if ($block instanceof CachePointBlock || $block instanceof ReasoningBlock) {
            return null;
        }
        if ($block instanceof ImageBlock) {
            if (isset($block->source["location"])) {
                return null;
            }
            $url = $block->source["url"] ?? null;
            if (isset($block->source["bytes"])) {
                $url = Media::dataUrl($block->source["bytes"], Media::mimeTypeForFormat($block->format));
            }

            return is_string($url) ? ["type" => "input_image", "image_url" => $url] : null;
        }
        if ($block instanceof DocumentBlock) {
            if (isset($block->source["location"])) {
                return null;
            }
            if (isset($block->source["bytes"])) {
                $suffix = "." . $block->format;

                return [
                    "type" => "input_file",
                    "filename" => str_ends_with($block->name, $suffix) ? $block->name : $block->name . $suffix,
                    "file_data" => Media::dataUrl($block->source["bytes"], Media::mimeTypeForFormat($block->format)),
                ];
            }
            $text = $block->source["text"] ?? null;
            if ($text === null && isset($block->source["content"])) {
                $text = implode("", array_column($block->source["content"], "text"));
            }

            return is_string($text) ? ["type" => "input_text", "text" => $text] : null;
        }
        if ($block instanceof CitationsBlock) {
            return ["type" => "input_text", "text" => implode("", array_column($block->content, "text"))];
        }
        $text = match (true) {
            $block instanceof TextBlock => $block->text,
            $block instanceof JsonBlock => Json::encode($block->json),
            default => Json::encode($block->toArray()),
        };

        return ["type" => "input_text", "text" => $text];
    }

    /** @return string|list<array<string, mixed>> */
    private function formatToolResultOutput(ToolResultBlock $result): string|array
    {
        $parts = [];
        $hasMedia = false;
        foreach ($result->content as $block) {
            $part = $this->formatInputPart($block);
            if ($part !== null) {
                $parts[] = $part;
                $hasMedia = $hasMedia || ($part["type"] ?? null) !== "input_text";
            }
        }
        if ($hasMedia) {
            return $parts;
        }

        return implode("\n", array_column($parts, "text"));
    }

    /** @return list<array<string, mixed>>|null */
    private function formatTools(?StreamOptions $options): ?array
    {
        $toolSpecs = $options === null ? [] : $options->toolSpecs;
        if ($toolSpecs === []) {
            return null;
        }

        return array_map(function ($spec): array {
            $tool = [
                "type" => "function",
                "name" => $spec->name,
                "description" => $spec->description,
                "parameters" => $this->strictToolsEnabled()
                    ? $this->strictJsonSchema($spec->inputSchema)
                    : $spec->inputSchema,
            ];
            if ($this->strictToolsEnabled()) {
                $tool["strict"] = true;
            }

            return $tool;
        }, $toolSpecs);
    }

    /**
     * @param array<string, mixed> $data
     * @return iterable<ModelStreamEvent>
     */
    private function emitResponsesPayload(
        array $data,
        int|float $started,
        ?StreamOptions $options,
    ): iterable {
        $this->throwIfProviderErrorResponse($data, "openai");
        if (($data["status"] ?? null) === "failed") {
            throw new \Strands\Exceptions\ModelException("OpenAI Responses request failed.");
        }
        if ($this->isStateful() && $options?->modelState !== null && is_string($data["id"] ?? null) && $data["id"] !== "") {
            $options->modelState->set("response_id", $data["id"]);
        }

        yield new ModelMessageStartEvent(Role::Assistant);
        $toolUse = false;
        foreach ($data["output"] ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }

            if (($item["type"] ?? null) === "reasoning" && !$this->isStateful()) {
                yield from $this->emitReasoningItem($item);
            } elseif (($item["type"] ?? null) === "message") {
                foreach ($item["content"] ?? [] as $content) {
                    if (!is_array($content) || !isset($content["text"])) {
                        continue;
                    }
                    yield new ModelContentBlockStartEvent();
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "textDelta",
                        "text" => (string) $content["text"],
                    ]);
                    yield new ModelContentBlockStopEvent();
                }
            }

            if (($item["type"] ?? null) === "function_call") {
                $toolUse = true;
                yield new ModelContentBlockStartEvent([
                    "type" => "toolUseStart",
                    "name" => (string) ($item["name"] ?? ""),
                    "toolUseId" =>
                        (string) ($item["call_id"] ?? uniqid("call_", true)),
                ]);
                yield new ModelContentBlockDeltaEvent([
                    "type" => "toolUseInputDelta",
                    "input" => (string) ($item["arguments"] ?? "{}"),
                ]);
                yield new ModelContentBlockStopEvent();
            }
        }

        yield new ModelMessageStopEvent(
            $this->responseStopReason($data, $toolUse),
            $this->extractAdditionalResponseFields($data),
        );

        if (is_array($data["usage"] ?? null)) {
            yield new ModelMetadataEvent(
                Usage::fromProviderPayload($data["usage"]),
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
            );
        }
    }

    /** @param array<string, mixed> $response */
    private function responseStopReason(array $response, bool $toolUse): StopReason
    {
        // A cut-off function call must not be reported as executable tool use.
        return match ($response["incomplete_details"]["reason"] ?? null) {
            "max_output_tokens" => StopReason::MaxTokens,
            "content_filter" => StopReason::ContentFiltered,
            default => $toolUse ? StopReason::ToolUse : StopReason::EndTurn,
        };
    }

    /**
     * @param array<array-key, mixed> $item
     * @return iterable<ModelStreamEvent>
     */
    private function emitReasoningItem(array $item, bool $blockOpen = false, bool $textAlreadySent = false): iterable
    {
        $parts = ($item['content'] ?? []) ?: ($item['summary'] ?? []);
        $text = [];
        if (!$textAlreadySent && is_array($parts)) {
            foreach ($parts as $part) {
                if (is_array($part) && is_string($part['text'] ?? null)) {
                    $text[] = $part['text'];
                }
            }
        }

        $modelId = $this->modelId();
        $replay = array_filter(array_intersect_key($item, array_flip(['id', 'summary', 'content', 'encrypted_content'])));
        $providerData = $modelId !== null && (isset($replay['content']) || isset($replay['encrypted_content']))
            ? new ReasoningProviderData(self::REASONING_PROVIDER, $modelId, $replay)
            : null;
        if (!$blockOpen && $text === [] && $providerData === null) {
            return;
        }
        if (!$blockOpen) {
            yield new ModelContentBlockStartEvent();
        }
        if ($text !== []) {
            yield new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'text' => implode("\n", $text)]);
        }
        if ($providerData !== null) {
            yield new ModelContentBlockDeltaEvent([
                'type' => 'reasoningContentDelta',
                'providerData' => $providerData->jsonSerialize(),
            ]);
        }
        yield new ModelContentBlockStopEvent();
    }

    /**
     * @param iterable<array{event: ?string, data: string}> $events
     * @return iterable<ModelStreamEvent>
     */
    private function streamResponsesSse(
        iterable $events,
        int|float $started,
        ?StreamOptions $options,
    ): iterable {
        yield new ModelMessageStartEvent(Role::Assistant);
        $textOpen = false;
        $toolOpen = false;
        $toolUse = false;
        $toolArgumentDeltaEmitted = false;
        $reasoningOpen = false;
        $reasoningId = '';
        $capturedReasoning = [];
        $streamedReasoning = [];
        $usage = null;
        $completedResponse = [];

        foreach ($events as $event) {
            if ($event["data"] === "[DONE]") {
                break;
            }

            $payload = Json::decodeObject($event["data"]);
            $eventName = $event["event"] ?? (string) ($payload["type"] ?? "");
            $response = is_array($payload["response"] ?? null)
                ? $payload["response"]
                : [];
            if (
                $this->isStateful() &&
                $eventName === "response.created" &&
                $options?->modelState !== null &&
                is_string($response["id"] ?? null) &&
                $response["id"] !== ""
            ) {
                $options->modelState->set("response_id", $response["id"]);
            }

            if ($eventName === "response.failed" || $eventName === "error") {
                $failure = $eventName === "response.failed" ? $response : ["error" => $payload];
                $this->throwIfProviderErrorResponse($failure, "openai");
                throw new \Strands\Exceptions\ModelException("OpenAI Responses stream failed.");
            }
            if ($eventName === "response.incomplete") {
                $completedResponse = $response;
                if (is_array($response["usage"] ?? null)) {
                    $usage = Usage::fromProviderPayload($response["usage"]);
                }
                break;
            }

            if (in_array($eventName, ['response.reasoning_summary_text.delta', 'response.reasoning_text.delta'], true)) {
                if ($this->isStateful()) {
                    continue;
                }
                if ($textOpen || $toolOpen) {
                    yield new ModelContentBlockStopEvent();
                    $textOpen = $toolOpen = false;
                }
                $itemId = (string) ($payload['item_id'] ?? '');
                if (!$reasoningOpen || $itemId !== $reasoningId) {
                    if ($reasoningOpen) {
                        yield new ModelContentBlockStopEvent();
                    }
                    yield new ModelContentBlockStartEvent();
                    $reasoningOpen = true;
                    $reasoningId = $itemId;
                }
                $streamedReasoning[$itemId] = true;
                yield new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'text' => (string) ($payload['delta'] ?? '')]);
                continue;
            }

            $item = is_array($payload["item"] ?? null) ? $payload["item"] : [];
            if ($eventName === 'response.output_item.done' && ($item['type'] ?? null) === 'reasoning') {
                if (!$this->isStateful()) {
                    $itemId = (string) ($item['id'] ?? '');
                    if (!isset($capturedReasoning[$itemId])) {
                        $openItem = $reasoningOpen && ($reasoningId === $itemId || $reasoningId === '' || $itemId === '');
                        if (!$openItem && ($textOpen || $toolOpen || $reasoningOpen)) {
                            yield new ModelContentBlockStopEvent();
                        }
                        yield from $this->emitReasoningItem($item, $openItem, $openItem || isset($streamedReasoning[$itemId]));
                        $capturedReasoning[$itemId] = true;
                        $reasoningOpen = $textOpen = $toolOpen = false;
                    }
                }
                continue;
            }

            if ($eventName === "response.output_text.delta") {
                if ($reasoningOpen) {
                    yield new ModelContentBlockStopEvent();
                    $reasoningOpen = false;
                }
                if (!$textOpen) {
                    yield new ModelContentBlockStartEvent();
                    $textOpen = true;
                }
                yield new ModelContentBlockDeltaEvent([
                    "type" => "textDelta",
                    "text" => (string) ($payload["delta"] ?? ""),
                ]);
                continue;
            }

            if ($eventName === "response.output_text.annotation.added") {
                $annotation = is_array($payload["annotation"] ?? null)
                    ? $payload["annotation"]
                    : [];
                if (($annotation["type"] ?? null) !== "url_citation") {
                    continue;
                }
                $citation = new ModelContentBlockDeltaEvent([
                    "type" => "citationsDelta",
                    "citations" => [[
                        "title" => (string) ($annotation["title"] ?? ""),
                        "location" => [
                            "web" => [
                                "url" => (string) ($annotation["url"] ?? ""),
                            ],
                        ],
                    ]],
                    "content" => [],
                ]);
                if (!$textOpen) {
                    yield new ModelContentBlockStartEvent();
                    yield $citation;
                    yield new ModelContentBlockStopEvent();
                    continue;
                }
                yield $citation;
                continue;
            }

            if ($eventName === "response.output_text.done") {
                if ($textOpen) {
                    yield new ModelContentBlockStopEvent();
                    $textOpen = false;
                }
                continue;
            }

            if (
                $eventName === "response.output_item.added" &&
                ($item["type"] ?? null) === "function_call"
            ) {
                if ($textOpen || $reasoningOpen || $toolOpen) {
                    yield new ModelContentBlockStopEvent();
                    $textOpen = $reasoningOpen = false;
                }
                yield new ModelContentBlockStartEvent([
                    "type" => "toolUseStart",
                    "name" => (string) ($item["name"] ?? ""),
                    "toolUseId" =>
                        (string) ($item["call_id"] ?? uniqid("call_", true)),
                ]);
                $toolOpen = true;
                $toolUse = true;
                $toolArgumentDeltaEmitted = false;
                continue;
            }

            if ($eventName === "response.function_call_arguments.delta") {
                if (!$toolOpen) {
                    yield new ModelContentBlockStartEvent([
                        "type" => "toolUseStart",
                        "name" => (string) ($payload["name"] ?? ""),
                        "toolUseId" =>
                            (string) ($payload["call_id"] ??
                                uniqid("call_", true)),
                    ]);
                    $toolOpen = true;
                    $toolUse = true;
                }
                $delta = (string) ($payload["delta"] ?? "");
                if ($delta !== "") {
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "toolUseInputDelta",
                        "input" => $delta,
                    ]);
                    $toolArgumentDeltaEmitted = true;
                }
                continue;
            }

            if (
                in_array(
                    $eventName,
                    [
                        "response.function_call_arguments.done",
                        "response.output_item.done",
                    ],
                    true,
                ) &&
                $toolOpen
            ) {
                if (!$toolArgumentDeltaEmitted && isset($item["arguments"])) {
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "toolUseInputDelta",
                        "input" => (string) $item["arguments"],
                    ]);
                }
                yield new ModelContentBlockStopEvent();
                $toolOpen = false;
                continue;
            }

            if ($eventName === "response.completed") {
                $completedResponse = $response;
                if (is_array($response["usage"] ?? null)) {
                    $usage = Usage::fromProviderPayload($response["usage"]);
                }
                continue;
            }
        }

        if ($textOpen || $toolOpen) {
            yield new ModelContentBlockStopEvent();
        }
        $output = $completedResponse['output'] ?? [];
        if (!$this->isStateful() && is_array($output)) {
            foreach ($output as $item) {
                if (!is_array($item) || ($item['type'] ?? null) !== 'reasoning') {
                    continue;
                }
                $itemId = (string) ($item['id'] ?? '');
                if (isset($capturedReasoning[$itemId])) {
                    continue;
                }
                $openItem = $reasoningOpen && ($reasoningId === $itemId || $reasoningId === '' || $itemId === '');
                if ($reasoningOpen && !$openItem) {
                    yield new ModelContentBlockStopEvent();
                }
                yield from $this->emitReasoningItem($item, $openItem, $openItem || isset($streamedReasoning[$itemId]));
                $capturedReasoning[$itemId] = true;
                $reasoningOpen = false;
            }
        }
        if ($reasoningOpen) {
            yield new ModelContentBlockStopEvent();
        }

        yield new ModelMessageStopEvent(
            $this->responseStopReason($completedResponse, $toolUse),
            $this->extractAdditionalResponseFields($completedResponse),
        );
        if ($usage instanceof Usage) {
            yield new ModelMetadataEvent(
                $usage,
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
            );
        }
    }
}
