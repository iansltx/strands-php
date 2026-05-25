<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Support\Json;
use Strands\Support\Media;

final class AnthropicModel extends Model
{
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
    private string $apiKey;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = "claude-3-5-sonnet-20241022",
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct(
            [
                "modelId" => $modelId,
                "maxTokens" => $additionalConfig["maxTokens"] ?? 1024,
                "useNativeTokenCount" =>
                    $additionalConfig["useNativeTokenCount"] ??
                    ($additionalConfig["use_native_token_count"] ?? true),
            ] + $additionalConfig,
        );
        $apiKey ??=
            getenv("ANTHROPIC_API_KEY") !== false
                ? (string) getenv("ANTHROPIC_API_KEY")
                : null;
        if ($apiKey === null || $apiKey === "") {
            throw new ConfigurationException(
                "Anthropic API key must be provided or set in ANTHROPIC_API_KEY.",
            );
        }
        $this->apiKey = $apiKey;
        $this->client =
            $client ?? new Client(["base_uri" => "https://api.anthropic.com"]);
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
            $body = $this->anthropicRequest($messages, $options, false);
            unset($body["max_tokens"], $body["stream"]);
            $response = $this->client->request(
                "POST",
                "/v1/messages/count_tokens",
                [
                    "headers" => $this->headers(),
                    "json" => $body,
                ],
            );
            $data = Json::decodeObject((string) $response->getBody());

            return (int) ($data["input_tokens"] ?? 0);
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
        $body = $this->anthropicRequest(
            $messages,
            $options,
            $this->streamingEnabled(),
        );
        $requestOptions = [
            "headers" => $this->headers(),
            "json" => $body,
        ];
        if (($body["stream"] ?? false) === true) {
            $requestOptions["stream"] = true;
        }

        try {
            $response = $this->client->request(
                "POST",
                "/v1/messages",
                $requestOptions,
            );
            $rawBody = (string) $response->getBody();
            if (ProviderStreamDecoder::isSse($rawBody)) {
                yield from $this->streamAnthropicSse($rawBody, $started);

                return;
            }

            $data = Json::decodeObject($rawBody);
            $this->throwIfProviderErrorResponse($data, "anthropic");
            yield from $this->emitAnthropicResponse($data, $started);
        } catch (\Throwable $exception) {
            throw $this->mapProviderException($exception, "anthropic");
        }
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            "x-api-key" => $this->apiKey,
            "anthropic-version" => (string) $this->configValue(
                "anthropicVersion",
                "anthropic_version",
                "2023-06-01",
            ),
            "Content-Type" => "application/json",
        ];
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function anthropicRequest(
        array $messages,
        ?StreamOptions $options,
        bool $streaming,
    ): array {
        $body = Json::omitNull([
            "model" => $this->modelId(),
            "max_tokens" => (int) $this->configValue(
                "maxTokens",
                "max_tokens",
                1024,
            ),
            "messages" => $this->formatMessages($messages),
            "tools" => $this->formatTools($options),
            "tool_choice" => $this->formatToolChoice($options),
            "stream" => $streaming ? true : null,
        ]);

        if (is_string($options?->systemPrompt)) {
            $cacheConfig = CacheConfig::from(
                $this->configValue("cacheConfig", "cache_config"),
            );
            if ($cacheConfig instanceof CacheConfig) {
                $body["system"] = [
                    [
                        "type" => "text",
                        "text" => $options->systemPrompt,
                        "cache_control" => $cacheConfig->toAnthropicCacheControl(),
                    ],
                ];
            } else {
                $body["system"] = $options->systemPrompt;
            }
        }

        foreach (
            [
                "temperature" => "temperature",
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

        return $this->mergeProviderRequestFields($body);
    }

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    private function formatMessages(array $messages): array
    {
        return array_map(
            fn(Message $message): array => [
                "role" =>
                    $message->role === Role::Assistant ? "assistant" : "user",
                "content" => array_map(
                    fn(ContentBlock $block): array => $this->formatContentBlock(
                        $block,
                    ),
                    $message->content,
                ),
            ],
            $messages,
        );
    }

    /** @return array<string, mixed> */
    private function formatContentBlock(ContentBlock $block): array
    {
        if ($block instanceof TextBlock) {
            return ["type" => "text", "text" => $block->text];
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
        if (
            !isset($block->source["bytes"]) ||
            !is_string($block->source["bytes"])
        ) {
            return null;
        }

        $mimeType = Media::mimeTypeForFormat(
            $block->format,
            "image/" . strtolower($block->format),
        );

        return [
            "type" => "image",
            "source" => [
                "type" => "base64",
                "media_type" => $mimeType,
                "data" => Media::encodeBase64($block->source["bytes"]),
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function formatAnthropicDocumentBlock(DocumentBlock $block): ?array
    {
        $text = $this->anthropicDocumentText($block);
        if ($text !== null) {
            return ["type" => "text", "text" => $text];
        }

        if (
            !isset($block->source["bytes"]) ||
            !is_string($block->source["bytes"])
        ) {
            return null;
        }

        return [
            "type" => "document",
            "title" => $block->name,
            "source" => [
                "type" => "base64",
                "media_type" => Media::mimeTypeForFormat($block->format),
                "data" => Media::encodeBase64($block->source["bytes"]),
            ],
        ];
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

            $content[] = $this->formatContentBlock($block);
        }

        if (count($content) === 1 && ($content[0]["type"] ?? null) === "text") {
            return (string) ($content[0]["text"] ?? "");
        }

        return $content;
    }

    /** @return list<array<string, mixed>>|null */
    private function formatTools(?StreamOptions $options): ?array
    {
        $toolSpecs = $options === null ? [] : $options->toolSpecs;
        if ($toolSpecs === []) {
            return null;
        }

        $cacheConfig = CacheConfig::from(
            $this->configValue("cacheConfig", "cache_config"),
        );

        return array_map(function ($spec) use ($cacheConfig): array {
            $tool = [
                "name" => $spec->name,
                "description" => $spec->description,
                "input_schema" => $this->strictToolsEnabled()
                    ? $this->strictJsonSchema($spec->inputSchema)
                    : $spec->inputSchema,
            ];
            if ($cacheConfig instanceof CacheConfig) {
                $tool[
                    "cache_control"
                ] = $cacheConfig->toAnthropicCacheControl();
            }

            return $tool;
        }, $toolSpecs);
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
                Usage::fromArray($data["usage"]),
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
            );
        }
    }

    /** @return iterable<ModelStreamEvent> */
    private function streamAnthropicSse(
        string $body,
        int|float $started,
    ): iterable {
        $messageStarted = false;
        $stopReason = "end_turn";
        $usageData = [];
        $toolUse = false;
        $lastPayload = [];

        foreach (ProviderStreamDecoder::sseEvents($body) as $event) {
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
                }
                continue;
            }

            if ($eventName === "content_block_delta") {
                $delta = is_array($payload["delta"] ?? null)
                    ? $payload["delta"]
                    : [];
                if (($delta["type"] ?? null) === "text_delta") {
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "textDelta",
                        "text" => (string) ($delta["text"] ?? ""),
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
                Usage::fromArray($usageData),
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
            );
        }
    }
}
