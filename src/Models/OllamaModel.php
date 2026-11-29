<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;

final class OllamaModel extends Model
{
    private ClientInterface $client;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        string $modelId = "llama3.1",
        string $baseUri = "http://localhost:11434",
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct(["modelId" => $modelId] + $additionalConfig);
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
        $payload = $this->ollamaRequest($messages, $options);
        $response = $this->client->request("POST", "/api/chat", [
            "json" => $payload,
            "stream" => ($payload["stream"] ?? false) === true,
        ]);
        $stream = new ProviderResponseStream($response, $signal);
        try {
            if ($stream->isJsonLines(detect: ($payload['stream'] ?? false) === true)) {
                yield from $this->emitOllamaEvents($stream->jsonLines(), $started);
                return;
            }
            $rawBody = $stream->contents();
            if (!$signal?->isCancelled()) {
                $events = ProviderStreamDecoder::isSingleJsonDocument($rawBody)
                    ? [Json::decodeObject($rawBody)] : ProviderStreamDecoder::jsonLines($rawBody);
                yield from $this->emitOllamaEvents($events, $started);
            }
        } finally {
            $stream->close();
        }
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function ollamaRequest(
        array $messages,
        ?StreamOptions $options,
    ): array {
        $payload = Json::omitNull([
            "model" => $this->modelId(),
            "stream" => $this->streamingEnabled(),
            "messages" => $this->formatMessages($messages, $options),
            "tools" => $this->formatTools($options),
            "tool_choice" => $this->formatToolChoice($options),
            "keep_alive" => $this->configValue("keepAlive", "keep_alive"),
            "think" => $this->configValue("think"),
        ]);

        $requestOptions = $this->ollamaOptions();
        if ($requestOptions !== []) {
            $payload["options"] = $requestOptions;
        }

        $payload = array_replace(
            $payload,
            $this->additionalRequestFields(),
            $this->configArray("additionalArgs", "additional_args"),
        );
        if ($options?->structuredOutput !== null) {
            $payload['format'] = $options->structuredOutput->schema;
            $payload['stream'] = false;
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function ollamaOptions(): array
    {
        $options = $this->configArray("options");
        foreach (
            [
            "maxTokens" => "num_predict",
            "temperature" => "temperature",
            "topP" => "top_p",
            "stopSequences" => "stop",
            ] as $configKey => $requestKey
        ) {
            $snakeKey = strtolower(
                (string) preg_replace("/[A-Z]/", "_\\0", $configKey),
            );
            $value = $this->configValue($configKey, $snakeKey);
            if ($value !== null) {
                $options[$requestKey] = $value;
            }
        }

        return $options;
    }

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    private function formatMessages(
        array $messages,
        ?StreamOptions $options,
    ): array {
        $messages = ModelRequest::withoutUnknownContent($messages);
        $formatted = [];
        $systemPrompt = $options?->systemPrompt;
        if ($options?->structuredOutput !== null) {
            $systemPrompt = $options->structuredOutput->schemaInstructions($systemPrompt);
        }
        if (is_string($systemPrompt)) {
            $formatted[] = [
                "role" => "system",
                "content" => $systemPrompt,
            ];
        }

        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolResultBlock) {
                    $formatted[] = [
                        "role" => "tool",
                        "tool_call_id" => $block->toolUseId,
                        "content" => $this->stringifyBlocks($block->content),
                    ];
                    continue;
                }
            }

            $toolUses = $message->toolUses();
            if ($message->role === Role::Assistant && $toolUses !== []) {
                $formatted[] = [
                    "role" => "assistant",
                    "content" =>
                        $message->text() === "" ? null : $message->text(),
                    "tool_calls" => array_map(
                        static fn(ToolUseBlock $toolUse): array => [
                            "function" => [
                                "name" => $toolUse->name,
                                "arguments" => $toolUse->input,
                            ],
                        ],
                        $toolUses,
                    ),
                ];
                continue;
            }

            if ($message->role !== Role::Assistant || $message->text() !== "") {
                $formatted[] = [
                    "role" => $message->role->value,
                    "content" => $message->text(),
                ];
            }
        }

        return $formatted;
    }

    /** @return list<array<string, mixed>>|null */
    private function formatTools(?StreamOptions $options): ?array
    {
        $toolSpecs = $options === null ? [] : $options->toolSpecs;
        if ($toolSpecs === []) {
            return null;
        }

        return array_map(function ($spec): array {
            return [
                "type" => "function",
                "function" => [
                    "name" => $spec->name,
                    "description" => $spec->description,
                    "parameters" => $this->strictToolsEnabled()
                        ? $this->strictJsonSchema($spec->inputSchema)
                        : $spec->inputSchema,
                ],
            ];
        }, $toolSpecs);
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

    /** @param list<\Strands\Messages\ContentBlock> $blocks */
    private function stringifyBlocks(array $blocks): string
    {
        $text = "";
        foreach ($blocks as $block) {
            $text .=
                $block instanceof TextBlock
                    ? $block->text
                    : Json::encode($block->toArray());
        }

        return $text;
    }

    /**
     * @param iterable<array<string, mixed>> $events
     * @return iterable<ModelStreamEvent>
     */
    private function emitOllamaEvents(
        iterable $events,
        int|float $started,
    ): iterable {
        yield new ModelMessageStartEvent(Role::Assistant);
        $openType = null;
        $toolUse = false;
        $lastEvent = [];

        foreach ($events as $event) {
            $this->throwIfProviderErrorResponse($event, 'ollama');
            $lastEvent = $event;
            $message = is_array($event["message"] ?? null)
                ? $event["message"]
                : [];
            $deltas = [
                'reasoningContentDelta' => $message['thinking'] ?? null,
                'textDelta' => $message['content'] ?? $event['response'] ?? null,
            ];
            foreach ($deltas as $type => $text) {
                if (!is_string($text) || $text === '') {
                    continue;
                }
                if ($openType !== $type) {
                    if ($openType !== null) {
                        yield new ModelContentBlockStopEvent();
                    }
                    yield new ModelContentBlockStartEvent();
                    $openType = $type;
                }
                yield new ModelContentBlockDeltaEvent(['type' => $type, 'text' => $text]);
            }

            foreach (
                $this->toolCallsFromMessage($message) as $index => $toolCall
            ) {
                if ($openType !== null) {
                    yield new ModelContentBlockStopEvent();
                    $openType = null;
                }
                $toolUse = true;
                yield from $this->emitToolCall($toolCall, (string) $index);
            }
            if (($event['done'] ?? false) === true) {
                break;
            }
        }

        if ($openType !== null) {
            yield new ModelContentBlockStopEvent();
        }
        $stopReason = match (true) {
            $toolUse => StopReason::ToolUse,
            in_array($lastEvent['done_reason'] ?? null, ['length', 'max_tokens'], true) => StopReason::MaxTokens,
            default => StopReason::EndTurn,
        };
        yield new ModelMessageStopEvent(
            $stopReason,
            $this->extractAdditionalResponseFields($lastEvent),
        );
        yield from $this->emitOllamaMetadata($lastEvent, $started);
    }

    /**
     * @param array<string, mixed> $message
     * @return list<array<string, mixed>>
     */
    private function toolCallsFromMessage(array $message): array
    {
        $toolCalls = $message["tool_calls"] ?? ($message["toolCalls"] ?? []);
        if (!is_array($toolCalls)) {
            return [];
        }

        return array_values(
            array_filter(
                $toolCalls,
                static fn(mixed $toolCall): bool => is_array($toolCall),
            ),
        );
    }

    /**
     * @param array<string, mixed> $toolCall
     * @return iterable<ModelStreamEvent>
     */
    private function emitToolCall(array $toolCall, string $index): iterable
    {
        $function = is_array($toolCall["function"] ?? null)
            ? $toolCall["function"]
            : $toolCall;
        yield new ModelContentBlockStartEvent([
            "type" => "toolUseStart",
            "name" => (string) ($function["name"] ?? ""),
            "toolUseId" =>
                (string) ($toolCall["id"] ?? "ollama_tool_" . $index),
        ]);
        $arguments = $function["arguments"] ?? [];
        yield new ModelContentBlockDeltaEvent([
            "type" => "toolUseInputDelta",
            "input" => is_string($arguments)
                ? $arguments
                : Json::encode($arguments),
        ]);
        yield new ModelContentBlockStopEvent();
    }

    /**
     * @param array<string, mixed> $data
     * @return iterable<ModelStreamEvent>
     */
    private function emitOllamaMetadata(
        array $data,
        int|float $started,
    ): iterable {
        $inputTokens = (int) ($data["prompt_eval_count"] ?? 0);
        $outputTokens = (int) ($data["eval_count"] ?? 0);
        if ($inputTokens > 0 || $outputTokens > 0) {
            // Applicability: Ollama publishes no total counter at all, only the two eval
            // counts, so there is no provider total to parse. The Usage stays on the
            // derived total, which for a cache-free payload is identical to what Ollama
            // would have reported anyway.
            yield new ModelMetadataEvent(
                new Usage($inputTokens, $outputTokens),
                new Metrics(
                    ((float) hrtime(true) - (float) $started) / 1_000_000,
                ),
            );
        }
    }
}
