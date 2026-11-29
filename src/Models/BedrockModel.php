<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\AudioBlock;
use Strands\Messages\CachePointBlock;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\GuardContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\S3Location;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Support\Json;
use Strands\Support\Media;
use Strands\Tools\ToolSpec;

final class BedrockModel extends Model
{
    public const string DEFAULT_MODEL_ID = 'global.anthropic.claude-sonnet-4-6';

    private const int MAX_CACHE_POINTS = 4;

    private const string TOOL_RESULT_TURN_REJECTION = 'Conversation blocks and tool result blocks cannot be provided in the same turn.';

    /** @var array<string, array<string, true>> */
    private static array $cachePointRefusals = [];

    /** @var array<string, string> */
    private const VIDEO_FORMAT_ALIASES = [
        "3gp" => "three_gp",
        "3g2" => "three_gp",
        "3gpp" => "three_gp",
    ];

    /** Bedrock GuardrailConverseImageFormat values. PHP has no service model to read them from. */
    private const GUARDRAIL_IMAGE_FORMATS = ["png", "jpeg"];

    /** Models that reject all replayed reasoning text, including unsigned text. */
    private const MODELS_REJECT_REASONING_TEXT = [
        "amazon.nova-lite",
        "amazon.nova-pro",
        "google.gemma",
        "meta.llama",
        "mistral.devstral",
        "mistral.ministral",
        "mistral.mistral-large",
        "nvidia.nemotron-nano-9b",
        "nvidia.nemotron-super",
        "openai.gpt-5",
        "openai.gpt-6",
        "qwen.qwen3-235b",
        "qwen.qwen3-coder",
        "writer.palmyra",
        "xai.grok",
    ];

    private ClientInterface $client;
    private string $region;
    private string $accessKeyId;
    private string $secretAccessKey;
    private ?string $sessionToken;
    private ?string $apiKey;
    private ?GuardrailConfig $guardrail;
    private ?string $dropStaleThinkingModelId = null;
    private ?string $separateToolResultTurnsFor = null;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        string $modelId = self::DEFAULT_MODEL_ID,
        ?string $region = null,
        ?string $accessKeyId = null,
        ?string $secretAccessKey = null,
        ?string $sessionToken = null,
        ?ClientInterface $client = null,
        array $additionalConfig = [],
        ?string $apiKey = null,
    ) {
        parent::__construct(
            [
                "modelId" => $modelId,
                "useNativeTokenCount" =>
                    $additionalConfig["useNativeTokenCount"] ??
                    ($additionalConfig["use_native_token_count"] ?? true),
            ] + $additionalConfig,
        );
        $this->guardrail = self::resolveGuardrailConfig($this->config);
        $this->region = $this->validateRegion($region ?: (getenv('AWS_REGION') ?: getenv('AWS_DEFAULT_REGION') ?: 'us-west-2'));
        if ($apiKey === null) {
            $apiKey = getenv("AWS_BEARER_TOKEN_BEDROCK") !== false
                ? (string) getenv("AWS_BEARER_TOKEN_BEDROCK")
                : null;
        }
        $this->apiKey = $apiKey === "" ? null : $apiKey;
        $this->accessKeyId =
            $accessKeyId ?:
            (getenv("AWS_ACCESS_KEY_ID") !== false
                ? (string) getenv("AWS_ACCESS_KEY_ID")
                : "");
        $this->secretAccessKey =
            $secretAccessKey ?:
            (getenv("AWS_SECRET_ACCESS_KEY") !== false
                ? (string) getenv("AWS_SECRET_ACCESS_KEY")
                : "");
        $this->sessionToken =
            $sessionToken ?:
            (getenv("AWS_SESSION_TOKEN") !== false
                ? (string) getenv("AWS_SESSION_TOKEN")
                : null);
        if (
            $this->apiKey === null &&
            ($this->accessKeyId === "" || $this->secretAccessKey === "")
        ) {
            throw new ConfigurationException(
                "AWS credentials must be provided or set in AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY.",
            );
        }
        $this->client =
            $client ??
            $this->createHttpClient("https://bedrock-runtime." . $this->region . ".amazonaws.com");
    }

    /** @param array<string, mixed> $config */
    public function updateConfig(array $config): void
    {
        $updated = array_replace($this->config, $config);
        $guardrail = self::resolveGuardrailConfig($updated);
        $this->config = $updated;
        $this->guardrail = $guardrail;
    }

    protected function providerCapabilities(ModelInfo $known): ModelCapabilities
    {
        $modelId = basename($this->modelId() ?? '');

        return new ModelCapabilities(
            reasoningProvider: $this->namesAnthropic() || !str_contains($modelId, '.') ? 'anthropic' : null,
            temporaryMessages: false,
            serverSideSummary: false,
            deferredToolLoading: $this->strictToolsEnabled() ? 'unsupported' : null,
        );
    }

    public function modelInfo(): ModelInfo
    {
        $info = parent::modelInfo();
        $id = strtolower($this->modelId() ?? '');
        $caching = match (true) {
            $this->usesNovaCachePoints() => 'cachePoints',
            $this->isOpenAIGpt() => $this->canTryGptCachePoints($info) && !$this->cachePointsRefused() ? 'cachePoints' : 'auto',
            str_contains($id, 'xai.') => 'auto',
            default => null,
        };

        return $caching === null ? $info : ModelInfo::merge($info, new ModelInfo(new ModelCapabilities(promptCaching: $caching)));
    }

    private function usesNovaCachePoints(): bool
    {
        return BedrockCacheSupport::novaSupportsPoints($this->modelId() ?? '');
    }

    private function isOpenAIGpt(): bool
    {
        return BedrockCacheSupport::isOpenAIGpt($this->modelId() ?? '');
    }

    private function canTryGptCachePoints(?ModelInfo $info = null): bool
    {
        return $this->isOpenAIGpt() && ($info ?? parent::modelInfo())->capabilities->promptCaching === 'cachePoints';
    }

    private function cachePointsRefused(): bool
    {
        return isset(self::$cachePointRefusals[$this->modelId() ?? ''][$this->region]);
    }

    private function limitsCachePoints(): bool
    {
        return $this->usesNovaCachePoints() || ($this->canTryGptCachePoints() && !$this->cachePointsRefused());
    }

    public function supportsStructuredOutput(): bool
    {
        return true;
    }

    public function negotiatesStructuredOutput(): bool
    {
        return true;
    }

    private function namesAnthropic(): bool
    {
        return preg_match('/(?:^|\.)anthropic\.claude-|^claude-/i', basename($this->modelId() ?? '')) === 1;
    }

    /** @param list<Message> $messages */
    public function countTokens(
        array $messages,
        ?StreamOptions $options = null,
    ): int {
        if (
            !$this->configBool(
                "useNativeTokenCount",
                "use_native_token_count",
                true,
            )
        ) {
            return parent::countTokens($messages, $options);
        }

        try {
            $body = Json::encode([
                "input" => [
                    "converse" => $this->formatRequest($messages, $options),
                ],
            ]);
            $path =
                "/model/" .
                rawurlencode((string) $this->modelId()) .
                "/count-tokens";
            $response = $this->client->request("POST", $path, [
                "headers" => $this->signedHeaders("POST", $path, $body),
                "body" => $body,
            ]);
            $data = Json::decodeObject((string) $response->getBody());

            return (int) ($data["inputTokens"] ?? ($data["tokenCount"] ?? 0));
        } catch (\Throwable) {
            return parent::countTokens($messages, $options);
        }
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
        $path =
            "/model/" .
            rawurlencode((string) $this->modelId()) .
            ($this->streamingEnabled() ? "/converse-stream" : "/converse");
        try {
            $response = $options?->structuredOutput === null
                ? $this->converse($path, $this->formatConverseRequest($messages, $options))
                : $this->converseStructured($path, $messages, $options, $options->structuredOutput);
        } catch (RequestException $error) {
            throw $this->mapProviderException($error, "bedrock");
        }
        $stream = new ProviderResponseStream($response, $signal);
        try {
            if ($stream->isAwsEventStream()) {
                yield from $this->streamBedrockEvents($stream->awsEvents(), $started);
            } elseif ($stream->isSse()) {
                yield from $this->streamBedrockEvents($stream->ssePayloads(), $started);
            } elseif ($stream->isJsonLines()) {
                yield from $this->streamBedrockEvents($stream->jsonLines(), $started);
            } else {
                $rawBody = $stream->contents();
                if (!$signal?->isCancelled()) {
                    if (ProviderStreamDecoder::isSingleJsonDocument($rawBody)) {
                        yield from $this->emitBedrockResponse(Json::decodeObject($rawBody), $started);
                    } else {
                        yield from $this->streamBedrockEvents(ProviderStreamDecoder::jsonLines($rawBody), $started);
                    }
                }
            }
        } finally {
            $stream->close();
        }
    }

    /**
     * Build the Bedrock Converse JSON body for these messages.
     *
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    public function formatRequest(
        array $messages,
        ?StreamOptions $options = null,
    ): array {
        if ($options?->structuredOutput === null) {
            return $this->formatConverseRequest($messages, $options);
        }
        $negotiator = new StructuredOutputNegotiator('bedrock', $this, $options->structuredOutput);
        $mechanism = $negotiator->attempts($options->toolChoice, $this->modelInfo()->capabilities)[0];

        return $this->formatStructuredRequest($messages, $options, $negotiator, $mechanism);
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function formatConverseRequest(
        array $messages,
        ?StreamOptions $options = null,
    ): array {
        $options ??= new StreamOptions();
        $system = $this->formatSystem($options);
        $systemPoints = count(array_filter($system, self::isCachePoint(...)));
        $body = [
            "messages" => $this->formatMessages($messages, $options->dynamicTrailingBlocks, $systemPoints),
        ];

        if ($system !== []) {
            $body["system"] = $system;
        }

        $toolConfig = $this->formatToolConfig($messages, $options);
        if ($toolConfig !== null) {
            $body["toolConfig"] = $toolConfig;
        }

        $inferenceConfig = $this->inferenceConfig();
        if ($inferenceConfig !== []) {
            $body["inferenceConfig"] = $inferenceConfig;
        }

        $serviceTier = $this->configValue("serviceTier", "service_tier");
        if ($serviceTier !== null) {
            $body["serviceTier"] = ["type" => $serviceTier];
        }

        $additionalRequestFields = $this->additionalRequestFields();
        if ($additionalRequestFields !== []) {
            $body["additionalModelRequestFields"] = $additionalRequestFields;
        }

        $responseFieldPaths = $this->configValue(
            "additionalResponseFieldPaths",
            "additional_response_field_paths",
            [],
        );
        if (is_array($responseFieldPaths) && $responseFieldPaths !== []) {
            $body["additionalModelResponseFieldPaths"] = $responseFieldPaths;
        }

        $guardrailConfig = $this->guardrail;
        if ($guardrailConfig !== null) {
            $body["guardrailConfig"] = $guardrailConfig->toBedrock();
        }

        $additionalArgs = $this->configArray(
            "additionalArgs",
            "additional_args",
        );
        if ($additionalArgs !== []) {
            $body = array_replace($body, $additionalArgs);
        }

        if ($this->dropStaleThinkingModelId !== null && $this->dropStaleThinkingModelId === $this->modelId()) {
            $fields = $this->fieldsWithDropBlock($body["additionalModelRequestFields"] ?? null);
            if ($fields !== null) {
                $body["additionalModelRequestFields"] = $fields;
            }
        }
        if (
            $this->separateToolResultTurnsFor !== null && $this->separateToolResultTurnsFor === $this->modelId()
            && is_array($body['messages'])
        ) {
            $body['messages'] = self::separateToolResultTurns($body['messages']);
        }

        return $this->cachePointsRefused() ? self::withoutCachePoints($body) : $body;
    }

    /** @param list<Message> $messages */
    private function converseStructured(string $path, array $messages, StreamOptions $options, StructuredOutputRequest $request): ResponseInterface
    {
        $negotiator = new StructuredOutputNegotiator('bedrock', $this, $request);
        foreach ($negotiator->attempts($options->toolChoice, $this->modelInfo()->capabilities) as $mechanism) {
            try {
                return $this->converse($path, $this->formatStructuredRequest($messages, $options, $negotiator, $mechanism));
            } catch (RequestException $error) {
                if (!$negotiator->recordRejection($mechanism, $error)) {
                    throw $error;
                }
            }
        }

        throw new \LogicException('Structured output requires at least one Converse request.');
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function formatStructuredRequest(
        array $messages,
        StreamOptions $options,
        StructuredOutputNegotiator $negotiator,
        StructuredOutputMechanism $mechanism,
    ): array {
        $attempt = $negotiator->options($options, $mechanism);
        $body = $this->formatConverseRequest($messages, $attempt);
        $tools = $body['toolConfig'] ?? null;
        if (is_array($tools)) {
            $tools['toolChoice'] = $attempt->toolChoice?->toArray();
            $body['toolConfig'] = $tools;
        }
        if ($mechanism === StructuredOutputMechanism::Forced && is_array($body['additionalModelRequestFields'] ?? null)) {
            unset($body['additionalModelRequestFields']['thinking']);
        } elseif ($mechanism === StructuredOutputMechanism::Native) {
            $output = $body['outputConfig'] ?? null;
            $body['outputConfig'] = array_replace(is_array($output) ? $output : [], [
                'textFormat' => [
                    'type' => 'json_schema',
                    'structure' => ['jsonSchema' => [
                        'schema' => Json::encode($negotiator->nativeSchema),
                        'name' => $options->structuredOutput?->name,
                    ]],
                ],
            ]);
        }

        return $body;
    }

    /** @param array<string, mixed> $body */
    private function converse(string $path, array $body): ResponseInterface
    {
        $modelId = $this->modelId();
        try {
            return $this->converseWithCompatibility($path, $body);
        } catch (RequestException $error) {
            [$type, $message] = self::bedrockError($error);
            if ($type !== 'ValidationException' || !str_contains($message, self::TOOL_RESULT_TURN_REJECTION)) {
                throw $error;
            }
            $original = $body['messages'] ?? null;
            if (!is_array($original)) {
                throw $error;
            }
            $messages = self::separateToolResultTurns($original);
            if ($messages === $original) {
                throw $error;
            }
            $body['messages'] = $messages;
            $response = $this->converseWithCompatibility($path, $body);
            $this->separateToolResultTurnsFor = $modelId;

            return $response;
        }
    }

    /** @param array<string, mixed> $body */
    private function converseWithCompatibility(string $path, array $body): ResponseInterface
    {
        $modelId = $this->modelId();
        $tryCacheFallback = $this->canTryGptCachePoints();
        try {
            return $this->sendConverse($path, $body);
        } catch (RequestException $error) {
            [$type, $message] = self::bedrockError($error);
            if (
                $tryCacheFallback && $error->getResponse()?->getStatusCode() === 403
                && $type === 'AccessDeniedException' && str_contains($message, 'did not allow prompt caching')
            ) {
                $withoutPoints = self::withoutCachePoints($body);
                if ($withoutPoints !== $body) {
                    $response = $this->sendConverse($path, $withoutPoints);
                    self::$cachePointRefusals[$modelId ?? ''][$this->region] = true;

                    return $response;
                }
            }
            $retryFields = $type === 'ValidationException' && ThinkingBinding::isError($error)
                ? $this->fieldsWithDropBlock($body["additionalModelRequestFields"] ?? null)
                : null;
            if ($retryFields === null) {
                throw $error;
            }
        }

        $this->dropStaleThinkingModelId = $modelId;
        $body["additionalModelRequestFields"] = $retryFields;

        return $this->sendConverse($path, $body);
    }

    /** @return array{string, string} */
    private static function bedrockError(RequestException $error): array
    {
        $response = $error->getResponse();
        $data = json_decode((string) $response?->getBody(), true);
        $payload = is_array($data) ? $data : [];
        $details = is_array($payload['Error'] ?? null) ? $payload['Error'] : [];
        $type = $response?->getHeaderLine('x-amzn-errortype') ?: ($payload['__type'] ?? $payload['code'] ?? $details['Code'] ?? '');
        $code = is_string($type) ? explode(':', $type, 2)[0] : '';
        $namespace = strrpos($code, '#');
        $message = $payload['message'] ?? $payload['Message'] ?? $details['Message'] ?? null;

        return [$namespace === false ? $code : substr($code, $namespace + 1), is_string($message) ? $message : $error->getMessage()];
    }

    /**
     * @param array<array-key, mixed> $messages
     * @return list<mixed>
     */
    private static function separateToolResultTurns(array $messages): array
    {
        $separated = [];
        $previous = null;
        $isResult = static fn (mixed $block): bool => is_array($block) && isset($block['toolResult']);
        foreach ($messages as $message) {
            $before = $previous['content'] ?? null;
            $current = $message['content'] ?? null;
            if (
                ($previous['role'] ?? null) === 'user' && ($message['role'] ?? null) === 'user'
                && is_array($before) && $before !== [] && array_all($before, $isResult)
                && is_array($current) && $current !== [] && !array_any($current, $isResult)
            ) {
                $separated[] = ['role' => 'assistant', 'content' => [['text' => 'Tool result received.']]];
            }
            $separated[] = $message;
            $previous = $message;
        }

        return $separated;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function withoutCachePoints(array $body): array
    {
        if (is_array($body['system'] ?? null)) {
            $body['system'] = self::filterCachePoints($body['system']);
        }
        if (is_array($body['toolConfig']['tools'] ?? null)) {
            $body['toolConfig']['tools'] = self::filterCachePoints($body['toolConfig']['tools']);
        }
        if (is_array($body['messages'] ?? null)) {
            foreach ($body['messages'] as &$message) {
                if (is_array($message['content'] ?? null)) {
                    $message['content'] = self::filterCachePoints($message['content']);
                }
            }
            unset($message);
        }

        return $body;
    }

    /**
     * @param array<array-key, mixed> $blocks
     * @return list<mixed>
     */
    private static function filterCachePoints(array $blocks): array
    {
        return array_values(array_filter($blocks, static fn (mixed $block): bool => !self::isCachePoint($block)));
    }

    private static function isCachePoint(mixed $block): bool
    {
        return is_array($block) && isset($block['cachePoint']);
    }

    /** @param array<string, mixed> $body */
    private function sendConverse(string $path, array $body): ResponseInterface
    {
        $payload = Json::encode($body);
        $options = [
            "headers" => $this->signedHeaders("POST", $path, $payload),
            "body" => $payload,
        ];
        if ($this->streamingEnabled()) {
            $options["stream"] = true;
        }

        return $this->client->request("POST", $path, $options);
    }

    /** @return array<string, mixed>|null */
    private function fieldsWithDropBlock(mixed $fields): ?array
    {
        if (!is_array($fields)) {
            return null;
        }
        $thinking = ThinkingBinding::withDropBlock($fields["thinking"] ?? null);
        if ($thinking === null) {
            return null;
        }
        $betas = is_array($fields["anthropic_beta"] ?? null) ? $fields["anthropic_beta"] : [];
        if (!in_array(ThinkingBinding::BETA, $betas, true)) {
            $betas[] = ThinkingBinding::BETA;
        }
        $fields["thinking"] = $thinking;
        $fields["anthropic_beta"] = $betas;

        return $fields;
    }

    /** @return list<array<string, mixed>> */
    private function formatSystem(?StreamOptions $options): array
    {
        $system = [];
        if (is_string($options?->systemPrompt) && $options->systemPrompt !== "") {
            $system[] = ["text" => $options->systemPrompt];
        } elseif (is_array($options?->systemPrompt)) {
            foreach ($options->systemPrompt as $block) {
                $system[] = $block->toArray();
            }
        }
        $cache = $this->cacheConfig();
        $restricted = $this->limitsCachePoints();
        $ttl = $restricted ? null : $cache?->ttlForSystem();
        if (!$restricted && $cache !== null && $cache->systemPromptTtl === true && $this->automaticCachingEnabled()) {
            $legacyTools = $this->configValue("cacheTools", "cache_tools");
            $cacheTools = $cache->toolsTtl !== null ? $cache->toolsTtl !== false : (is_string($legacyTools) && $legacyTools !== "");
            $hasTools = $options !== null && $options->toolSpecs !== [];
            if ($cacheTools && $hasTools && $this->cacheToolsTtl($cache) !== $ttl) {
                $ttl = null;
            }
        }
        $hasPoint = false;
        foreach ($system as &$block) {
            if (isset($block["cachePoint"])) {
                $hasPoint = true;
                if ($restricted) {
                    unset($block['cachePoint']['ttl']);
                } elseif (empty($block["cachePoint"]["ttl"]) && $this->automaticCachingEnabled() && $ttl !== null && $ttl !== "") {
                    $block["cachePoint"]["ttl"] = $ttl;
                }
            }
        }
        unset($block);
        $legacy = $this->configValue("cachePrompt", "cache_prompt");
        if (!$hasPoint && is_string($legacy) && $legacy !== "") {
            $system[] = $this->bedrockCachePoint($legacy, $ttl);
            $hasPoint = true;
        }
        if (!$hasPoint && $system !== [] && $cache !== null && $cache->systemPromptTtl !== false && $this->automaticCachingEnabled()) {
            $system[] = $this->bedrockCachePoint($cache->type, $ttl);
        }

        return $system;
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>|null
     */
    private function formatToolConfig(array $messages, StreamOptions $options): ?array
    {
        $toolSpecs = $options->toolSpecs;
        if ($toolSpecs === []) {
            $hasToolHistory = array_any($messages, static fn (Message $message): bool => array_any(
                $message->content,
                static fn (ContentBlock $block): bool => $block instanceof ToolResultBlock || $block instanceof ToolUseBlock,
            ));
            if (!$hasToolHistory) {
                return null;
            }

            $toolSpecs = [new ToolSpec('noop', 'Ignore this placeholder tool.', ['type' => 'object', 'properties' => new \stdClass()])];
        }

        $tools = array_map(function ($spec): array {
            $toolSpec = [
                "name" => $spec->name,
                "description" => $spec->description,
                "inputSchema" => [
                    "json" => $this->strictToolsEnabled()
                        ? $this->strictJsonSchema($spec->inputSchema)
                        : $spec->inputSchema,
                ],
            ];
            if ($this->strictToolsEnabled()) {
                $toolSpec["strict"] = true;
            }

            return ["toolSpec" => $toolSpec];
        }, $toolSpecs);

        $cacheConfig = $this->cacheConfig();
        $cacheTools = $this->configValue("cacheTools", "cache_tools");
        if (!$this->limitsCachePoints()) {
            if ($cacheConfig !== null && $cacheConfig->toolsTtl !== null) {
                if ($cacheConfig->toolsTtl !== false && $this->automaticCachingEnabled()) {
                    $tools[] = $cacheConfig->toBedrockCachePoint($cacheConfig->ttlForTools());
                }
            } elseif (is_string($cacheTools) && $cacheTools !== "" && ($cacheConfig === null || $this->automaticCachingEnabled())) {
                $tools[] = $this->bedrockCachePoint($cacheTools, $this->cacheToolsTtl($cacheConfig));
            }
        }

        return [
            "tools" => $tools,
            "toolChoice" => $options->toolChoice?->toArray() ?? [
                "auto" => new \stdClass(),
            ],
        ];
    }

    private function cacheConfig(): ?CacheConfig
    {
        return CacheConfig::from(
            $this->configValue("cacheConfig", "cache_config"),
        );
    }

    private function automaticCachingEnabled(): bool
    {
        $cache = $this->cacheConfig();
        if ($cache === null || $this->cachePointsRefused()) {
            return false;
        }
        if ($cache->strategy === "anthropic") {
            return true;
        }
        $mode = $this->modelInfo()->capabilities->promptCaching;
        if ($mode !== null) {
            return $mode === 'cachePoints';
        }
        $id = strtolower($this->modelId() ?? "");

        return str_contains($id, "claude") || str_contains($id, "anthropic");
    }

    private function cacheToolsTtl(?CacheConfig $cacheConfig): ?string
    {
        $ttl = $this->configValue("cacheToolsTtl", "cache_tools_ttl");
        if (is_string($ttl)) {
            return $ttl;
        }

        return $cacheConfig?->ttlForTools();
    }

    /** @return array{cachePoint: array<string, string>} */
    private function bedrockCachePoint(string $type, ?string $ttl = null): array
    {
        $cachePoint = ["type" => $type];
        if ($ttl !== null && $ttl !== "") {
            $cachePoint["ttl"] = $ttl;
        }

        return ["cachePoint" => $cachePoint];
    }

    /** @return array<string, mixed> */
    private function inferenceConfig(): array
    {
        $maxTokens = $this->configuredMaxTokens();
        $config = $maxTokens === null ? [] : ["maxTokens" => $maxTokens];
        foreach (
            [
                "temperature" => "temperature",
                "topP" => "topP",
                "stopSequences" => "stopSequences",
            ] as $configKey => $requestKey
        ) {
            $snakeKey = strtolower(
                (string) preg_replace("/[A-Z]/", "_\\0", $configKey),
            );
            $value = $this->configValue($configKey, $snakeKey);
            if ($value !== null) {
                $config[$requestKey] = $value;
            }
        }

        return $config;
    }

    /** @param array<string, mixed> $config */
    private static function resolveGuardrailConfig(array $config): ?GuardrailConfig
    {
        $value = static function (string $key, string $alias, mixed $default = null) use ($config): mixed {
            $key = array_key_exists($key, $config) ? $key : $alias;

            return array_key_exists($key, $config) ? $config[$key] : $default;
        };
        $nested = $value('guardrailConfig', 'guardrail_config');
        if ($nested !== null) {
            return GuardrailConfig::from($nested)
                ?? throw new \InvalidArgumentException('guardrailConfig requires a guardrail identifier and version.');
        }

        $identifier = $value('guardrailId', 'guardrail_id');
        $version = $value('guardrailVersion', 'guardrail_version');
        if (in_array($identifier, [null, ''], true) && in_array($version, [null, ''], true)) {
            return null;
        }
        if (!is_string($identifier) || $identifier === '' || !is_string($version) || $version === '') {
            throw new \InvalidArgumentException('guardrail_id and guardrail_version must be set together.');
        }
        $mode = $value('guardrailStreamProcessingMode', 'guardrail_stream_processing_mode');

        return new GuardrailConfig(
            identifier: $identifier,
            version: $version,
            trace: (string) $value('guardrailTrace', 'guardrail_trace', 'enabled'),
            streamProcessingMode: is_string($mode) ? $mode : null,
            redactInput: (bool) $value('guardrailRedactInput', 'guardrail_redact_input', true),
            redactInputMessage: (string) $value(
                "guardrailRedactInputMessage",
                "guardrail_redact_input_message",
                "[Input blocked by guardrail]",
            ),
            redactOutput: (bool) $value('guardrailRedactOutput', 'guardrail_redact_output', false),
            redactOutputMessage: (string) $value(
                "guardrailRedactOutputMessage",
                "guardrail_redact_output_message",
                "[Output blocked by guardrail]",
            ),
            latestMessageOnly: (bool) $value('guardrailLatestMessage', 'guardrail_latest_message', false),
        );
    }

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    private function formatMessages(array $messages, int $dynamicTrailingBlocks = 0, int $systemCachePoints = 0): array
    {
        $messages = ModelRequest::withoutUnknownContent($messages, $dynamicTrailingBlocks);
        $formatted = [];
        $lastUserTextIndex = $this->guardrailLatestMessage()
            ? $this->findLastUserTextMessageIndex($messages)
            : null;
        foreach ($messages as $index => $message) {
            $content = [];
            foreach ($message->content as $block) {
                $formattedBlock = $this->formatBedrockBlock($block);
                if ($formattedBlock === null) {
                    continue;
                }
                if ($index === $lastUserTextIndex) {
                    $formattedBlock = $this->wrapGuardContent($formattedBlock);
                }
                $content[] = $formattedBlock;
            }
            if ($content === []) {
                continue;
            }
            $formatted[] = [
                "role" => $message->role->value,
                "content" => $content,
            ];
        }

        $this->injectMessageCachePoint($formatted, $dynamicTrailingBlocks, $systemCachePoints);

        return $formatted;
    }

    /**
     * @param list<Message> $messages
     */
    private function findLastUserTextMessageIndex(array $messages): ?int
    {
        for ($index = count($messages) - 1; $index >= 0; --$index) {
            $message = $messages[$index];
            if ($message->role !== Role::User) {
                continue;
            }
            foreach ($message->content as $block) {
                if ($block instanceof TextBlock || $block instanceof ImageBlock) {
                    return $index;
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function wrapGuardContent(array $block): array
    {
        if (is_string($block["text"] ?? null) && preg_match('/\S/u', $block["text"]) === 1) {
            return ["guardContent" => ["text" => ["text" => $block["text"]]]];
        }
        if (is_array($block["image"] ?? null)) {
            $format = $block["image"]["format"] ?? "";
            if (is_string($format) && in_array($format, self::GUARDRAIL_IMAGE_FORMATS, true)) {
                return ["guardContent" => ["image" => $block["image"]]];
            }
        }

        return $block;
    }

    /** @return array<string, mixed>|null */
    private function formatBedrockBlock(ContentBlock $block, bool $toolResult = false): ?array
    {
        if ($block instanceof TextBlock) {
            return ["text" => $block->text];
        }
        if ($block instanceof JsonBlock) {
            if ($toolResult && !$this->shouldConvertJsonToText()) {
                return ["json" => $block->json];
            }

            return ["text" => Json::encode($block->json)];
        }
        if ($block instanceof ToolUseBlock) {
            $input = $block->input;
            if (!is_array($input) || array_is_list($input)) {
                $input = new \stdClass();
            }

            return [
                "toolUse" => [
                    "toolUseId" => $block->toolUseId,
                    "name" => $block->name,
                    "input" => $input,
                ],
            ];
        }
        if ($block instanceof ToolResultBlock) {
            $content = [];
            foreach ($block->content as $item) {
                $part = $this->formatBedrockBlock($item, true);
                if ($part !== null) {
                    $content[] = $part;
                }
            }
            $result = [
                "toolUseId" => $block->toolUseId,
                "content" => $content === [] ? [["text" => ""]] : $content,
            ];
            if ($this->shouldIncludeToolResultStatus()) {
                $result["status"] = $block->status;
            }

            return ["toolResult" => $result];
        }
        if ($block instanceof ReasoningBlock) {
            $block = $block->forProvider($this->modelInfo()->capabilities->reasoningProvider);
            if ($block === null || $this->rejectsReasoningBlock($block)) {
                return null;
            }
            $reasoning = [];
            if ($block->text !== null || ($block->signature !== null && $block->signature !== "")) {
                $reasoningText = [];
                if ($block->text !== null) {
                    $reasoningText["text"] = $block->text;
                }
                if ($block->signature !== null && $block->signature !== "") {
                    $reasoningText["signature"] = $block->signature;
                }
                if ($reasoningText !== []) {
                    $reasoning["reasoningText"] = $reasoningText;
                }
            }
            if ($block->redactedContent !== null) {
                $reasoning["redactedContent"] = $block->redactedContent;
            }

            return ["reasoningContent" => $reasoning];
        }
        if ($block instanceof AudioBlock || $block instanceof ImageBlock || $block instanceof VideoBlock) {
            return $this->formatMediaBlock($block);
        }
        if ($block instanceof DocumentBlock) {
            return $this->formatDocumentBlock($block);
        }
        if ($block instanceof GuardContentBlock) {
            return $this->formatGuardContentBlock($block);
        }
        if ($block instanceof CitationsBlock) {
            return [
                "citationsContent" => $this->bedrockCitationsContent($block),
            ];
        }
        if ($block instanceof CachePointBlock) {
            $serialized = $block->toArray();

            return $this->isBedrockContentBlock($serialized) ? $serialized : null;
        }

        $serialized = $block->toArray();

        return $this->isBedrockContentBlock($serialized)
            ? $serialized
            : ["text" => Json::encode($serialized)];
    }

    private function rejectsReasoningBlock(ReasoningBlock $block): bool
    {
        $modelId = strtolower($this->modelId() ?? "");
        if (str_contains($modelId, "deepseek")) {
            return true;
        }
        if ($block->text === null && $block->signature === null) {
            return false;
        }
        $signed = $block->signature !== null && $block->signature !== "";
        if (str_contains($modelId, "anthropic") || str_contains($modelId, "claude")) {
            return !$signed;
        }
        // ARNs and bare inference profiles can hide the vendor; preserve uncertain cases.
        if (str_starts_with($modelId, "arn:") || !str_contains($modelId, ".")) {
            return false;
        }
        foreach (self::MODELS_REJECT_REASONING_TEXT as $model) {
            if (str_contains($modelId, $model)) {
                return true;
            }
        }

        return $signed;
    }

    private function shouldIncludeToolResultStatus(): bool
    {
        $include = $this->configValue(
            "includeToolResultStatus",
            "include_tool_result_status",
            "auto",
        );
        if ($include === true) {
            return true;
        }
        if ($include === false) {
            return false;
        }

        return str_contains($this->modelId() ?? "", "anthropic.claude");
    }

    private function shouldConvertJsonToText(): bool
    {
        return str_contains($this->modelId() ?? "", "amazon.nova");
    }

    private function guardrailLatestMessage(): bool
    {
        $guardrail = $this->guardrail;
        if ($guardrail instanceof GuardrailConfig) {
            return $guardrail->latestMessageOnly;
        }

        return (bool) $this->configValue(
            "guardrailLatestMessage",
            "guardrail_latest_message",
            false,
        );
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>|null
     */
    private function formatBinarySource(array $source): ?array
    {
        if (isset($source["location"])) {
            $location = $source["location"];
            if ($location instanceof S3Location) {
                $location = $location->toArray();
            }
            if (!is_array($location) || ($location["type"] ?? null) !== "s3") {
                return null;
            }
            $uri = $location["uri"] ?? null;
            if (!is_string($uri) || !str_starts_with($uri, "s3://")) {
                return null;
            }

            return [
                "s3Location" => Json::omitNull([
                    "uri" => $uri,
                    "bucketOwner" => isset($location["bucketOwner"])
                        ? (string) $location["bucketOwner"]
                        : null,
                ]),
            ];
        }
        if (isset($source["bytes"]) && is_string($source["bytes"])) {
            return ["bytes" => Media::encodeBase64($source["bytes"])];
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function formatMediaBlock(AudioBlock|ImageBlock|VideoBlock $block): ?array
    {
        $source = $this->formatBinarySource($block->source);
        if ($source === null) {
            return null;
        }
        $format = $block->format;
        $kind = "image";
        if ($block instanceof AudioBlock) {
            $kind = "audio";
        } elseif ($block instanceof VideoBlock) {
            $kind = "video";
            $format = self::VIDEO_FORMAT_ALIASES[$format] ?? $format;
        }

        return [$kind => ["format" => $format, "source" => $source]];
    }

    /** @return array<string, mixed>|null */
    private function formatDocumentBlock(DocumentBlock $block): ?array
    {
        $source = $block->source;
        if (isset($source["bytes"]) || isset($source["location"])) {
            $formattedSource = $this->formatBinarySource($source);
            if ($formattedSource === null) {
                return null;
            }
        } elseif (isset($source["text"]) || isset($source["content"])) {
            $formattedSource = [];
            if (isset($source["text"])) {
                $formattedSource["text"] = $source["text"];
            }
            if (isset($source["content"])) {
                $formattedSource["content"] = $source["content"];
            }
        } else {
            return null;
        }

        $document = [
            "name" => $block->name,
            "format" => $block->format,
            "source" => $formattedSource,
        ];
        if ($block->citations !== null) {
            $document["citations"] = ["enabled" => (bool) ($block->citations["enabled"] ?? false)];
        }
        if ($block->context !== null) {
            $document["context"] = $block->context;
        }

        return ["document" => $document];
    }

    /** @return array<string, mixed>|null */
    private function formatGuardContentBlock(GuardContentBlock $block): ?array
    {
        if ($block->text !== null) {
            $text = ["text" => $block->text["text"]];
            if (isset($block->text["qualifiers"])) {
                $text["qualifiers"] = $block->text["qualifiers"];
            }

            return ["guardContent" => ["text" => $text]];
        }
        if ($block->image === null) {
            return null;
        }
        $source = $this->formatBinarySource($block->image["source"]);
        if ($source === null) {
            return null;
        }

        return [
            "guardContent" => [
                "image" => [
                    "format" => $block->image["format"],
                    "source" => $source,
                ],
            ],
        ];
    }

    /** @param list<array<string, mixed>> $messages */
    private function injectMessageCachePoint(array &$messages, int $dynamicTrailingBlocks, int $systemCachePoints): void
    {
        $cache = $this->cacheConfig();
        if ($cache === null || $cache->messagesTtl === false || !$this->automaticCachingEnabled()) {
            return;
        }
        $lastUserIndex = null;
        foreach ($messages as $index => $message) {
            if (($message["role"] ?? null) === Role::User->value) {
                $lastUserIndex = $index;
            }
        }
        if ($lastUserIndex === null) {
            return;
        }
        foreach ($messages as $index => &$message) {
            if ($index !== $lastUserIndex && is_array($message["content"] ?? null)) {
                $message["content"] = self::filterCachePoints($message["content"]);
            }
        }
        unset($message);
        $content = $messages[$lastUserIndex]["content"] ?? [];
        if (!is_array($content) || $content === []) {
            return;
        }
        $restricted = $this->limitsCachePoints();
        $ttl = $restricted ? null : $cache->ttlForMessages();
        $placedIndex = null;
        $point = $this->bedrockCachePoint($cache->type, $ttl);
        $cleaned = [];
        foreach ($content as $block) {
            if (is_array($block) && isset($block["cachePoint"])) {
                if ($placedIndex === null) {
                    $placedIndex = count($cleaned);
                    $point = $this->bedrockCachePoint((string) ($block["cachePoint"]["type"] ?? "default"), $ttl);
                }
            } else {
                $cleaned[] = $block;
            }
        }
        if ($restricted) {
            $messages[$lastUserIndex]['content'] = $cleaned;
            $remaining = min(3, self::MAX_CACHE_POINTS - $systemCachePoints);
            if ($remaining <= 0) {
                return;
            }
            if ($placedIndex !== null) {
                $boundary = self::textBoundary($cleaned, $placedIndex);
                if ($boundary > 0) {
                    array_splice($cleaned, $boundary, 0, [$point]);
                    $messages[$lastUserIndex]['content'] = $cleaned;
                    self::injectRecentTextCachePoints($messages, $lastUserIndex - 1, 0, $remaining - 1, $point);

                    return;
                }
                $dynamicTrailingBlocks = max($dynamicTrailingBlocks, count($cleaned) - $placedIndex);
            }
            self::injectRecentTextCachePoints($messages, $lastUserIndex, $dynamicTrailingBlocks, $remaining, $point);

            return;
        }

        $boundary = $placedIndex ?? max(0, count($cleaned) - $dynamicTrailingBlocks);
        while (
            $boundary > 0 && is_array($cleaned[$boundary - 1]["document"] ?? null)
            && ($cleaned[$boundary - 1]["document"]["format"] ?? "") !== "pdf"
        ) {
            --$boundary;
        }
        if ($boundary > 0) {
            array_splice($cleaned, $boundary, 0, [$point]);
        }
        $messages[$lastUserIndex]["content"] = $cleaned;
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array{cachePoint: array<string, string>} $point
     */
    private static function injectRecentTextCachePoints(array &$messages, int $last, int $trailing, int $remaining, array $point): void
    {
        for ($index = $last; $index >= 0 && $remaining > 0; $index--) {
            if (($messages[$index]['role'] ?? null) !== Role::User->value || !is_array($messages[$index]['content'] ?? null)) {
                continue;
            }
            $content = $messages[$index]['content'];
            $boundary = self::textBoundary($content, max(0, count($content) - ($index === $last ? $trailing : 0)));
            if ($boundary > 0) {
                array_splice($content, $boundary, 0, [$point]);
                $messages[$index]['content'] = $content;
                $remaining--;
            }
        }
    }

    /** @param array<array-key, mixed> $content */
    private static function textBoundary(array $content, int $index): int
    {
        while ($index > 0 && !isset($content[$index - 1]['text'])) {
            $index--;
        }

        return $index;
    }

    /** @param array<string, mixed> $block */
    private function isBedrockContentBlock(array $block): bool
    {
        foreach (
            [
                "audio",
                "cachePoint",
                "citationsContent",
                "document",
                "guardContent",
                "image",
                "reasoningContent",
                "video",
            ] as $key
        ) {
            if (array_key_exists($key, $block)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $data
     * @return iterable<ModelStreamEvent>
     */
    private function emitBedrockResponse(
        array $data,
        int|float $started,
    ): iterable {
        $message = is_array($data["output"]["message"] ?? null)
            ? $data["output"]["message"]
            : [];
        $content = is_array($message["content"] ?? null)
            ? $message["content"]
            : [];
        $toolUse = false;

        yield new ModelMessageStartEvent(Role::Assistant);
        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (isset($block["text"])) {
                yield new ModelContentBlockStartEvent();
                yield new ModelContentBlockDeltaEvent([
                    "type" => "textDelta",
                    "text" => (string) $block["text"],
                ]);
                yield new ModelContentBlockStopEvent();
            }
            if (is_array($block["reasoningContent"] ?? null)) {
                yield from $this->emitReasoningContent($block["reasoningContent"]);
            }
            if (is_array($block["citationsContent"] ?? null)) {
                yield new ModelContentBlockStartEvent();
                yield from $this->citationDeltas($block["citationsContent"]);
                yield new ModelContentBlockStopEvent();
            }
            if (is_array($block["toolUse"] ?? null)) {
                $toolUse = true;
                $tool = $block["toolUse"];
                yield new ModelContentBlockStartEvent([
                    "type" => "toolUseStart",
                    "name" => (string) ($tool["name"] ?? ""),
                    "toolUseId" =>
                        (string) ($tool["toolUseId"] ?? uniqid("tool_", true)),
                ]);
                yield new ModelContentBlockDeltaEvent([
                    "type" => "toolUseInputDelta",
                    "input" => Json::encode($tool["input"] ?? []),
                ]);
                yield new ModelContentBlockStopEvent();
            }
        }

        yield new ModelMessageStopEvent(
            $toolUse
                ? StopReason::ToolUse
                : StopReason::fromProvider(
                    (string) ($data["stopReason"] ?? "endTurn"),
                ),
            $this->extractAdditionalResponseFields($data),
        );
        if (is_array($data["usage"] ?? null)) {
            yield new ModelMetadataEvent(
                Usage::fromProviderPayload($data["usage"]),
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
                $data["trace"] ?? null,
            );
        }

        $trace = is_array($data["trace"] ?? null) ? $data["trace"] : null;
        $guardrail = is_array($trace["guardrail"] ?? null) ? $trace["guardrail"] : null;
        $redaction = $this->guardrailRedactionEvent(
            $guardrail,
            (string) ($data["stopReason"] ?? ""),
        );
        if ($redaction !== null) {
            yield $redaction;
        }
    }

    /**
     * @param array<string, mixed> $reasoning
     * @return iterable<ModelStreamEvent>
     */
    private function emitReasoningContent(array $reasoning): iterable
    {
        $deltas = [];
        $reasoningText = is_array($reasoning["reasoningText"] ?? null)
            ? $reasoning["reasoningText"]
            : null;
        if ($reasoningText !== null) {
            if (array_key_exists("text", $reasoningText)) {
                $deltas[] = [
                    "type" => "reasoningContentDelta",
                    "text" => (string) $reasoningText["text"],
                ];
            }
            if (
                isset($reasoningText["signature"]) &&
                $reasoningText["signature"] !== ""
            ) {
                $deltas[] = [
                    "type" => "reasoningContentDelta",
                    "signature" => (string) $reasoningText["signature"],
                ];
            }
        }
        if (
            array_key_exists("redactedContent", $reasoning) &&
            $reasoning["redactedContent"] !== null
        ) {
            $deltas[] = [
                "type" => "reasoningContentDelta",
                "redactedContent" => (string) $reasoning["redactedContent"],
            ];
        }
        if ($deltas === []) {
            return;
        }

        yield new ModelContentBlockStartEvent();
        foreach ($deltas as $delta) {
            yield new ModelContentBlockDeltaEvent($this->namesAnthropic() ? $this->tagSignedReasoning($delta, 'anthropic') : $delta);
        }
        yield new ModelContentBlockStopEvent();
    }

    /** @return array{citations: list<array<string, mixed>>, content?: list<array{text: string}>} */
    private function bedrockCitationsContent(CitationsBlock $block): array
    {
        $citations = [];
        foreach ($block->citations as $citation) {
            $filtered = [];
            if (array_key_exists("location", $citation)) {
                $filtered["location"] = $citation["location"];
            }
            if (is_array($citation["sourceContent"] ?? null)) {
                $sources = [];
                foreach ($citation["sourceContent"] as $source) {
                    if (is_array($source) && is_string($source["text"] ?? null)) {
                        $sources[] = ["text" => $source["text"]];
                    }
                }
                if ($sources !== []) {
                    $filtered["sourceContent"] = $sources;
                }
            }
            if (array_key_exists("title", $citation)) {
                $filtered["title"] = $citation["title"];
            }
            $citations[] = $filtered;
        }
        $content = [];
        foreach ($block->content as $item) {
            $content[] = ["text" => $item["text"]];
        }
        $result = ["citations" => $citations];
        if ($content !== []) {
            $result["content"] = $content;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $citationsContent
     * @return iterable<ModelStreamEvent>
     */
    private function citationDeltas(array $citationsContent): iterable
    {
        $text = "";
        $content = $citationsContent["content"] ?? [];
        if (is_array($content)) {
            foreach ($content as $item) {
                if (is_array($item) && isset($item["text"])) {
                    $text .= (string) $item["text"];
                }
            }
        }
        if ($text !== "") {
            yield new ModelContentBlockDeltaEvent([
                "type" => "textDelta",
                "text" => $text,
            ]);
        }
        $citations = $citationsContent["citations"] ?? [];
        if (!is_array($citations)) {
            return;
        }
        foreach ($citations as $citation) {
            if (!is_array($citation)) {
                continue;
            }
            $metadata = [];
            if (array_key_exists("title", $citation)) {
                $metadata["title"] = $citation["title"];
            }
            if (array_key_exists("location", $citation)) {
                $metadata["location"] = $citation["location"];
            }
            if (array_key_exists("sourceContent", $citation)) {
                $metadata["sourceContent"] = $citation["sourceContent"];
            }
            yield new ModelContentBlockDeltaEvent([
                "type" => "citationsDelta",
                "citations" => [$metadata],
                "content" => [],
            ]);
        }
    }

    /**
     * @param iterable<string|array<string, mixed>> $encodedEvents
     * @return iterable<ModelStreamEvent>
     */
    private function streamBedrockEvents(
        iterable $encodedEvents,
        int|float $started,
    ): iterable {
        $messageStarted = false;
        $messageStopped = false;
        $toolUse = false;
        $stopReason = StopReason::EndTurn;
        $rawStopReason = null;
        $sawGuardrailTrace = false;
        $redactionEmitted = false;
        $additionalResponseFields = null;

        foreach ($encodedEvents as $encodedEvent) {
            if ($encodedEvent === "[DONE]") {
                break;
            }
            $event = is_array($encodedEvent) ? $encodedEvent : Json::decodeObject($encodedEvent);

            if (is_array($event["messageStart"] ?? null)) {
                $messageStarted = true;
                yield new ModelMessageStartEvent(Role::Assistant);
                continue;
            }

            if (!$messageStarted) {
                $messageStarted = true;
                yield new ModelMessageStartEvent(Role::Assistant);
            }

            if (is_array($event["contentBlockStart"] ?? null)) {
                $start = is_array($event["contentBlockStart"]["start"] ?? null)
                    ? $event["contentBlockStart"]["start"]
                    : [];
                if (is_array($start["toolUse"] ?? null)) {
                    $toolUse = true;
                    $tool = $start["toolUse"];
                    yield new ModelContentBlockStartEvent([
                        "type" => "toolUseStart",
                        "name" => (string) ($tool["name"] ?? ""),
                        "toolUseId" =>
                            (string) ($tool["toolUseId"] ??
                                uniqid("tool_", true)),
                    ]);
                } else {
                    yield new ModelContentBlockStartEvent();
                }
                continue;
            }

            if (is_array($event["contentBlockDelta"] ?? null)) {
                $delta = is_array($event["contentBlockDelta"]["delta"] ?? null)
                    ? $event["contentBlockDelta"]["delta"]
                    : [];
                if (isset($delta["text"])) {
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "textDelta",
                        "text" => (string) $delta["text"],
                    ]);
                }
                if (is_array($delta["toolUse"] ?? null)) {
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "toolUseInputDelta",
                        "input" => (string) ($delta["toolUse"]["input"] ?? ""),
                    ]);
                }
                if (is_array($delta["citation"] ?? null)) {
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "citationsDelta",
                        "citations" => [$delta["citation"]],
                        "content" => [],
                    ]);
                }
                if (is_array($delta["reasoningContent"] ?? null)) {
                    $reasoning = $delta["reasoningContent"];
                    $payload = ["type" => "reasoningContentDelta"];
                    if (array_key_exists("text", $reasoning)) {
                        $payload["text"] = (string) $reasoning["text"];
                    }
                    if (
                        isset($reasoning["signature"]) &&
                        $reasoning["signature"] !== ""
                    ) {
                        $payload["signature"] = (string) $reasoning["signature"];
                    }
                    if (
                        array_key_exists("redactedContent", $reasoning) &&
                        $reasoning["redactedContent"] !== null
                    ) {
                        $payload["redactedContent"] =
                            (string) $reasoning["redactedContent"];
                    }
                    yield new ModelContentBlockDeltaEvent(
                        $this->namesAnthropic() ? $this->tagSignedReasoning($payload, 'anthropic') : $payload,
                    );
                }
                continue;
            }

            if (is_array($event["contentBlockStop"] ?? null)) {
                yield new ModelContentBlockStopEvent();
                continue;
            }

            if (is_array($event["messageStop"] ?? null)) {
                $messageStop = $event["messageStop"];
                $rawStopReason = (string) ($messageStop["stopReason"] ?? "endTurn");
                $stopReason = $toolUse
                    ? StopReason::ToolUse
                    : StopReason::fromProvider($rawStopReason);
                $additionalResponseFields = is_array(
                    $messageStop["additionalModelResponseFields"] ?? null,
                )
                    ? $messageStop["additionalModelResponseFields"]
                    : null;
                yield new ModelMessageStopEvent(
                    $stopReason,
                    $additionalResponseFields,
                );
                $messageStopped = true;
                continue;
            }

            if (is_array($event["metadata"] ?? null)) {
                $metadata = $event["metadata"];
                $metrics = is_array($metadata["metrics"] ?? null)
                    ? $metadata["metrics"]
                    : [];
                $trace = is_array($metadata["trace"] ?? null)
                    ? $metadata["trace"]
                    : null;
                $guardrail = is_array($trace["guardrail"] ?? null)
                    ? $trace["guardrail"]
                    : null;
                if ($guardrail !== null) {
                    $sawGuardrailTrace = true;
                }
                if (!$redactionEmitted) {
                    $redaction = $this->guardrailRedactionEvent(
                        $guardrail,
                        $rawStopReason,
                    );
                    if ($redaction !== null) {
                        $redactionEmitted = true;
                        yield $redaction;
                    }
                }
                yield new ModelMetadataEvent(
                    is_array($metadata["usage"] ?? null)
                        ? Usage::fromProviderPayload($metadata["usage"])
                        : null,
                    new Metrics(
                        (float) ($metrics["latencyMs"] ??
                            ((float) hrtime(true) - (float) $started) /
                                1_000_000),
                    ),
                    $metadata["trace"] ?? null,
                );
            }
        }

        if (!$messageStarted) {
            yield new ModelMessageStartEvent(Role::Assistant);
        }
        if (!$messageStopped) {
            yield new ModelMessageStopEvent(
                $toolUse ? StopReason::ToolUse : $stopReason,
                $additionalResponseFields,
            );
        }
        if (!$redactionEmitted && !$sawGuardrailTrace) {
            $redaction = $this->guardrailRedactionEvent(null, $rawStopReason);
            if ($redaction !== null) {
                yield $redaction;
            }
        }
    }

    private function validateRegion(string $region): string
    {
        if (preg_match('/\A[a-z]{2}(?:-[a-z]+)+-[0-9]+\z/', $region) !== 1) {
            throw new ConfigurationException("Invalid AWS region: " . $region);
        }

        return $region;
    }

    /** @param array<string, mixed>|null $guardrail */
    private function guardrailRedactionEvent(
        ?array $guardrail,
        ?string $stopReason,
    ): ?ModelRedactionEvent {
        if (!$this->shouldRedactGuardrailContent($guardrail, $stopReason)) {
            return null;
        }

        $input = $this->guardrailRedactInput()
            ? ["replaceContent" => $this->guardrailRedactMessage(
                "guardrailRedactInputMessage",
                "guardrail_redact_input_message",
                "[Input blocked by guardrail]",
                true,
            )]
            : null;
        $output = $this->guardrailRedactOutput()
            ? ["replaceContent" => $this->guardrailRedactMessage(
                "guardrailRedactOutputMessage",
                "guardrail_redact_output_message",
                "[Output blocked by guardrail]",
                false,
            )]
            : null;
        if ($input === null && $output === null) {
            return null;
        }

        return new ModelRedactionEvent($input, $output);
    }

    /** @param array<string, mixed>|null $guardrail */
    private function shouldRedactGuardrailContent(
        ?array $guardrail,
        ?string $stopReason,
    ): bool {
        if ($guardrail !== null) {
            return $this->findDetectedAndBlockedPolicy(
                $guardrail["inputAssessment"] ?? [],
            ) ||
                $this->findDetectedAndBlockedPolicy(
                    $guardrail["outputAssessments"] ?? [],
                );
        }

        return $stopReason === "guardrail_intervened";
    }

    private function findDetectedAndBlockedPolicy(mixed $input): bool
    {
        if (!is_array($input)) {
            return false;
        }
        if (
            ($input["action"] ?? null) === "BLOCKED" &&
            ($input["detected"] ?? null) === true
        ) {
            return true;
        }
        foreach ($input as $value) {
            if ($this->findDetectedAndBlockedPolicy($value)) {
                return true;
            }
        }

        return false;
    }

    private function guardrailRedactInput(): bool
    {
        $guardrail = $this->guardrail;
        if ($guardrail instanceof GuardrailConfig) {
            return $guardrail->redactInput;
        }

        return (bool) $this->configValue(
            "guardrailRedactInput",
            "guardrail_redact_input",
            true,
        );
    }

    private function guardrailRedactOutput(): bool
    {
        $guardrail = $this->guardrail;
        if ($guardrail instanceof GuardrailConfig) {
            return $guardrail->redactOutput;
        }

        return (bool) $this->configValue(
            "guardrailRedactOutput",
            "guardrail_redact_output",
            false,
        );
    }

    private function guardrailRedactMessage(
        string $primaryKey,
        string $secondaryKey,
        string $default,
        bool $input,
    ): string {
        $guardrail = $this->guardrail;
        if ($guardrail instanceof GuardrailConfig) {
            return $input
                ? $guardrail->redactInputMessage
                : $guardrail->redactOutputMessage;
        }
        $message = $this->configValue($primaryKey, $secondaryKey, $default);

        return is_string($message) ? $message : $default;
    }

    /** @return array<string, string> */
    private function signedHeaders(
        string $method,
        string $path,
        string $payload,
    ): array {
        $host = "bedrock-runtime." . $this->region . ".amazonaws.com";
        if ($this->apiKey !== null) {
            return [
                "content-type" => "application/json",
                "host" => $host,
                "authorization" => "Bearer " . $this->apiKey,
            ];
        }
        $now = gmdate("Ymd\THis\Z");
        $date = substr($now, 0, 8);
        $payloadHash = hash("sha256", $payload);
        $headers = [
            "content-type" => "application/json",
            "host" => $host,
            "x-amz-date" => $now,
        ];
        if ($this->sessionToken !== null && $this->sessionToken !== "") {
            $headers["x-amz-security-token"] = $this->sessionToken;
        }

        ksort($headers);
        $canonicalHeaders = "";
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ":" . trim($value) . "\n";
        }
        $signedHeaders = implode(";", array_keys($headers));
        $canonicalRequest = implode("\n", [
            $method,
            $path,
            "",
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);
        $credentialScope =
            $date . "/" . $this->region . "/bedrock/aws4_request";
        $stringToSign = implode("\n", [
            "AWS4-HMAC-SHA256",
            $now,
            $credentialScope,
            hash("sha256", $canonicalRequest),
        ]);
        $signature = hash_hmac(
            "sha256",
            $stringToSign,
            $this->signingKey($date),
        );
        $headers["authorization"] = sprintf(
            "AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s",
            $this->accessKeyId,
            $credentialScope,
            $signedHeaders,
            $signature,
        );

        return $headers;
    }

    private function signingKey(string $date): string
    {
        $dateKey = hash_hmac(
            "sha256",
            $date,
            "AWS4" . $this->secretAccessKey,
            true,
        );
        $dateRegionKey = hash_hmac("sha256", $this->region, $dateKey, true);
        $dateRegionServiceKey = hash_hmac(
            "sha256",
            "bedrock",
            $dateRegionKey,
            true,
        );

        return hash_hmac("sha256", "aws4_request", $dateRegionServiceKey, true);
    }
}
