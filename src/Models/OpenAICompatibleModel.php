<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use Psr\Http\Message\UriInterface;
use Strands\Exceptions\ModelException;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Support\Json;
use Strands\Support\Media;

class OpenAICompatibleModel extends Model
{
    protected ClientInterface $client;
    protected ?string $apiKey;
    private readonly string $baseUri;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        string $modelId,
        string $baseUri,
        ?string $apiKey = null,
        ?string $apiKeyEnvironmentVariable = null,
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct(["modelId" => $modelId] + $additionalConfig);
        if (
            $apiKey === null &&
            $apiKeyEnvironmentVariable !== null &&
            getenv($apiKeyEnvironmentVariable) !== false
        ) {
            $apiKey = (string) getenv($apiKeyEnvironmentVariable);
        }
        $this->apiKey = $apiKey;
        $this->baseUri = $baseUri;
        $this->client = $client ?? $this->createHttpClient($baseUri);
    }

    public function supportsStructuredOutput(): bool
    {
        return true;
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
        $headers = ["Content-Type" => "application/json"];
        $token = $this->authorizationToken();
        if ($token !== null && $token !== "") {
            $headers["Authorization"] = "Bearer " . $token;
        }

        $body = $this->chatCompletionRequest($messages, $options);
        $toolLimit = $this->chatToolLimit($body);
        if ($toolLimit === 'reasoningOff' && ($body['reasoning_effort'] ?? null) === null) {
            $body['reasoning_effort'] = 'none';
        }
        $requestOptions = [
            "headers" => $headers,
            "json" => $body,
        ];
        if (($body["stream"] ?? false) === true) {
            $requestOptions["stream"] = true;
        }

        try {
            $response = $this->client->request(
                "POST",
                $this->path(),
                $requestOptions,
            );
            $stream = new ProviderResponseStream($response, $signal);
            try {
                if ($stream->isSse()) {
                    yield from $this->streamChatCompletionSse($stream->sseEvents(), $started);
                    return;
                }

                $rawBody = $stream->contents();
                if (!$signal?->isCancelled()) {
                    $data = Json::decodeObject($rawBody);
                    $this->throwIfProviderErrorResponse($data, "openai");
                    yield from $this->emitChatCompletionResponse($data, $started);
                }
            } finally {
                $stream->close();
            }
        } catch (\Throwable $exception) {
            $mapped = $this->mapProviderException($exception, 'openai');
            if ($toolLimit === 'unsupported' && self::rejectedReasoningEffort($exception)) {
                throw new ModelException($mapped->getMessage() . ' Use OpenAIResponsesModel to send tools with this model.', previous: $mapped);
            }
            throw $mapped;
        }
    }

    /** @param array<string, mixed> $request */
    private function chatToolLimit(array $request): ?string
    {
        $tools = $request['tools'] ?? null;
        $model = $request['model'] ?? null;
        if (!is_array($tools) || $tools === [] || !is_string($model)) {
            return null;
        }
        $uri = $this->client->getConfig('base_uri');
        $base = is_string($uri) || $uri instanceof UriInterface ? (string) $uri : $this->baseUri;
        $host = parse_url($base, PHP_URL_HOST);
        if (!is_string($host) || preg_match('/\A(?:api\.openai\.com|bedrock-mantle\.[a-z0-9-]+\.api\.aws)\z/i', $host) !== 1) {
            return null;
        }

        return ModelMetadata::lookup($model)?->capabilities->chatCompletionsTools;
    }

    private static function rejectedReasoningEffort(\Throwable $error): bool
    {
        $response = $error instanceof ClientException ? $error->getResponse() : null;
        if ($response === null || $response->getStatusCode() !== 400) {
            return false;
        }
        $payload = json_decode((string) $response->getBody(), true);

        return is_array($payload) && ($payload['error']['param'] ?? null) === 'reasoning_effort';
    }

    protected function path(): string
    {
        return "/v1/chat/completions";
    }

    protected function authorizationToken(): ?string
    {
        return $this->apiKey;
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    protected function chatCompletionRequest(
        array $messages,
        ?StreamOptions $options,
    ): array {
        $trailing = $options === null ? 0 : $options->dynamicTrailingBlocks;
        $messages = ModelRequest::withoutUnknownContent($messages, $trailing);
        if ($options !== null && $trailing !== $options->dynamicTrailingBlocks) {
            $options = $options->withDynamicTrailingBlocks($trailing);
        }
        $body = Json::omitNull([
            "model" => $this->modelId(),
            "messages" => $this->formatMessages($messages, $options),
            "tools" => $this->formatTools($options),
            "tool_choice" => $this->formatToolChoice($options),
        ]);

        if ($options?->structuredOutput instanceof StructuredOutputRequest) {
            $body[
                "response_format"
            ] = $options->structuredOutput->openAIResponseFormat();
        }

        if ($this->streamingEnabled()) {
            $body["stream"] = true;
        }

        $this->applyCommonConfigFields($body);
        $body = $this->mergeProviderRequestFields($body);
        if (($body['stream'] ?? false) === true && !array_key_exists('stream_options', $body)) {
            $configured = $this->configValue('streamOptions', 'stream_options', []);
            if ($configured !== null) {
                $body['stream_options'] = array_replace(['include_usage' => true], $this->configArray('streamOptions', 'stream_options'));
            }
        } elseif (($body['stream'] ?? false) !== true || $body['stream_options'] === null) {
            unset($body['stream_options']);
        }

        return $this->applyOpenAICacheConfig($body, $options);
    }

    /** @param array<string, mixed> $body */
    protected function applyCommonConfigFields(array &$body): void
    {
        $map = [
            "maxTokens" => "max_tokens",
            "temperature" => "temperature",
            "topP" => "top_p",
            "stopSequences" => "stop",
            "serviceTier" => "service_tier",
        ];
        foreach ($map as $configKey => $requestKey) {
            $snakeKey = strtolower(
                (string) preg_replace("/[A-Z]/", "_\\0", $configKey),
            );
            $value = $this->configValue($configKey, $snakeKey);
            if ($value !== null) {
                $body[$requestKey] = $value;
            }
        }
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
                "function" => ["name" => $toolChoice->name],
            ],
        };
    }

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    protected function formatMessages(
        array $messages,
        ?StreamOptions $options,
    ): array {
        $formatted = [];
        $skipped = new SkippedProviderContent();
        $reportSkips = !$this instanceof LiteLLMModel;
        $system = self::systemText($options);
        if ($system !== null) {
            $formatted[] = [
                "role" => "system",
                "content" => $system,
            ];
        }

        foreach ($messages as $message) {
            $messageContent = [];
            $toolMedia = [];
            foreach ($message->content as $block) {
                if ($block instanceof ToolResultBlock) {
                    foreach (
                        $this->formatToolResultMessages($block) as $toolMessage
                    ) {
                        if (($toolMessage['role'] ?? null) === 'user') {
                            $toolMedia[] = $toolMessage;
                        } else {
                            $formatted[] = $toolMessage;
                        }
                    }
                    continue;
                }

                if ($reportSkips) {
                    $unsupported = match (true) {
                        SkippedProviderContent::hasLocation($block) => 'media location sources',
                        $block instanceof CachePointBlock => 'cache points',
                        $block instanceof ReasoningBlock => 'reasoning blocks',
                        default => null,
                    };
                    if ($unsupported !== null) {
                        $skipped->add($unsupported);
                        continue;
                    }
                }

                $messageContent[] = $block;
            }
            array_push($formatted, ...$toolMedia);

            $toolUses = $message->toolUses();
            if ($message->role === Role::Assistant && $toolUses !== []) {
                $assistantText = $this->assistantTextContent($messageContent);
                $formatted[] = [
                    "role" => "assistant",
                    "content" => $assistantText === "" ? null : $assistantText,
                    "tool_calls" => array_map(
                        static fn(ToolUseBlock $toolUse): array => [
                            "id" => $toolUse->toolUseId,
                            "type" => "function",
                            "function" => [
                                "name" => $toolUse->name,
                                "arguments" => Json::encode($toolUse->input),
                            ],
                        ],
                        $toolUses,
                    ),
                ];
                continue;
            }

            $content = $this->formatMessageContent(
                $messageContent,
                $message->role,
            );
            if ($content !== null) {
                $formatted[] = [
                    "role" => $message->role->value,
                    "content" => $content,
                ];
            }
        }
        $skipped->log($this instanceof OpenAIModel ? 'OpenAI Chat Completions' : ($this->providerName() ?? 'OpenAI-compatible chat'));

        return $formatted;
    }

    /**
     * @param list<ContentBlock> $blocks
     * @return string|list<array<string, mixed>>|null
     */
    protected function formatMessageContent(
        array $blocks,
        Role $role,
    ): string|array|null {
        $parts = [];
        $text = "";
        $hasNativeMedia = false;

        foreach ($blocks as $block) {
            if (
                $block instanceof ToolUseBlock ||
                $block instanceof ToolResultBlock ||
                $block instanceof CachePointBlock ||
                $block instanceof ReasoningBlock
            ) {
                continue;
            }

            if ($block instanceof TextBlock) {
                $parts[] = ["type" => "text", "text" => $block->text];
                $text = $this->joinPlainText($text, $block->text);
                continue;
            }

            if ($block instanceof JsonBlock) {
                $encoded = Json::encode($block->json);
                $parts[] = ["type" => "text", "text" => $encoded];
                $text = $this->joinPlainText($text, $encoded);
                continue;
            }

            if ($block instanceof ImageBlock) {
                if ($role === Role::User) {
                    $part = $this->formatOpenAIImagePart($block);
                    if ($part !== null) {
                        $parts[] = $part;
                        $hasNativeMedia = true;
                    }
                }
                continue;
            }

            if ($block instanceof DocumentBlock) {
                if ($role === Role::User) {
                    foreach (
                        $this->formatOpenAIDocumentParts($block) as $documentPart
                    ) {
                        $parts[] = $documentPart;
                        if (($documentPart["type"] ?? null) === "text") {
                            $text = $this->joinPlainText(
                                $text,
                                (string) ($documentPart["text"] ?? ""),
                            );
                        } else {
                            $hasNativeMedia = true;
                        }
                    }
                }
                continue;
            }

            if ($block instanceof VideoBlock) {
                $encoded = Json::encode($block->toArray());
                $parts[] = ["type" => "text", "text" => $encoded];
                $text = $this->joinPlainText($text, $encoded);
                continue;
            }

            $encoded = Json::encode($block->toArray());
            $parts[] = ["type" => "text", "text" => $encoded];
            $text = $this->joinPlainText($text, $encoded);
        }

        if ($parts === []) {
            return null;
        }

        return $hasNativeMedia ? $parts : $text;
    }

    /** @param list<ContentBlock> $blocks */
    private function assistantTextContent(array $blocks): string
    {
        $text = "";
        foreach ($blocks as $block) {
            if (
                $block instanceof ToolUseBlock ||
                $block instanceof ToolResultBlock ||
                $block instanceof CachePointBlock ||
                $block instanceof ReasoningBlock
            ) {
                continue;
            }

            $text .=
                $block instanceof TextBlock
                    ? $block->text
                    : Json::encode($block->toArray());
        }

        return $text;
    }

    /** @return array<string, mixed>|null */
    private function formatOpenAIImagePart(ImageBlock $block): ?array
    {
        $url = null;
        if (
            isset($block->source["bytes"]) &&
            is_string($block->source["bytes"])
        ) {
            $mimeType = Media::mimeTypeForFormat(
                $block->format,
                "image/" . strtolower($block->format),
            );
            $url = Media::dataUrl($block->source["bytes"], $mimeType);
        } elseif (
            isset($block->source["url"]) &&
            is_string($block->source["url"])
        ) {
            $url = $block->source["url"];
        }

        if ($url === null) {
            return null;
        }

        return [
            "type" => "image_url",
            "image_url" => $this->openAIImageUrl($url),
        ];
    }

    protected function openAIImageUrl(string $url): mixed
    {
        return ["url" => $url, "detail" => "auto"];
    }

    protected function plainTextSeparator(): string
    {
        return "";
    }

    private function joinPlainText(string $text, string $next): string
    {
        if ($next === "") {
            return $text;
        }
        if ($text === "") {
            return $next;
        }

        return $text . $this->plainTextSeparator() . $next;
    }

    /** @return list<array<string, mixed>> */
    private function formatOpenAIDocumentParts(DocumentBlock $block): array
    {
        if (
            isset($block->source["bytes"]) &&
            is_string($block->source["bytes"])
        ) {
            $mimeType = Media::mimeTypeForFormat($block->format);

            return [
                [
                    "type" => "file",
                    "file" => [
                        "file_data" => Media::dataUrl(
                            $block->source["bytes"],
                            $mimeType,
                        ),
                        "filename" => str_ends_with($block->name, "." . $block->format)
                            ? $block->name
                            : $block->name . "." . $block->format,
                    ],
                ],
            ];
        }

        $text = $this->documentText($block);
        if ($text !== null) {
            return [["type" => "text", "text" => $text]];
        }

        return [];
    }

    private function documentText(DocumentBlock $block): ?string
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
    protected function formatTools(?StreamOptions $options): ?array
    {
        $toolSpecs = $options === null ? [] : $options->toolSpecs;
        if ($toolSpecs === []) {
            return null;
        }

        return array_map(function ($spec): array {
            $parameters = $this->strictToolsEnabled()
                ? $this->strictJsonSchema($spec->inputSchema)
                : $spec->inputSchema;
            $function = [
                "name" => $spec->name,
                "description" => $spec->description,
                "parameters" => $parameters,
            ];
            if ($this->strictToolsEnabled()) {
                $function["strict"] = true;
            }

            return [
                "type" => "function",
                "function" => $function,
            ];
        }, $toolSpecs);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function formatToolResultMessages(ToolResultBlock $block): array
    {
        /** @var list<array<string, mixed>> $parts */
        $parts = [];
        $hasMedia = false;
        foreach ($block->content as $item) {
            if ($item instanceof TextBlock || $item instanceof JsonBlock) {
                $this->appendAdjacentText(
                    $parts,
                    $item instanceof TextBlock
                        ? $item->text
                        : Json::encode($item->json),
                );
                continue;
            }

            if ($item instanceof ImageBlock) {
                $part = $this->formatOpenAIImagePart($item);
                if ($part !== null) {
                    $parts[] = $part;
                    $hasMedia = true;
                }
                continue;
            }

            if ($item instanceof DocumentBlock) {
                foreach (
                    $this->formatOpenAIDocumentParts($item) as $documentPart
                ) {
                    $parts[] = $documentPart;
                    if (($documentPart["type"] ?? null) !== "text") {
                        $hasMedia = true;
                    }
                }
                continue;
            }

            if (
                $item instanceof CachePointBlock ||
                $item instanceof ReasoningBlock
            ) {
                continue;
            }

            $this->appendAdjacentText($parts, Json::encode($item->toArray()));
        }

        if (!$hasMedia) {
            $text = "";
            foreach ($parts as $part) {
                if (($part["type"] ?? null) === "text") {
                    $piece = (string) ($part["text"] ?? "");
                    $text = $text === "" ? $piece : $text . "\n" . $piece;
                }
            }

            return [
                [
                    "role" => "tool",
                    "tool_call_id" => $block->toolUseId,
                    "content" => $text,
                ],
            ];
        }

        $images = [];
        $rest = [];
        foreach ($parts as $part) {
            if (($part["type"] ?? null) === "image_url") {
                $images[] = $part;
            } else {
                $rest[] = $part;
            }
        }

        if ($images !== []) {
            $rest[] = [
                "type" => "text",
                "text" =>
                    "Tool successfully returned an image. The image is being provided in the following user message.",
            ];
        }

        $messages = [
            [
                "role" => "tool",
                "tool_call_id" => $block->toolUseId,
                "content" => $rest,
            ],
        ];
        if ($images !== []) {
            $messages[] = ["role" => "user", "content" => $images];
        }

        return $messages;
    }

    /**
     * @param list<array<string, mixed>> $parts
     */
    private function appendAdjacentText(array &$parts, string $text): void
    {
        $last = array_key_last($parts);
        if ($last !== null && ($parts[$last]["type"] ?? null) === "text") {
            $parts[$last]["text"] =
                (string) $parts[$last]["text"] . "\n" . $text;

            return;
        }

        $parts[] = ["type" => "text", "text" => $text];
    }

    /**
     * @param array<string, mixed> $data
     * @return iterable<ModelStreamEvent>
     */
    protected function emitChatCompletionResponse(
        array $data,
        int|float $started,
    ): iterable {
        $choice = $data["choices"][0] ?? null;
        if (!is_array($choice)) {
            throw new \RuntimeException(
                "OpenAI-compatible response did not include a choice.",
            );
        }

        $message = is_array($choice["message"] ?? null)
            ? $choice["message"]
            : [];
        yield new ModelMessageStartEvent(Role::Assistant);
        $reasoning = $this->openAIReasoningText($message);
        if ($reasoning !== null) {
            yield new ModelContentBlockStartEvent();
            yield new ModelContentBlockDeltaEvent([
                "type" => "reasoningContentDelta",
                "text" => $reasoning,
            ]);
            yield new ModelContentBlockStopEvent();
        }

        $content = isset($message["content"])
            ? (string) $message["content"]
            : "";
        if ($content !== "") {
            yield new ModelContentBlockStartEvent();
            yield new ModelContentBlockDeltaEvent([
                "type" => "textDelta",
                "text" => $content,
            ]);
            yield new ModelContentBlockStopEvent();
        }

        $toolCalls = is_array($message["tool_calls"] ?? null)
            ? $message["tool_calls"]
            : [];
        foreach ($toolCalls as $toolCall) {
            if (is_array($toolCall)) {
                yield from $this->emitChatToolCall([$toolCall]);
            }
        }

        $finishReason = (string) ($choice["finish_reason"] ?? "stop");
        yield new ModelMessageStopEvent(
            self::chatStopReason($finishReason, $toolCalls !== []),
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

    /**
     * @param iterable<array{event: ?string, data: string}> $events
     * @return iterable<ModelStreamEvent>
     */
    private function streamChatCompletionSse(
        iterable $events,
        int|float $started,
    ): iterable {
        $messageStarted = false;
        $textOpen = false;
        $reasoningOpen = false;
        $toolCalls = [];
        $finished = false;
        $usage = null;
        $lastChunk = [];

        foreach ($events as $event) {
            if ($event["data"] === "[DONE]") {
                break;
            }

            $chunk = Json::decodeObject($event["data"]);
            $this->throwIfProviderErrorResponse($chunk, "openai");
            $lastChunk = $chunk;
            if (is_array($chunk["usage"] ?? null)) {
                $usage = Usage::fromProviderPayload($chunk["usage"]);
            }
            if ($finished) {
                continue;
            }

            $choice = $chunk["choices"][0] ?? null;
            if (!is_array($choice)) {
                continue;
            }

            if (!$messageStarted) {
                yield new ModelMessageStartEvent(Role::Assistant);
                $messageStarted = true;
            }

            $delta = is_array($choice["delta"] ?? null) ? $choice["delta"] : [];
            $reasoning = $this->openAIReasoningText($delta);
            if ($reasoning !== null) {
                if ($textOpen) {
                    yield new ModelContentBlockStopEvent();
                    $textOpen = false;
                }
                if (!$reasoningOpen) {
                    yield new ModelContentBlockStartEvent();
                    $reasoningOpen = true;
                }
                yield new ModelContentBlockDeltaEvent([
                    "type" => "reasoningContentDelta",
                    "text" => $reasoning,
                ]);
            }

            if (isset($delta["content"]) && (string) $delta["content"] !== "") {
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
                    "text" => (string) $delta["content"],
                ]);
            }

            if (is_array($delta["tool_calls"] ?? null)) {
                foreach ($delta["tool_calls"] as $toolCall) {
                    if (is_array($toolCall)) {
                        $toolCalls[(int) ($toolCall['index'] ?? 0)][] = $toolCall;
                    }
                }
            }

            $finishReason = $choice['finish_reason'] ?? null;
            if (is_string($finishReason) && $finishReason !== '') {
                $finished = true;
                yield from $this->finishStreamingChat($textOpen || $reasoningOpen, $toolCalls, $finishReason, $chunk);
            }
        }

        if (!$messageStarted) {
            yield new ModelMessageStartEvent(Role::Assistant);
        }
        if (!$finished) {
            yield from $this->finishStreamingChat($textOpen || $reasoningOpen, $toolCalls, 'stop', $lastChunk);
        }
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
     * @param array<int, list<array<string, mixed>>> $toolCalls
     * @param array<string, mixed> $chunk
     * @return iterable<ModelStreamEvent>
     */
    private function finishStreamingChat(bool $contentOpen, array $toolCalls, string $reason, array $chunk): iterable
    {
        if ($contentOpen) {
            yield new ModelContentBlockStopEvent();
        }
        foreach ($toolCalls as $deltas) {
            yield from $this->emitChatToolCall($deltas);
        }

        yield new ModelMessageStopEvent(self::chatStopReason($reason, $toolCalls !== []), $this->extractAdditionalResponseFields($chunk));
    }

    /**
     * @param list<array<string, mixed>> $deltas
     * @return iterable<ModelStreamEvent>
     */
    private function emitChatToolCall(array $deltas): iterable
    {
        $id = '';
        $name = '';
        $arguments = [];
        $providerFields = [];
        foreach ($deltas as $delta) {
            if ($id === '' && is_string($delta['id'] ?? null)) {
                $id = $delta['id'];
            }
            if (is_array($delta['provider_specific_fields'] ?? null)) {
                $providerFields = array_replace($providerFields, $delta['provider_specific_fields']);
            }
            $function = $delta['function'] ?? null;
            if (!is_array($function)) {
                continue;
            }
            if ($name === '' && is_string($function['name'] ?? null)) {
                $name = $function['name'];
            }
            if (is_string($function['arguments'] ?? null) && $function['arguments'] !== '') {
                $arguments[] = $function['arguments'];
            }
        }
        $id = $id === '' ? uniqid('tool_', true) : $id;
        yield new ModelContentBlockStartEvent(Json::omitNull([
            'type' => 'toolUseStart',
            'name' => $name,
            'toolUseId' => $id,
            'reasoningSignature' => $this->chatToolReasoningSignature($id, $providerFields),
        ]));
        foreach ($arguments as $fragment) {
            yield new ModelContentBlockDeltaEvent(['type' => 'toolUseInputDelta', 'input' => $fragment]);
        }
        yield new ModelContentBlockStopEvent();
    }

    /** @param array<array-key, mixed> $providerFields */
    protected function chatToolReasoningSignature(string $id, array $providerFields): ?string
    {
        return null;
    }

    private static function chatStopReason(string $finishReason, bool $hasTools): StopReason
    {
        $reason = StopReason::fromProvider($finishReason);

        return $hasTools && $reason === StopReason::EndTurn ? StopReason::ToolUse : $reason;
    }

    /** @param array<string, mixed> $payload */
    protected function openAIReasoningText(array $payload): ?string
    {
        foreach (["reasoning_content", "reasoning"] as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && $value !== "") {
                return $value;
            }
        }

        return null;
    }
}
