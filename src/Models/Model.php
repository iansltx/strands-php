<?php

declare(strict_types=1);

namespace Strands\Models;

use Generator;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use Strands\Exceptions\ContextWindowOverflowError;
use Strands\Exceptions\MaxTokensException;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Exceptions\StructuredOutputError;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\ReasoningProviderData;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Runtime\CancellationScope;
use Strands\Support\Json;
use Strands\Tools\StructuredOutputTool;
use Strands\Tools\ToolChoice;

abstract class Model
{
    /** @var list<string> */
    private const CONTEXT_ERROR_PATTERNS = [
        "maximum context length",
        "context_length_exceeded",
        "context window",
        "context limit",
        "too many tokens",
        "prompt is too long",
        "input too long",
        "input is too long",
        "input length exceeds",
        "input length and `max_tokens` exceed context limit",
        "too many total text bytes",
        "exceeds the max_model_len",
        "context length",
        "exceed model maximum",
        "exceeds model maximum",
        "exceeded model maximum",
        "exceed customer model maximum",
        "exceeds customer model maximum",
        "exceeded customer model maximum",
        "exceeds the maximum number of tokens",
        "exceeds the available context",
        "exceeded max context length",
        "request too large",
        "max_tokens exceeded",
        "input_tokens + max_tokens",
        "input tokens + max tokens",
    ];

    /** @var list<string> */
    private const THROTTLING_ERROR_PATTERNS = [
        "rate_limit_exceeded",
        "rate limit",
        "too many requests",
        "resource_exhausted",
        "quota exceeded",
        "throttl",
        "overloaded",
    ];

    /** @param array<string, mixed> $config */
    public function __construct(protected array $config = [])
    {
    }

    /** @param array<string, mixed> $config */
    public function updateConfig(array $config): void
    {
        $this->config = array_replace($this->config, $config);
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }

    protected static function systemText(?StreamOptions $options, string $separator = ''): ?string
    {
        $system = $options?->systemPrompt;
        if (!is_array($system)) {
            return $system;
        }
        $text = array_filter($system, static fn (ContentBlock $block): bool => $block instanceof TextBlock);

        return $text === [] ? null : implode($separator, array_map(static fn (TextBlock $block): string => $block->text, $text));
    }

    protected function configValue(
        string $primaryKey,
        ?string $secondaryKey = null,
        mixed $default = null,
    ): mixed {
        if (array_key_exists($primaryKey, $this->config)) {
            return $this->config[$primaryKey];
        }

        if (
            $secondaryKey !== null &&
            array_key_exists($secondaryKey, $this->config)
        ) {
            return $this->config[$secondaryKey];
        }

        return $default;
    }

    /** @return array<string, mixed> */
    protected function configArray(
        string $primaryKey,
        ?string $secondaryKey = null,
    ): array {
        $value = $this->configValue($primaryKey, $secondaryKey, []);
        if ($value instanceof \JsonSerializable) {
            $value = $value->jsonSerialize();
        }

        return is_array($value) ? $value : [];
    }

    protected function configBool(
        string $primaryKey,
        ?string $secondaryKey = null,
        bool $default = false,
    ): bool {
        $value = $this->configValue($primaryKey, $secondaryKey, $default);

        return is_bool($value) ? $value : $default;
    }

    protected function streamingEnabled(bool $default = true): bool
    {
        return $this->configBool("streaming", "stream", $default);
    }

    protected function createHttpClient(?string $baseUri = null): Client
    {
        $options = $baseUri === null ? [] : ['base_uri' => $baseUri];
        $cooperative = $this->configValue('cooperativeHttp');
        if ($cooperative === true) {
            $options['handler'] = HandlerStack::create(new CooperativeHttpHandler());
        } elseif ($cooperative !== false) {
            $defaultHandler = Utils::chooseHandler();
            $options['handler'] = HandlerStack::create(static function (RequestInterface $request, array $options) use ($defaultHandler): PromiseInterface {
                if (CancellationScope::current() === null) {
                    return $defaultHandler($request, $options);
                }
                static $cooperativeHandler = null;
                $cooperativeHandler ??= new CooperativeHttpHandler();

                return $cooperativeHandler($request, $options);
            });
        }

        return new Client($options);
    }

    /** @return array<string, mixed> */
    protected function params(): array
    {
        return $this->configArray("params");
    }

    /** @return array<string, mixed> */
    protected function additionalRequestFields(): array
    {
        return $this->configArray(
            "additionalRequestFields",
            "additional_request_fields",
        );
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    protected function mergeProviderRequestFields(array $request): array
    {
        return array_replace(
            $request,
            $this->params(),
            $this->additionalRequestFields(),
        );
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    protected function applyOpenAICacheConfig(array $request, ?StreamOptions $options): array
    {
        $cache = CacheConfig::from($this->configValue("cacheConfig", "cache_config"));
        if ($cache === null || $this instanceof LlamaCppModel || $this instanceof WriterModel || $this instanceof LlamaApiModel) {
            return $request;
        }
        $key = $cache->resolvedCacheKey($options?->sessionId);
        if ($key !== null && $key !== "" && !array_key_exists("prompt_cache_key", $request)) {
            $request["prompt_cache_key"] = $key;
        }
        if (!$this instanceof MistralModel && in_array($cache->ttl, ["in_memory", "24h"], true) && !array_key_exists("prompt_cache_retention", $request)) {
            $request["prompt_cache_retention"] = $cache->ttl;
        }

        return $request;
    }

    public function modelId(): ?string
    {
        $modelId = $this->configValue("modelId", "model_id");

        return is_string($modelId) ? $modelId : null;
    }

    public function providerName(): ?string
    {
        return match (static::class) {
            AnthropicModel::class => $this->usesBedrock() ? 'bedrock' : 'anthropic',
            BedrockModel::class => 'bedrock',
            GeminiModel::class => 'google',
            LiteLLMModel::class => 'litellm',
            LlamaApiModel::class => 'llamaapi',
            LlamaCppModel::class => 'llamacpp',
            MistralModel::class => 'mistral',
            OllamaModel::class => 'ollama',
            SageMakerModel::class => 'sagemaker',
            WriterModel::class => 'writer',
            default => null,
        };
    }

    /** Whether requests go through an Amazon Bedrock API. */
    public function usesBedrock(): bool
    {
        return $this instanceof BedrockModel;
    }

    protected function openAIUsageProvider(ClientInterface $client): ?string
    {
        if ($this->usesBedrock()) {
            return 'bedrock';
        }
        $baseUri = $client->getConfig('base_uri');
        if ($baseUri === null) {
            return 'openai';
        }
        $host = $baseUri instanceof UriInterface ? $baseUri->getHost()
            : (is_string($baseUri) ? parse_url($baseUri, PHP_URL_HOST) : null);
        if (!is_string($host)) {
            return null;
        }
        if (strtolower($host) === 'api.openai.com') {
            return 'openai';
        }

        return preg_match('/\A(?:bedrock-mantle\.[a-z0-9-]+\.api\.aws|bedrock-runtime(?:-fips)?\.[a-z0-9-]+\.amazonaws\.com)\z/i', $host) === 1
            ? 'bedrock' : null;
    }

    public function contextWindowLimit(): ?int
    {
        return $this->modelInfo()->limits->contextWindow;
    }

    public function modelInfo(): ModelInfo
    {
        $catalog = ModelMetadata::lookup($this->modelId() ?? '');
        $override = $this->configValue('modelInfo', 'model_info');
        if (is_array($override)) {
            $override = ModelInfo::fromArray($override);
        }
        $contextWindow = $catalog?->limits->contextWindow;
        if (array_key_exists('contextWindowLimit', $this->config) || array_key_exists('context_window_limit', $this->config)) {
            $configured = $this->configValue('contextWindowLimit', 'context_window_limit');
            $contextWindow = is_int($configured) && $configured > 0 ? $configured : null;
        }
        $base = new ModelInfo(
            $catalog->capabilities ?? new ModelCapabilities(),
            new ModelLimits($contextWindow, $catalog?->limits->maxOutputTokens),
        );

        return ModelInfo::merge(
            $base,
            new ModelInfo(new ModelCapabilities(
                deferredToolLoading: $base->capabilities->deferredToolLoading === 'unsupported' ? 'unsupported' : 'stubs',
            )),
            new ModelInfo($this->providerCapabilities($base)),
            $override instanceof ModelInfo ? $override : null,
        );
    }

    protected function providerCapabilities(ModelInfo $known): ModelCapabilities
    {
        return new ModelCapabilities(
            stateful: $this->isStateful(),
            nativeStructuredOutput: $this->supportsStructuredOutput() ? true : null,
            serverSideSummary: false,
            temporaryMessages: false,
        );
    }

    /** Resolve a model-level cap. An explicitly configured null leaves the cap to the provider. */
    protected function configuredMaxTokens(): ?int
    {
        $maxTokens = $this->configValue('maxTokens', 'max_tokens', $this->modelInfo()->limits->maxOutputTokens);

        return is_int($maxTokens) && $maxTokens > 0 ? $maxTokens : null;
    }

    /**
     * @param array<string, mixed> $delta
     * @return array<string, mixed>
     */
    protected function tagSignedReasoning(array $delta, string $vendor): array
    {
        $modelId = $this->modelId();
        if ($modelId !== null && (!empty($delta['signature']) || !empty($delta['redactedContent']))) {
            $delta['providerData'] = (new ReasoningProviderData($vendor, $modelId))->jsonSerialize();
        }

        return $delta;
    }

    public function estimateUtilization(int $inputTokens): float
    {
        if ($inputTokens < 0) {
            throw new \InvalidArgumentException("Input token count cannot be negative.");
        }

        return $inputTokens / ($this->contextWindowLimit() ?? ModelMetadata::DEFAULT_CONTEXT_WINDOW_LIMIT);
    }

    /**
     * @param list<Message> $messages
     */
    public function prepareModelCall(
        array $messages,
        ?StreamOptions $options = null,
    ): void {
    }

    public function isStateful(): bool
    {
        return false;
    }

    public function supportsStructuredOutput(): bool
    {
        return false;
    }

    /** Whether a structured retry can negotiate between tool choice and native output. */
    public function negotiatesStructuredOutput(): bool
    {
        return false;
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    abstract public function stream(
        array $messages,
        ?StreamOptions $options = null,
    ): iterable;

    /** @param list<Message> $messages */
    public function summarize(array $messages, ?SummarizeOptions $options = null): SummarizeResult
    {
        return ModelSummarizer::summarize($this, $messages, $options ?? new SummarizeOptions());
    }

    /**
     * Generate and validate an output without running an agent turn or executing tools.
     *
     * @param list<Message> $messages
     * @return Generator<int, ModelStreamEvent|ContentBlock, mixed, mixed> The return value is the validated data or DTO.
     */
    public function structuredOutput(StructuredOutputRequest $request, array $messages, ?StreamOptions $options = null): Generator
    {
        $options ??= new StreamOptions();
        if ($options->cancellationSignal?->isCancelled()) {
            throw new StructuredOutputError('Structured output was cancelled.');
        }
        $this->prepareModelCall($messages, $options);
        $native = $this->supportsStructuredOutput();
        $useTool = !$native || $this->negotiatesStructuredOutput();
        if ($native) {
            $options = $options->withStructuredOutput($request);
        }
        if ($useTool) {
            $tool = new StructuredOutputTool($request->schema);
            $options = $options->withTools([$tool->spec()], ToolChoice::tool($tool->name()), []);
        }

        $trailing = $options->dynamicTrailingBlocks;
        $messages = ModelRequest::prepare($this, $messages, $trailing);
        $result = yield from $this->streamAggregated($messages, $options->withDynamicTrailingBlocks($trailing));
        if ($options->cancellationSignal?->isCancelled()) {
            throw new StructuredOutputError('Structured output was cancelled.');
        }
        if ($result->stopReason === StopReason::ToolUse && $useTool) {
            foreach ($result->message->toolUses() as $call) {
                if ($call->name === StructuredOutputTool::NAME) {
                    $output = $request->validateAndHydrate($call->input);
                    break;
                }
            }
        } elseif (in_array($result->stopReason, [StopReason::EndTurn, StopReason::StopSequence], true)) {
            $output = $request->parseMessage($result->message);
        }
        $output ??= StructuredOutputValidationResult::invalid('The model ended structured output with ' . $result->stopReason->value . '.');
        if (!$output->valid) {
            throw new StructuredOutputError($output->error ?? 'The model returned an invalid structured output.');
        }

        return $output->value;
    }

    /** @param list<Message> $messages */
    public function countTokens(
        array $messages,
        ?StreamOptions $options = null,
    ): int {
        $total = 0;
        if (is_string($options?->systemPrompt)) {
            $total += (int) ceil(strlen($options->systemPrompt) / 4);
        } elseif (is_array($options?->systemPrompt)) {
            foreach ($options->systemPrompt as $block) {
                $total += $this->estimateBlockTokens($block);
            }
        }

        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                $total += $this->estimateBlockTokens($block);
            }
        }

        $toolSpecs = $options === null ? [] : $options->toolSpecs;
        foreach ($toolSpecs as $toolSpec) {
            $total += (int) ceil(
                strlen(Json::encode($toolSpec->toArray())) / 2,
            );
        }

        return $total;
    }

    /**
     * @param list<Message> $messages
     * @return Generator<int, ModelStreamEvent|ContentBlock, mixed, StreamResult>
     */
    public function streamAggregated(
        array $messages,
        ?StreamOptions $options = null,
    ): Generator {
        $deferral = $options !== null && $options->deferredTools !== []
            ? $this->modelInfo()->capabilities->deferredToolLoading : null;
        $messages = ToolReferences::render(
            $messages,
            $options->toolSpecs ?? [],
            $deferral === 'native' ? $options->deferredTools : [],
        );
        if ($options !== null && $deferral === 'stubs') {
            $options = ToolReferences::unopenedSpecs($options, hint: true);
        }
        $messageRole = Role::Assistant;
        $contentBlocks = [];
        $accumulatedText = "";
        $accumulatedToolInput = "";
        $toolName = "";
        $toolUseId = "";
        $toolReasoningSignature = null;
        $reasoningText = null;
        $reasoningSignature = null;
        $reasoningRedacted = null;
        $reasoningProviderData = null;
        $completedReasoning = [];
        /** @var list<array<string, mixed>> $accumulatedCitations */
        $accumulatedCitations = [];
        /** @var list<array{text: string}> $accumulatedCitationContent */
        $accumulatedCitationContent = [];
        $stoppedMessage = null;
        $finalStopReason = null;
        $metadata = null;
        $redactionMessage = null;
        $toolInputError = null;

        try {
            foreach ($this->stream($messages, $options) as $event) {
                yield $event;

                if ($event instanceof ModelMessageStartEvent) {
                    $messageRole = $event->role;
                    $contentBlocks = [];
                    continue;
                }

                if ($event instanceof ModelContentBlockStartEvent) {
                    $start = $event->start;
                    $toolName = "";
                    $toolUseId = "";
                    $toolReasoningSignature = null;
                    if (($start["type"] ?? null) === "toolUseStart") {
                        $toolName = (string) $start["name"];
                        $toolUseId = (string) $start["toolUseId"];
                        $toolReasoningSignature = isset(
                            $start["reasoningSignature"],
                        )
                            ? (string) $start["reasoningSignature"]
                            : null;
                    }
                    $accumulatedToolInput = "";
                    $accumulatedText = "";
                    $reasoningText = null;
                    $reasoningSignature = null;
                    $reasoningRedacted = null;
                    $reasoningProviderData = null;
                    $completedReasoning = [];
                    $accumulatedCitations = [];
                    $accumulatedCitationContent = [];
                    continue;
                }

                if ($event instanceof ModelContentBlockDeltaEvent) {
                    $delta = $event->delta;
                    $type = $delta["type"] ?? null;
                    if ($type === "textDelta") {
                        $accumulatedText .= (string) ($delta["text"] ?? "");
                    } elseif ($type === "toolUseInputDelta") {
                        $accumulatedToolInput .=
                            (string) ($delta["input"] ?? "");
                    } elseif ($type === "reasoningContentDelta") {
                        if ($reasoningSignature !== null && (isset($delta['text']) || isset($delta['signature']))) {
                            $completedReasoning[] = new ReasoningBlock(
                                $reasoningText,
                                $reasoningSignature,
                                providerData: $reasoningProviderData,
                            );
                            $reasoningText = null;
                            $reasoningSignature = null;
                            $reasoningProviderData = null;
                        }
                        if (
                            array_key_exists("text", $delta) &&
                            $delta["text"] !== null
                        ) {
                            $reasoningText =
                                ($reasoningText ?? "") .
                                (string) $delta["text"];
                        }
                        if (
                            isset($delta["signature"]) &&
                            $delta["signature"] !== ""
                        ) {
                            $reasoningSignature = (string) $delta["signature"];
                        }
                        if (
                            array_key_exists("redactedContent", $delta) &&
                            $delta["redactedContent"] !== null
                        ) {
                            $reasoningRedacted =
                                (string) $delta["redactedContent"];
                        }
                        $reasoningProviderData = ReasoningProviderData::fromArray($delta['providerData'] ?? null)
                            ?? $reasoningProviderData;
                    } elseif ($type === "citationsDelta") {
                        $citations = $delta["citations"] ?? [];
                        if (is_array($citations)) {
                            foreach ($citations as $citation) {
                                if (is_array($citation)) {
                                    $accumulatedCitations[] = $citation;
                                }
                            }
                        }
                        $citationContent = $delta["content"] ?? [];
                        if (is_array($citationContent)) {
                            foreach ($citationContent as $item) {
                                if (
                                    is_array($item) &&
                                    is_string($item["text"] ?? null)
                                ) {
                                    $accumulatedCitationContent[] = [
                                        "text" => $item["text"],
                                    ];
                                }
                            }
                        }
                    }
                    continue;
                }

                if ($event instanceof ModelContentBlockStopEvent) {
                    $blocks = [];
                    if ($toolUseId !== "") {
                        try {
                            $input = $accumulatedToolInput === ""
                                ? []
                                : json_decode($accumulatedToolInput, true, 512, JSON_THROW_ON_ERROR);
                            $blocks[] = new ToolUseBlock(
                                $toolName,
                                $toolUseId,
                                $input,
                                $toolReasoningSignature,
                            );
                        } catch (\JsonException $exception) {
                            // A provider may report max_tokens after stopping an incomplete tool block.
                            $toolInputError = $exception;
                        }
                    }
                    if ($accumulatedCitations !== []) {
                        $citationContent = $accumulatedCitationContent;
                        if ($citationContent === [] && $accumulatedText !== "") {
                            $citationContent = [["text" => $accumulatedText]];
                        }
                        $blocks[] = new CitationsBlock($accumulatedCitations, $citationContent);
                    } elseif ($accumulatedText !== "") {
                        $blocks[] = new TextBlock($accumulatedText);
                    }
                    array_push($blocks, ...$completedReasoning);
                    if ($reasoningText !== null || $reasoningSignature !== null || ($reasoningProviderData !== null && $reasoningRedacted === null)) {
                        $blocks[] = new ReasoningBlock(
                            $reasoningText,
                            $reasoningSignature,
                            providerData: $reasoningProviderData,
                        );
                    }
                    if ($reasoningRedacted !== null) {
                        $blocks[] = new ReasoningBlock(redactedContent: $reasoningRedacted, providerData: $reasoningProviderData);
                    }
                    foreach ($blocks as $block) {
                        $contentBlocks[] = $block;
                        yield $block;
                    }
                    $toolName = "";
                    $toolUseId = "";
                    $toolReasoningSignature = null;
                    $accumulatedToolInput = "";
                    $accumulatedText = "";
                    $reasoningText = null;
                    $reasoningSignature = null;
                    $reasoningRedacted = null;
                    $reasoningProviderData = null;
                    $completedReasoning = [];
                    $accumulatedCitations = [];
                    $accumulatedCitationContent = [];
                    continue;
                }

                if ($event instanceof ModelMessageStopEvent) {
                    $stoppedMessage = new Message($messageRole, $contentBlocks);
                    $finalStopReason = $event->stopReason;
                    continue;
                }

                if ($event instanceof ModelMetadataEvent) {
                    $metadata = $event;
                    continue;
                }

                if ($event instanceof ModelRedactionEvent) {
                    if ($event->inputRedaction !== null) {
                        $redactionMessage =
                            $event->inputRedaction["replaceContent"];
                    }
                    if ($event->outputRedaction !== null) {
                        $stoppedMessage = Message::assistant(
                            $event->outputRedaction["replaceContent"],
                        );
                    }
                }
            }
        } catch (\JsonException $exception) {
            throw new ModelException(
                "Unable to parse tool use JSON: " . $exception->getMessage(),
                0,
                $exception,
            );
        } catch (ModelException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new ModelException($exception->getMessage(), 0, $exception);
        }

        if (
            !$stoppedMessage instanceof Message ||
            !$finalStopReason instanceof StopReason
        ) {
            throw new ModelException(
                "Stream ended without completing a model message.",
            );
        }

        if (
            $metadata !== null &&
            ($metadata->usage !== null || $metadata->metrics !== null)
        ) {
            $stoppedMessage = new Message(
                role: $stoppedMessage->role,
                content: $stoppedMessage->content,
                metadata: [
                    "usage" => $metadata->usage?->toArray(),
                    "metrics" => $metadata->metrics?->toArray(),
                ],
            );
        }

        if ($finalStopReason === StopReason::MaxTokens) {
            throw new MaxTokensException(
                "Model reached maximum token limit.",
                $stoppedMessage,
            );
        }

        if ($toolInputError !== null) {
            throw new ModelException("Unable to parse tool use JSON: " . $toolInputError->getMessage(), 0, $toolInputError);
        }

        return new StreamResult(
            message: $stoppedMessage,
            stopReason: $finalStopReason,
            metadata: $metadata,
            redaction: $redactionMessage !== null
                ? ["userMessage" => $redactionMessage]
                : null,
        );
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    protected function strictJsonSchema(array $schema): array
    {
        if (
            ($schema["type"] ?? null) === "object" ||
            isset($schema["properties"])
        ) {
            $schema["additionalProperties"] ??= false;
        }

        foreach (["properties", "definitions", "\$defs"] as $mapKey) {
            if (!is_array($schema[$mapKey] ?? null)) {
                continue;
            }

            foreach ($schema[$mapKey] as $key => $subSchema) {
                if (is_array($subSchema)) {
                    /** @var array<string, mixed> $subSchema */
                    $schema[$mapKey][$key] = $this->strictJsonSchema(
                        $subSchema,
                    );
                }
            }
        }

        if (is_array($schema["items"] ?? null)) {
            /** @var array<string, mixed> $items */
            $items = $schema["items"];
            $schema["items"] = $this->strictJsonSchema($items);
        }

        foreach (["anyOf", "oneOf", "allOf"] as $listKey) {
            if (!is_array($schema[$listKey] ?? null)) {
                continue;
            }

            foreach ($schema[$listKey] as $index => $subSchema) {
                if (is_array($subSchema)) {
                    /** @var array<string, mixed> $subSchema */
                    $schema[$listKey][$index] = $this->strictJsonSchema(
                        $subSchema,
                    );
                }
            }
        }

        return $schema;
    }

    protected function strictToolsEnabled(): bool
    {
        return $this->configBool("strictTools", "strict_tools", false);
    }

    protected function mapProviderException(
        \Throwable $exception,
        string $provider,
    ): ModelException {
        if ($exception instanceof ModelException) {
            return $exception;
        }

        $statusCode = null;
        $body = null;
        if ($exception instanceof \GuzzleHttp\Exception\RequestException) {
            $response = $exception->getResponse();
            if ($response !== null) {
                $statusCode = $response->getStatusCode();
                $body = (string) $response->getBody();
            }
        }

        return $this->providerExceptionFor(
            $provider,
            $this->providerErrorMessage($exception->getMessage(), $body),
            $statusCode,
            $body,
            $exception,
        );
    }

    /** @param array<string, mixed> $data */
    protected function throwIfProviderErrorResponse(
        array $data,
        string $provider,
    ): void {
        if (!array_key_exists("error", $data)) {
            return;
        }

        $encoded = json_encode($data);
        $body = is_string($encoded) ? $encoded : null;

        throw $this->providerExceptionFor(
            $provider,
            $this->providerErrorMessage(
                "Model provider returned an error.",
                $body,
            ),
            null,
            $body,
            null,
        );
    }

    private function providerExceptionFor(
        string $provider,
        string $message,
        ?int $statusCode,
        ?string $body,
        ?\Throwable $previous,
    ): ModelException {
        $message =
            trim($message) === "" ? "Model provider request failed." : $message;
        $kind = $this->classifyProviderError(
            $provider,
            $message,
            $statusCode,
            $body,
        );

        return match ($kind) {
            "contextOverflow" => new ContextWindowOverflowError(
                $message,
                0,
                $previous,
            ),
            "throttling" => new ModelThrottledError($message, 0, $previous),
            default => new ModelException($message, 0, $previous),
        };
    }

    private function classifyProviderError(
        string $provider,
        string $message,
        ?int $statusCode,
        ?string $body,
    ): ?string {
        $provider = strtolower($provider);
        $status = $this->providerErrorStatus($body);
        $text = strtolower($provider . " " . $message . " " . ($body ?? ""));

        if (
            $statusCode === 429 ||
            in_array($status, ["RESOURCE_EXHAUSTED", "UNAVAILABLE"], true) ||
            ($provider === "anthropic" && $statusCode === 529)
        ) {
            return "throttling";
        }

        if ($this->matchesAny($text, self::CONTEXT_ERROR_PATTERNS)) {
            return "contextOverflow";
        }

        if ($this->matchesAny($text, self::THROTTLING_ERROR_PATTERNS)) {
            return "throttling";
        }

        return null;
    }

    private function providerErrorMessage(
        string $fallback,
        ?string $body,
    ): string {
        $details = $this->providerErrorDetails($body);
        $message = $details["message"] ?? null;
        if (is_string($message) && $message !== "") {
            return $message;
        }

        return $fallback;
    }

    private function providerErrorStatus(?string $body): ?string
    {
        $details = $this->providerErrorDetails($body);
        $status = $details["status"] ?? null;

        return is_string($status) ? strtoupper($status) : null;
    }

    /** @return array<string, mixed> */
    private function providerErrorDetails(?string $body): array
    {
        if ($body === null || trim($body) === "") {
            return [];
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return [];
        }

        $error = $decoded["error"] ?? $decoded;
        if (is_array($error)) {
            /** @var array<string, mixed> $error */
            return $error;
        }

        if (is_string($error)) {
            return ["message" => $error];
        }

        return [];
    }

    /** @param list<string> $patterns */
    private function matchesAny(string $text, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (str_contains($text, strtolower($pattern))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>|null
     */
    protected function extractAdditionalResponseFields(array $response): ?array
    {
        $paths = $this->configValue(
            "additionalResponseFieldPaths",
            "additional_response_field_paths",
            [],
        );
        if (!is_array($paths) || $paths === []) {
            $paths = $this->configValue(
                "additionalResponseFields",
                "additional_response_fields",
                [],
            );
        }

        if (!is_array($paths) || $paths === []) {
            return null;
        }

        $fields = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                continue;
            }

            $found = false;
            $value = $this->valueAtPath($response, $path, $found);
            if ($found) {
                $fields[$path] = $value;
            }
        }

        return $fields === [] ? null : $fields;
    }

    /** @param array<string, mixed> $data */
    private function valueAtPath(array $data, string $path, bool &$found): mixed
    {
        $segments = array_values(
            array_filter(
                explode(".", trim($path, "$.")),
                static fn(string $segment): bool => $segment !== "",
            ),
        );
        $current = $data;
        foreach ($segments as $segment) {
            if (is_array($current) && array_key_exists($segment, $current)) {
                $current = $current[$segment];
                continue;
            }

            $found = false;

            return null;
        }

        $found = true;

        return $current;
    }

    private function estimateBlockTokens(ContentBlock $block): int
    {
        if ($block instanceof TextBlock || $block instanceof SummaryBlock) {
            return (int) ceil(strlen($block->text) / 4);
        }

        if ($block instanceof CitationsBlock) {
            $total = 0;
            foreach ($block->content as $item) {
                $total += (int) ceil(strlen($item["text"]) / 4);
            }

            return $total;
        }

        if ($block instanceof ToolUseBlock) {
            return (int) ceil(
                (strlen($block->name) + strlen(Json::encode($block->input))) /
                    2,
            );
        }

        if ($block instanceof ToolResultBlock) {
            $total = 0;
            foreach ($block->content as $item) {
                $total += $this->estimateBlockTokens($item);
            }

            return $total;
        }

        if ($block instanceof JsonBlock) {
            return (int) ceil(strlen(Json::encode($block->json)) / 2);
        }

        return (int) ceil(strlen(Json::encode($block->toArray())) / 4);
    }
}
