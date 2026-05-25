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

final class GeminiModel extends Model
{
    private ClientInterface $client;
    private string $apiKey;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = "gemini-2.0-flash",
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
        $apiKey ??=
            getenv("GOOGLE_API_KEY") !== false
                ? (string) getenv("GOOGLE_API_KEY")
                : null;
        if ($apiKey === null || $apiKey === "") {
            throw new ConfigurationException(
                "Google API key must be provided or set in GOOGLE_API_KEY.",
            );
        }
        $this->apiKey = $apiKey;
        $this->client =
            $client ??
            new Client([
                "base_uri" => "https://generativelanguage.googleapis.com",
            ]);
    }

    public function supportsStructuredOutput(): bool
    {
        return true;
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
            $response = $this->client->request(
                "POST",
                $this->endpoint("countTokens"),
                ["json" => ["contents" => $this->formatContents($messages)]],
            );
            $data = Json::decodeObject((string) $response->getBody());
            $native =
                (int) ($data["totalTokens"] ?? ($data["total_tokens"] ?? 0));
            $extra = parent::countTokens([], $options);

            return $native + $extra;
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
        $body = $this->geminiRequest($messages, $options);
        $action = $this->streamingEnabled()
            ? "streamGenerateContent"
            : "generateContent";
        try {
            $response = $this->client->request(
                "POST",
                $this->endpoint($action, $this->streamingEnabled()),
                ["json" => $body, "stream" => $this->streamingEnabled()],
            );
            $rawBody = (string) $response->getBody();
            if (ProviderStreamDecoder::isSse($rawBody)) {
                yield from $this->streamGeminiSse($rawBody, $started);

                return;
            }

            $data = Json::decodeObject($rawBody);
            $this->throwIfProviderErrorResponse($data, "gemini");
            yield from $this->emitGeminiResponse($data, $started);
        } catch (\Throwable $exception) {
            throw $this->mapProviderException($exception, "gemini");
        }
    }

    private function endpoint(string $action, bool $sse = false): string
    {
        $query = "key=" . rawurlencode($this->apiKey);
        if ($sse) {
            $query .= "&alt=sse";
        }

        return "/v1beta/models/" .
            rawurlencode((string) $this->modelId()) .
            ":" .
            $action .
            "?" .
            $query;
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function geminiRequest(
        array $messages,
        ?StreamOptions $options,
    ): array {
        $body = Json::omitNull([
            "contents" => $this->formatContents($messages),
            "tools" => $this->formatTools($options),
            "toolConfig" => $this->formatToolConfig($options),
        ]);
        if (is_string($options?->systemPrompt)) {
            $body["systemInstruction"] = [
                "parts" => [["text" => $options->systemPrompt]],
            ];
        }

        $generationConfig = $this->generationConfig($options);
        if ($generationConfig !== []) {
            $body["generationConfig"] = $generationConfig;
        }

        return $this->mergeProviderRequestFields($body);
    }

    /** @return array<string, mixed> */
    private function generationConfig(?StreamOptions $options): array
    {
        $config = $this->params();
        if ($options?->structuredOutput instanceof StructuredOutputRequest) {
            $config = array_replace(
                $config,
                $options->structuredOutput->geminiGenerationConfig(),
            );
        }
        foreach (
            [
                "maxTokens" => "maxOutputTokens",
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

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    private function formatContents(array $messages): array
    {
        return array_map(
            fn(Message $message): array => [
                "role" => $message->role === Role::Assistant ? "model" : "user",
                "parts" => $this->formatParts($message->content),
            ],
            $messages,
        );
    }

    /**
     * @param list<ContentBlock> $blocks
     * @return list<array<string, mixed>>
     */
    private function formatParts(array $blocks): array
    {
        $parts = [];
        foreach ($blocks as $block) {
            foreach ($this->formatGeminiBlockParts($block) as $part) {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    /** @return list<array<string, mixed>> */
    private function formatGeminiBlockParts(ContentBlock $block): array
    {
        if ($block instanceof TextBlock) {
            return [["text" => $block->text]];
        }

        if ($block instanceof JsonBlock) {
            return [["text" => Json::encode($block->json)]];
        }

        if ($block instanceof ImageBlock) {
            $parts = $this->formatGeminiImageParts($block);

            return $parts !== []
                ? $parts
                : [["text" => Json::encode($block->toArray())]];
        }

        if ($block instanceof DocumentBlock) {
            $parts = $this->formatGeminiDocumentParts($block);

            return $parts !== []
                ? $parts
                : [["text" => Json::encode($block->toArray())]];
        }

        if ($block instanceof VideoBlock) {
            $parts = $this->formatGeminiVideoParts($block);

            return $parts !== []
                ? $parts
                : [["text" => Json::encode($block->toArray())]];
        }

        if ($block instanceof ToolUseBlock) {
            return [
                [
                    "functionCall" => [
                        "name" => $block->name,
                        "args" => is_array($block->input) ? $block->input : [],
                    ],
                ],
            ];
        }

        if ($block instanceof ToolResultBlock) {
            return $this->formatGeminiToolResultParts($block);
        }

        return [["text" => Json::encode($block->toArray())]];
    }

    /** @return list<array<string, mixed>> */
    private function formatGeminiImageParts(ImageBlock $block): array
    {
        $mimeType = Media::mimeTypeForFormat(
            $block->format,
            "image/" . strtolower($block->format),
        );

        if (
            isset($block->source["bytes"]) &&
            is_string($block->source["bytes"])
        ) {
            return [
                [
                    "inlineData" => [
                        "data" => Media::encodeBase64($block->source["bytes"]),
                        "mimeType" => $mimeType,
                    ],
                ],
            ];
        }

        if (isset($block->source["url"]) && is_string($block->source["url"])) {
            return [
                [
                    "fileData" => [
                        "fileUri" => $block->source["url"],
                        "mimeType" => $mimeType,
                    ],
                ],
            ];
        }

        return [];
    }

    /** @return list<array<string, mixed>> */
    private function formatGeminiDocumentParts(DocumentBlock $block): array
    {
        $mimeType = Media::mimeTypeForFormat(
            $block->format,
            "application/" . strtolower($block->format),
        );
        $bytes = null;
        if (
            isset($block->source["bytes"]) &&
            is_string($block->source["bytes"])
        ) {
            $bytes = $block->source["bytes"];
        } else {
            $bytes = $this->geminiDocumentText($block);
        }

        if ($bytes === null) {
            return [];
        }

        return [
            [
                "inlineData" => [
                    "data" => Media::encodeBase64($bytes),
                    "mimeType" => $mimeType,
                ],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function formatGeminiVideoParts(VideoBlock $block): array
    {
        if (
            !isset($block->source["bytes"]) ||
            !is_string($block->source["bytes"])
        ) {
            return [];
        }

        $mimeType = Media::mimeTypeForFormat(
            $block->format,
            "video/" . strtolower($block->format),
        );

        return [
            [
                "inlineData" => [
                    "data" => Media::encodeBase64($block->source["bytes"]),
                    "mimeType" => $mimeType,
                ],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function formatGeminiToolResultParts(ToolResultBlock $block): array
    {
        $parts = [];
        $text = "";
        foreach ($block->content as $contentBlock) {
            if ($contentBlock instanceof TextBlock) {
                $text .= $contentBlock->text;
                continue;
            }

            if ($contentBlock instanceof JsonBlock) {
                $text .= Json::encode($contentBlock->json);
                continue;
            }

            if ($contentBlock instanceof ImageBlock) {
                array_push(
                    $parts,
                    ...$this->formatGeminiImageParts($contentBlock),
                );
                continue;
            }

            if ($contentBlock instanceof DocumentBlock) {
                array_push(
                    $parts,
                    ...$this->formatGeminiDocumentParts($contentBlock),
                );
                continue;
            }

            if ($contentBlock instanceof VideoBlock) {
                array_push(
                    $parts,
                    ...$this->formatGeminiVideoParts($contentBlock),
                );
                continue;
            }

            $text .= Json::encode($contentBlock->toArray());
        }

        $parts[] = [
            "functionResponse" => [
                "name" => $block->toolUseId,
                "response" => [
                    "content" =>
                        $text === "" && count($parts) > 0
                            ? "Tool returned media content."
                            : $text,
                ],
            ],
        ];

        return $parts;
    }

    private function geminiDocumentText(DocumentBlock $block): ?string
    {
        if (
            isset($block->source["text"]) &&
            is_string($block->source["text"])
        ) {
            return $block->source["text"];
        }

        if (
            !isset($block->source["content"]) ||
            !is_array($block->source["content"])
        ) {
            return null;
        }

        $text = "";
        foreach ($block->source["content"] as $content) {
            if (is_array($content) && is_string($content["text"] ?? null)) {
                $text .= $content["text"];
            }
        }

        return $text;
    }

    /** @return list<array<string, mixed>>|null */
    private function formatTools(?StreamOptions $options): ?array
    {
        $tools = [];
        $geminiTools = $this->configValue("geminiTools", "gemini_tools", []);
        if (is_array($geminiTools)) {
            foreach ($geminiTools as $tool) {
                if (is_array($tool)) {
                    $tools[] = $tool;
                }
            }
        }

        $toolSpecs = $options === null ? [] : $options->toolSpecs;
        if ($toolSpecs !== []) {
            $tools[] = [
                "functionDeclarations" => array_map(function ($spec): array {
                    return [
                        "name" => $spec->name,
                        "description" => $spec->description,
                        "parameters" => $this->strictToolsEnabled()
                            ? $this->strictJsonSchema($spec->inputSchema)
                            : $spec->inputSchema,
                    ];
                }, $toolSpecs),
            ];
        }

        return $tools === [] ? null : $tools;
    }

    private function formatToolConfig(?StreamOptions $options): mixed
    {
        $toolChoice = $options?->toolChoice;
        if ($toolChoice === null) {
            return null;
        }

        return [
            "functionCallingConfig" => match ($toolChoice->type) {
                "auto" => ["mode" => "AUTO"],
                "any" => ["mode" => "ANY"],
                default => [
                    "mode" => "ANY",
                    "allowedFunctionNames" => [$toolChoice->name],
                ],
            },
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return iterable<ModelStreamEvent>
     */
    private function emitGeminiResponse(
        array $data,
        int|float $started,
    ): iterable {
        $candidate = is_array($data["candidates"][0] ?? null)
            ? $data["candidates"][0]
            : [];
        $parts = is_array($candidate["content"]["parts"] ?? null)
            ? $candidate["content"]["parts"]
            : [];

        yield new ModelMessageStartEvent(Role::Assistant);
        $toolUse = false;
        foreach ($parts as $index => $part) {
            if (!is_array($part)) {
                continue;
            }
            if (isset($part["text"])) {
                yield new ModelContentBlockStartEvent();
                yield new ModelContentBlockDeltaEvent([
                    "type" => "textDelta",
                    "text" => (string) $part["text"],
                ]);
                yield new ModelContentBlockStopEvent();
            }
            if (is_array($part["functionCall"] ?? null)) {
                $toolUse = true;
                $functionCall = $part["functionCall"];
                yield new ModelContentBlockStartEvent([
                    "type" => "toolUseStart",
                    "name" => (string) ($functionCall["name"] ?? ""),
                    "toolUseId" => "gemini_tool_" . (string) $index,
                ]);
                yield new ModelContentBlockDeltaEvent([
                    "type" => "toolUseInputDelta",
                    "input" => Json::encode($functionCall["args"] ?? []),
                ]);
                yield new ModelContentBlockStopEvent();
            }
        }
        yield new ModelMessageStopEvent(
            $toolUse
                ? StopReason::ToolUse
                : StopReason::fromProvider(
                    (string) ($candidate["finishReason"] ?? "STOP"),
                ),
            $this->extractAdditionalResponseFields($data),
        );

        if (is_array($data["usageMetadata"] ?? null)) {
            yield new ModelMetadataEvent(
                $this->usageFromGemini($data["usageMetadata"]),
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
            );
        }
    }

    /** @param array<string, mixed> $usage */
    private function usageFromGemini(array $usage): Usage
    {
        return new Usage(
            inputTokens: (int) ($usage["promptTokenCount"] ?? 0),
            outputTokens: (int) ($usage["candidatesTokenCount"] ?? 0),
            cacheReadInputTokens: isset($usage["cachedContentTokenCount"])
                ? (int) $usage["cachedContentTokenCount"]
                : null,
        );
    }

    /** @return iterable<ModelStreamEvent> */
    private function streamGeminiSse(string $body, int|float $started): iterable
    {
        yield new ModelMessageStartEvent(Role::Assistant);
        $textOpen = false;
        $toolUse = false;
        $finishReason = "STOP";
        $usage = null;
        $lastPayload = [];

        foreach (ProviderStreamDecoder::sseEvents($body) as $event) {
            if ($event["data"] === "[DONE]") {
                break;
            }

            $payload = Json::decodeObject($event["data"]);
            $this->throwIfProviderErrorResponse($payload, "gemini");
            $lastPayload = $payload;
            $candidate = is_array($payload["candidates"][0] ?? null)
                ? $payload["candidates"][0]
                : [];
            if (isset($candidate["finishReason"])) {
                $finishReason = (string) $candidate["finishReason"];
            }
            $parts = is_array($candidate["content"]["parts"] ?? null)
                ? $candidate["content"]["parts"]
                : [];
            foreach ($parts as $index => $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (isset($part["text"]) && (string) $part["text"] !== "") {
                    if (!$textOpen) {
                        yield new ModelContentBlockStartEvent();
                        $textOpen = true;
                    }
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "textDelta",
                        "text" => (string) $part["text"],
                    ]);
                }
                if (is_array($part["functionCall"] ?? null)) {
                    if ($textOpen) {
                        yield new ModelContentBlockStopEvent();
                        $textOpen = false;
                    }
                    $toolUse = true;
                    $functionCall = $part["functionCall"];
                    yield new ModelContentBlockStartEvent([
                        "type" => "toolUseStart",
                        "name" => (string) ($functionCall["name"] ?? ""),
                        "toolUseId" => "gemini_tool_" . (string) $index,
                    ]);
                    yield new ModelContentBlockDeltaEvent([
                        "type" => "toolUseInputDelta",
                        "input" => Json::encode($functionCall["args"] ?? []),
                    ]);
                    yield new ModelContentBlockStopEvent();
                }
            }

            if (is_array($payload["usageMetadata"] ?? null)) {
                $usage = $this->usageFromGemini($payload["usageMetadata"]);
            }
        }

        if ($textOpen) {
            yield new ModelContentBlockStopEvent();
        }

        yield new ModelMessageStopEvent(
            $toolUse
                ? StopReason::ToolUse
                : StopReason::fromProvider($finishReason),
            $this->extractAdditionalResponseFields($lastPayload),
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
