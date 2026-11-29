<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\ModelNetworkError;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\ReasoningBlock;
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
    private const array REQUEST_CONFIG_FIELDS = [
        'systemInstruction', 'tools', 'toolConfig', 'safetySettings', 'cachedContent', 'labels', 'modelArmorConfig',
        'generationConfig',
    ];

    private ClientInterface $client;
    private ?string $apiKey;
    private ?GeminiVertexEndpoint $vertexEndpoint = null;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = 'gemini-2.5-flash',
        ?ClientInterface $client = null,
        array $additionalConfig = [],
        ?GeminiVertexConfig $vertex = null,
    ) {
        parent::__construct(['modelId' => $modelId] + $additionalConfig);
        if ($apiKey === '') {
            throw new ConfigurationException('An explicitly configured Google API key cannot be empty.');
        }
        $environmentKey = getenv('GOOGLE_API_KEY') ?: (getenv('GEMINI_API_KEY') ?: null);
        $useVertex = getenv('GOOGLE_GENAI_USE_ENTERPRISE');
        $useVertex = $useVertex === false ? (getenv('GOOGLE_GENAI_USE_VERTEXAI') ?: '') : $useVertex;
        if ($vertex !== null || in_array(strtolower($useVertex), ['true', '1'], true)) {
            $this->client = $client ?? $this->createHttpClient();
            $this->vertexEndpoint = new GeminiVertexEndpoint($vertex ?? new GeminiVertexConfig(), $this->client, $apiKey, $environmentKey);
            $this->apiKey = null;

            return;
        }

        $apiKey ??= $environmentKey;
        if ($apiKey === null) {
            throw new ConfigurationException(
                "Google API key must be provided or set in GOOGLE_API_KEY or GEMINI_API_KEY.",
            );
        }
        $this->apiKey = $apiKey;
        $this->client =
            $client ??
            $this->createHttpClient("https://generativelanguage.googleapis.com");
    }

    public function supportsStructuredOutput(): bool
    {
        return true;
    }

    protected function providerCapabilities(ModelInfo $known): ModelCapabilities
    {
        return new ModelCapabilities(
            reasoningProvider: 'google',
            nativeStructuredOutput: true,
            temporaryMessages: false,
            serverSideSummary: false,
        );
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
                false,
            )
        ) {
            return parent::countTokens($messages, $options);
        }

        try {
            $response = $this->client->request(
                "POST",
                $this->endpoint("countTokens"),
                [
                    'headers' => $this->vertexEndpoint?->headers() ?? [],
                    'json' => ['contents' => $this->formatContents($messages)],
                ],
            );
            $data = Json::decodeObject((string) $response->getBody());
            $native = $data['totalTokens'] ?? $data['total_tokens'] ?? null;
            if (is_int($native) && $native >= 0) {
                return $native + parent::countTokens([], $options);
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
        $signal = $options?->cancellationSignal;
        if ($signal?->isCancelled()) {
            return;
        }
        $started = hrtime(true);
        $body = $this->geminiRequest($messages, $options);
        $action = $this->streamingEnabled()
            ? "streamGenerateContent"
            : "generateContent";
        try {
            $response = $this->client->request(
                "POST",
                $this->endpoint($action, $this->streamingEnabled()),
                [
                    'headers' => $this->vertexEndpoint?->headers() ?? [],
                    'json' => $body,
                    'stream' => $this->streamingEnabled(),
                ],
            );
            $stream = new ProviderResponseStream($response, $signal);
            try {
                if ($stream->isSse()) {
                    yield from $this->streamGeminiSse($stream->sseEvents(), $started);
                    return;
                }

                $rawBody = $stream->contents();
                if (!$signal?->isCancelled()) {
                    $data = Json::decodeObject($rawBody);
                    $this->throwIfProviderErrorResponse($data, "gemini");
                    yield from $this->emitGeminiResponse($data, $started);
                }
            } finally {
                $stream->close();
            }
        } catch (ConnectException $exception) {
            throw new ModelNetworkError($exception->getMessage(), 0, $exception);
        } catch (\Throwable $exception) {
            throw $this->mapProviderException($exception, "gemini");
        }
    }

    private function endpoint(string $action, bool $sse = false): string
    {
        if ($this->vertexEndpoint !== null) {
            return $this->vertexEndpoint->requestUri((string) $this->modelId(), $action, $sse);
        }
        $query = "key=" . rawurlencode((string) $this->apiKey);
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
        $params = self::camelCaseConfig($this->params());
        $requestFields = array_intersect_key($params, array_flip(self::REQUEST_CONFIG_FIELDS));
        $toolChoice = $this->formatToolConfig($options);
        $body = Json::omitNull([
            "contents" => $this->formatContents($messages, logSkipped: true),
            "tools" => $this->formatTools($options),
            "toolConfig" => $toolChoice,
        ]);
        $system = self::systemText($options);
        if ($system !== null && trim($system) !== '') {
            $body["systemInstruction"] = [
                "parts" => [["text" => $system]],
            ];
        }

        $generationConfig = $this->generationConfig($options, array_diff_key($params, $requestFields));
        if ($generationConfig !== []) {
            $body["generationConfig"] = $generationConfig;
        }

        if (is_string($requestFields['systemInstruction'] ?? null)) {
            $requestFields['systemInstruction'] = ['parts' => [['text' => $requestFields['systemInstruction']]]];
        }
        $body = array_replace($body, $requestFields, $this->additionalRequestFields());
        if (is_array($body['toolConfig'] ?? null)) {
            $toolConfig = self::camelCaseConfig($body['toolConfig']);
            foreach (['functionCallingConfig', 'retrievalConfig'] as $section) {
                if (is_array($toolConfig[$section] ?? null)) {
                    $toolConfig[$section] = self::camelCaseConfig($toolConfig[$section]);
                }
            }
            $body['toolConfig'] = $toolConfig;
        }
        if (
            $this->vertexEndpoint !== null && is_array($body['toolConfig'] ?? null)
            && array_key_exists('includeServerSideToolInvocations', $body['toolConfig'])
        ) {
            unset($body['toolConfig']['includeServerSideToolInvocations']);
            if ($body['toolConfig'] === []) {
                if ($toolChoice === null) {
                    unset($body['toolConfig']);
                } else {
                    $body['toolConfig'] = $toolChoice;
                }
            }
        } elseif (
            $options !== null && $options->toolSpecs !== [] && $this->vertexEndpoint === null
            && $this->configArray('geminiTools', 'gemini_tools') !== []
        ) {
            $toolConfig = is_array($body["toolConfig"] ?? null) ? $body["toolConfig"] : [];
            $toolConfig["includeServerSideToolInvocations"] ??= true;
            $body["toolConfig"] = $toolConfig;
        }

        return $body;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<string, mixed>
     */
    private static function camelCaseConfig(array $config): array
    {
        $normalized = [];
        foreach ($config as $name => $value) {
            if (is_string($name)) {
                $key = preg_replace_callback('/_([a-z])/', static fn (array $match): string => strtoupper($match[1]), $name);
                $normalized[$key ?? $name] = $value;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function generationConfig(?StreamOptions $options, array $params): array
    {
        $config = array_replace($this->configArray('generationConfig', 'generation_config'), $params);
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
    private function formatContents(array $messages, bool $logSkipped = false): array
    {
        $contents = [];
        $toolNames = [];
        $skipped = new SkippedProviderContent();
        foreach (ModelRequest::withoutUnknownContent($messages) as $message) {
            $parts = [];
            foreach ($message->content as $block) {
                if (SkippedProviderContent::hasLocation($block)) {
                    $skipped->add('media location sources');
                    continue;
                }
                if ($block instanceof CachePointBlock) {
                    $skipped->add('cache points');
                    continue;
                }
                if ($block instanceof ToolUseBlock) {
                    $toolNames[$block->toolUseId] = $block->name;
                }
                foreach ($this->formatGeminiBlockParts($block, $skipped) as $part) {
                    if ($block instanceof ToolResultBlock && isset($part["functionResponse"])) {
                        $part["functionResponse"]["name"] = $toolNames[$block->toolUseId] ?? $block->toolUseId;
                    }
                    $parts[] = $part;
                }
            }
            if ($parts !== []) {
                $contents[] = ["role" => $message->role === Role::Assistant ? "model" : "user", "parts" => $parts];
            }
        }
        if ($logSkipped) {
            $skipped->log('Gemini');
        }

        return $contents;
    }

    /** @return list<array<string, mixed>> */
    private function formatGeminiBlockParts(ContentBlock $block, SkippedProviderContent $skipped): array
    {
        if ($block instanceof ReasoningBlock) {
            $block = $block->forProvider('google');
            if ($block === null) {
                return [];
            }
            return [Json::omitNull(["text" => $block->text, "thought" => true, "thoughtSignature" => $block->signature])];
        }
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
            return [Json::omitNull([
                "functionCall" => [
                    "name" => $block->name,
                    "id" => $block->toolUseId,
                    "args" => is_array($block->input) ? $block->input : [],
                ],
                "thoughtSignature" => $block->reasoningSignature,
            ])];
        }

        if ($block instanceof ToolResultBlock) {
            return $this->formatGeminiToolResultParts($block, $skipped);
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
    private function formatGeminiToolResultParts(ToolResultBlock $block, SkippedProviderContent $skipped): array
    {
        $parts = [];
        $output = [];
        $displayNames = [];
        foreach ($block->content as $contentBlock) {
            if ($contentBlock instanceof TextBlock) {
                $output[] = ['text' => $contentBlock->text];
                continue;
            }

            if ($contentBlock instanceof JsonBlock) {
                $output[] = ['json' => $contentBlock->json];
                continue;
            }
            if ($contentBlock instanceof VideoBlock) {
                $skipped->add('tool result video blocks');
                continue;
            }
            if (SkippedProviderContent::hasLocation($contentBlock)) {
                $skipped->add('tool result media location sources');
                continue;
            }

            if ($contentBlock instanceof ImageBlock) {
                $bytes = $contentBlock->source['bytes'] ?? null;
                $name = 'image.' . $contentBlock->format;
                $fallback = 'image/' . strtolower($contentBlock->format);
            } elseif ($contentBlock instanceof DocumentBlock) {
                $bytes = $contentBlock->source['bytes'] ?? $this->geminiDocumentText($contentBlock);
                $name = $contentBlock->name !== '' ? $contentBlock->name : 'document.' . $contentBlock->format;
                $fallback = 'application/' . strtolower($contentBlock->format);
            } else {
                continue;
            }

            if ($bytes === null) {
                continue;
            }

            $displayName = $name;
            if (isset($displayNames[$displayName])) {
                $dot = strrpos($name, '.');
                $base = $dot > 0 ? substr($name, 0, $dot) : $name;
                $extension = $dot > 0 ? substr($name, $dot) : '';
                for ($suffix = 1; isset($displayNames[$displayName]); ++$suffix) {
                    $displayName = $base . '-' . $suffix . $extension;
                }
            }
            $displayNames[$displayName] = true;

            $output[] = ['$ref' => $displayName];
            $parts[] = ['inlineData' => [
                'data' => Media::encodeBase64($bytes),
                'mimeType' => Media::mimeTypeForFormat($contentBlock->format, $fallback),
                'displayName' => $displayName,
            ]];
        }

        $functionResponse = [
            'name' => $block->toolUseId,
            'id' => $block->toolUseId,
            'response' => ['output' => $output],
        ];
        if ($parts !== []) {
            $functionResponse['parts'] = $parts;
        }

        return [['functionResponse' => $functionResponse]];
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
                    $schema = $spec->inputSchema === [] ? ['type' => 'object'] : $spec->inputSchema;

                    return [
                        "name" => $spec->name,
                        "description" => $spec->description,
                        "parametersJsonSchema" => $this->strictToolsEnabled()
                            ? $this->strictJsonSchema($schema)
                            : $schema,
                    ];
                }, $toolSpecs),
            ];
        }

        return $tools === [] ? null : $tools;
    }

    /** @return array<string, mixed>|null */
    private function formatToolConfig(?StreamOptions $options): ?array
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
        $openType = null;
        $toolUse = false;
        yield from $this->emitGeminiParts($parts, $openType, $toolUse);
        if ($openType !== null) {
            yield new ModelContentBlockStopEvent();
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
            inputTokens: (int) ($usage["promptTokenCount"] ?? 0) + (int) ($usage["toolUsePromptTokenCount"] ?? 0),
            outputTokens: isset($usage["candidatesTokenCount"])
                ? (int) $usage["candidatesTokenCount"] + (int) ($usage["thoughtsTokenCount"] ?? 0)
                : max(0, (int) ($usage["totalTokenCount"] ?? 0)
                    - (int) ($usage["promptTokenCount"] ?? 0) - (int) ($usage["toolUsePromptTokenCount"] ?? 0)),
            cacheReadInputTokens: isset($usage["cachedContentTokenCount"])
                ? (int) $usage["cachedContentTokenCount"]
                : null,
            // Gemini's promptTokenCount already covers cachedContentTokenCount, so its
            // reported total identifies the subset (cache-inside-input) convention.
            providerTotalTokens: isset($usage["totalTokenCount"])
                ? (int) $usage["totalTokenCount"]
                : null,
        );
    }

    /**
     * @param iterable<array{event: ?string, data: string}> $events
     * @return iterable<ModelStreamEvent>
     */
    private function streamGeminiSse(iterable $events, int|float $started): iterable
    {
        yield new ModelMessageStartEvent(Role::Assistant);
        $openType = null;
        $toolUse = false;
        $finishReason = "STOP";
        $usage = null;
        $lastPayload = [];

        foreach ($events as $event) {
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
            yield from $this->emitGeminiParts($parts, $openType, $toolUse);

            if (is_array($payload["usageMetadata"] ?? null)) {
                $usage = $this->usageFromGemini($payload["usageMetadata"]);
            }
        }

        if ($openType !== null) {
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

    /**
     * @param array<array-key, mixed> $parts
     * @return iterable<ModelStreamEvent>
     */
    private function emitGeminiParts(array $parts, ?string &$openType, bool &$toolUse): iterable
    {
        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }
            if (is_array($part["functionCall"] ?? null)) {
                if ($openType !== null) {
                    yield new ModelContentBlockStopEvent();
                    $openType = null;
                }
                $toolUse = true;
                $call = $part["functionCall"];
                yield new ModelContentBlockStartEvent(Json::omitNull([
                    "type" => "toolUseStart",
                    "name" => (string) ($call["name"] ?? ""),
                    "toolUseId" => (string) ($call["id"] ?? uniqid("gemini_tool_", true)),
                    "reasoningSignature" => $part["thoughtSignature"] ?? null,
                ]));
                yield new ModelContentBlockDeltaEvent(["type" => "toolUseInputDelta", "input" => Json::encode($call["args"] ?? [])]);
                yield new ModelContentBlockStopEvent();
                continue;
            }
            $text = (string) ($part["text"] ?? "");
            if ($text !== "") {
                $type = ($part["thought"] ?? false) === true ? "reasoning" : "text";
                if ($type !== $openType) {
                    if ($openType !== null) {
                        yield new ModelContentBlockStopEvent();
                    }
                    yield new ModelContentBlockStartEvent();
                    $openType = $type;
                }
                yield new ModelContentBlockDeltaEvent([
                    "type" => $type === "reasoning" ? "reasoningContentDelta" : "textDelta",
                    "text" => $text,
                ]);
            }
            if (isset($part["thoughtSignature"]) && $part["thoughtSignature"] !== "") {
                if ($openType === null) {
                    yield new ModelContentBlockStartEvent();
                    $openType = "reasoning";
                }
                yield new ModelContentBlockDeltaEvent($this->tagSignedReasoning([
                    "type" => "reasoningContentDelta",
                    "signature" => $part["thoughtSignature"],
                ], 'google'));
            }
        }
    }
}
