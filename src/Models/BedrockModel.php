<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;

final class BedrockModel extends Model
{
    private ClientInterface $client;
    private string $region;
    private string $accessKeyId;
    private string $secretAccessKey;
    private ?string $sessionToken;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        string $modelId = "anthropic.claude-3-5-sonnet-20241022-v2:0",
        ?string $region = null,
        ?string $accessKeyId = null,
        ?string $secretAccessKey = null,
        ?string $sessionToken = null,
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct(
            [
                "modelId" => $modelId,
                "useNativeTokenCount" =>
                    $additionalConfig["useNativeTokenCount"] ??
                    ($additionalConfig["use_native_token_count"] ?? true),
            ] + $additionalConfig,
        );
        $this->region =
            $region ?:
            (getenv("AWS_REGION") !== false
                ? (string) getenv("AWS_REGION")
                : "us-east-1");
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
        if ($this->accessKeyId === "" || $this->secretAccessKey === "") {
            throw new ConfigurationException(
                "AWS credentials must be provided or set in AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY.",
            );
        }
        $this->client =
            $client ??
            new Client([
                "base_uri" =>
                    "https://bedrock-runtime." .
                    $this->region .
                    ".amazonaws.com",
            ]);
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
                    "converse" => $this->bedrockRequest($messages, $options),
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
        $started = hrtime(true);
        $path =
            "/model/" .
            rawurlencode((string) $this->modelId()) .
            ($this->streamingEnabled() ? "/converse-stream" : "/converse");
        $payload = Json::encode($this->bedrockRequest($messages, $options));
        $requestOptions = [
            "headers" => $this->signedHeaders("POST", $path, $payload),
            "body" => $payload,
        ];
        if ($this->streamingEnabled()) {
            $requestOptions["stream"] = true;
        }

        $response = $this->client->request("POST", $path, $requestOptions);
        $rawBody = (string) $response->getBody();
        if (ProviderStreamDecoder::isSse($rawBody)) {
            yield from $this->streamBedrockEvents(
                array_map(
                    static fn(array $event): string => $event["data"],
                    ProviderStreamDecoder::sseEvents($rawBody),
                ),
                $started,
            );

            return;
        }

        if (!ProviderStreamDecoder::isSingleJsonDocument($rawBody)) {
            yield from $this->streamBedrockEvents(
                array_map(
                    static fn(array $event): string => Json::encode($event),
                    ProviderStreamDecoder::jsonLines($rawBody),
                ),
                $started,
            );

            return;
        }

        yield from $this->emitBedrockResponse(
            Json::decodeObject($rawBody),
            $started,
        );
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function bedrockRequest(
        array $messages,
        ?StreamOptions $options,
    ): array {
        $options ??= new StreamOptions();
        $body = [
            "messages" => $this->formatMessages($messages, $options->dynamicTrailingBlocks),
        ];

        $system = $this->formatSystem($options);
        if ($system !== []) {
            $body["system"] = $system;
        }

        $toolConfig = $this->formatToolConfig($options);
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

        $guardrailConfig = $this->guardrailConfig();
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

        return $body;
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
        $ttl = $cache?->ttlForSystem();
        if ($cache !== null && $cache->systemPromptTtl === true && $this->automaticCachingEnabled()) {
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
                if (empty($block["cachePoint"]["ttl"]) && $this->automaticCachingEnabled() && $ttl !== null && $ttl !== "") {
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

    /** @return array<string, mixed>|null */
    private function formatToolConfig(?StreamOptions $options): ?array
    {
        $toolSpecs = $options === null ? [] : $options->toolSpecs;
        if ($toolSpecs === []) {
            return null;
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
        if ($cacheConfig !== null && $cacheConfig->toolsTtl !== null) {
            if ($cacheConfig->toolsTtl !== false && $this->automaticCachingEnabled()) {
                $tools[] = $cacheConfig->toBedrockCachePoint($cacheConfig->ttlForTools());
            }
        } elseif (is_string($cacheTools) && $cacheTools !== "" && ($cacheConfig === null || $this->automaticCachingEnabled())) {
            $tools[] = $this->bedrockCachePoint($cacheTools, $this->cacheToolsTtl($cacheConfig));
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
        if ($cache === null) {
            return false;
        }
        if ($cache->strategy === "anthropic") {
            return true;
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
        $config = [];
        foreach (
            [
                "maxTokens" => "maxTokens",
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

    private function guardrailConfig(): ?GuardrailConfig
    {
        $guardrail = GuardrailConfig::from(
            $this->configValue("guardrailConfig", "guardrail_config"),
        );
        if ($guardrail instanceof GuardrailConfig) {
            return $guardrail;
        }

        $identifier = $this->configValue("guardrailId", "guardrail_id");
        $version = $this->configValue("guardrailVersion", "guardrail_version");
        if (!is_string($identifier) || !is_string($version)) {
            return null;
        }

        return new GuardrailConfig(
            identifier: $identifier,
            version: $version,
            trace: (string) $this->configValue(
                "guardrailTrace",
                "guardrail_trace",
                "enabled",
            ),
            streamProcessingMode: is_string(
                $this->configValue(
                    "guardrailStreamProcessingMode",
                    "guardrail_stream_processing_mode",
                ),
            )
                ? (string) $this->configValue(
                    "guardrailStreamProcessingMode",
                    "guardrail_stream_processing_mode",
                )
                : null,
            redactInput: (bool) $this->configValue(
                "guardrailRedactInput",
                "guardrail_redact_input",
                true,
            ),
            redactInputMessage: (string) $this->configValue(
                "guardrailRedactInputMessage",
                "guardrail_redact_input_message",
                "[Input blocked by guardrail]",
            ),
            redactOutput: (bool) $this->configValue(
                "guardrailRedactOutput",
                "guardrail_redact_output",
                false,
            ),
            redactOutputMessage: (string) $this->configValue(
                "guardrailRedactOutputMessage",
                "guardrail_redact_output_message",
                "[Output blocked by guardrail]",
            ),
            latestMessageOnly: (bool) $this->configValue(
                "guardrailLatestMessage",
                "guardrail_latest_message",
                false,
            ),
        );
    }

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    private function formatMessages(array $messages, int $dynamicTrailingBlocks = 0): array
    {
        $formatted = [];
        foreach ($messages as $message) {
            $content = [];
            foreach ($message->content as $block) {
                if ($block instanceof ToolResultBlock) {
                    $content[] = [
                        "toolResult" => Json::omitNull([
                            "toolUseId" => $block->toolUseId,
                            "status" => $block->status,
                            "content" => [
                                [
                                    "text" => $this->stringifyBlocks(
                                        $block->content,
                                    ),
                                ],
                            ],
                        ]),
                    ];
                } elseif ($block instanceof ToolUseBlock) {
                    $content[] = [
                        "toolUse" => [
                            "toolUseId" => $block->toolUseId,
                            "name" => $block->name,
                            "input" => $block->input,
                        ],
                    ];
                } elseif ($block instanceof TextBlock) {
                    $content[] = ["text" => $block->text];
                } else {
                    $serialized = $block->toArray();
                    $content[] = $this->isBedrockContentBlock($serialized)
                        ? $serialized
                        : ["text" => Json::encode($serialized)];
                }
            }
            $formatted[] = [
                "role" => $message->role->value,
                "content" => $content,
            ];
        }

        $this->injectMessageCachePoint($formatted, $dynamicTrailingBlocks);

        return $formatted;
    }

    /** @param list<array<string, mixed>> $messages */
    private function injectMessageCachePoint(array &$messages, int $dynamicTrailingBlocks = 0): void
    {
        $cache = $this->cacheConfig();
        if ($cache === null || !$this->automaticCachingEnabled()) {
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
                $message["content"] = array_values(array_filter(
                    $message["content"],
                    static fn(mixed $block): bool => !is_array($block) || !isset($block["cachePoint"])
                ));
            }
        }
        unset($message);
        $content = $messages[$lastUserIndex]["content"] ?? [];
        if (!is_array($content) || $content === []) {
            return;
        }
        $placedIndex = null;
        $point = $cache->toBedrockCachePoint($cache->ttlForMessages());
        $cleaned = [];
        foreach ($content as $block) {
            if (is_array($block) && isset($block["cachePoint"])) {
                if ($placedIndex === null) {
                    $placedIndex = count($cleaned);
                    $ttl = $block["cachePoint"]["ttl"] ?? $cache->ttlForMessages();
                    $point = $this->bedrockCachePoint((string) ($block["cachePoint"]["type"] ?? "default"), is_string($ttl) ? $ttl : null);
                }
            } else {
                $cleaned[] = $block;
            }
        }
        if ($placedIndex !== null) {
            $boundary = $placedIndex;
            while (
                $boundary > 0 && is_array($cleaned[$boundary - 1]["document"] ?? null)
                && ($cleaned[$boundary - 1]["document"]["format"] ?? "") !== "pdf"
            ) {
                --$boundary;
            }
        } elseif ($dynamicTrailingBlocks > 0) {
            $boundary = max(0, count($cleaned) - $dynamicTrailingBlocks);
        } else {
            $boundary = count($cleaned);
            foreach ($cleaned as $index => $block) {
                if (is_array($block["document"] ?? null) && ($block["document"]["format"] ?? "") !== "pdf") {
                    $boundary = $index;
                    break;
                }
            }
        }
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

    private function blockText(ContentBlock $block): string
    {
        return $block instanceof TextBlock
            ? $block->text
            : Json::encode($block->toArray());
    }

    /** @param array<string, mixed> $block */
    private function isBedrockContentBlock(array $block): bool
    {
        foreach (
            [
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

    /** @param list<ContentBlock> $blocks */
    private function stringifyBlocks(array $blocks): string
    {
        $text = "";
        foreach ($blocks as $block) {
            $text .= $this->blockText($block);
        }

        return $text;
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
                Usage::fromArray($data["usage"]),
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
                $data["trace"] ?? null,
            );
        }
    }

    /**
     * @param list<string> $encodedEvents
     * @return iterable<ModelStreamEvent>
     */
    private function streamBedrockEvents(
        array $encodedEvents,
        int|float $started,
    ): iterable {
        $messageStarted = false;
        $messageStopped = false;
        $toolUse = false;
        $stopReason = StopReason::EndTurn;
        $additionalResponseFields = null;

        foreach ($encodedEvents as $encodedEvent) {
            if ($encodedEvent === "[DONE]") {
                break;
            }
            $event = Json::decodeObject($encodedEvent);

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
                if (is_array($delta["reasoningContent"] ?? null)) {
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "reasoningContentDelta",
                        "text" =>
                            (string) ($delta["reasoningContent"]["text"] ?? ""),
                        "signature" =>
                            $delta["reasoningContent"]["signature"] ?? null,
                    ]);
                }
                continue;
            }

            if (is_array($event["contentBlockStop"] ?? null)) {
                yield new ModelContentBlockStopEvent();
                continue;
            }

            if (is_array($event["messageStop"] ?? null)) {
                $messageStop = $event["messageStop"];
                $stopReason = $toolUse
                    ? StopReason::ToolUse
                    : StopReason::fromProvider(
                        (string) ($messageStop["stopReason"] ?? "endTurn"),
                    );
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
                yield new ModelMetadataEvent(
                    is_array($metadata["usage"] ?? null)
                        ? Usage::fromArray($metadata["usage"])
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
    }

    /** @return array<string, string> */
    private function signedHeaders(
        string $method,
        string $path,
        string $payload,
    ): array {
        $host = "bedrock-runtime." . $this->region . ".amazonaws.com";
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
