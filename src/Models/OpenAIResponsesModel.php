<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\CachePointBlock;
use Strands\Messages\CitationsBlock;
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
use Strands\Support\Json;
use Strands\Support\Media;

final class OpenAIResponsesModel extends Model
{
    private ClientInterface $client;
    private string $apiKey;
    private ?BedrockMantleConfig $bedrockMantle = null;
    private string $requestPath = "/v1/responses";

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = "gpt-4.1-mini",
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
            $this->apiKey = "";
            $this->requestPath =
                BedrockMantle::basePath($modelId, $bedrockMantle->endpoint) .
                "/responses";
            $this->client =
                $client ??
                new Client([
                    "base_uri" => BedrockMantle::origin(
                        BedrockMantle::region($bedrockMantle),
                        $bedrockMantle->endpoint,
                    ),
                ]);

            return;
        }

        $apiKey ??=
            getenv("OPENAI_API_KEY") !== false
                ? (string) getenv("OPENAI_API_KEY")
                : null;
        if ($apiKey === null || $apiKey === "") {
            throw new ConfigurationException(
                "OpenAI API key must be provided or set in OPENAI_API_KEY.",
            );
        }
        $this->apiKey = $apiKey;
        $this->client =
            $client ?? new Client(["base_uri" => "https://api.openai.com"]);
    }

    private function bearerToken(): string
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
        $started = hrtime(true);
        $body = $this->responsesRequest($messages, $options);
        $requestOptions = [
            "headers" => [
                "Authorization" => "Bearer " . $this->bearerToken(),
                "Content-Type" => "application/json",
            ],
            "json" => $body,
        ];
        if (($body["stream"] ?? false) === true) {
            $requestOptions["stream"] = true;
        }

        try {
            $response = $this->client->request(
                "POST",
                $this->requestPath,
                $requestOptions,
            );
            $rawBody = (string) $response->getBody();
            if (ProviderStreamDecoder::isSse($rawBody)) {
                yield from $this->streamResponsesSse($rawBody, $started, $options);

                return;
            }

            yield from $this->emitResponsesPayload(Json::decodeObject($rawBody), $started, $options);
        } catch (\Throwable $exception) {
            throw $this->mapProviderException($exception, "openai");
        }
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function responsesRequest(
        array $messages,
        ?StreamOptions $options,
    ): array {
        $body = Json::omitNull([
            "model" => $this->modelId(),
            "input" => $this->formatMessages($messages),
            "tools" => $this->formatTools($options),
            "tool_choice" => $this->formatToolChoice($options),
        ]);
        if (is_string($options?->systemPrompt)) {
            $body["instructions"] = $options->systemPrompt;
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

        $body = $this->mergeProviderRequestFields($body);
        $body["store"] = $this->isStateful();
        $previousResponseId = $options?->modelState?->get("response_id");
        if ($this->isStateful() && is_string($previousResponseId) && $previousResponseId !== "") {
            $body["previous_response_id"] = $previousResponseId;
        }

        return $this->applyOpenAICacheConfig($body, $options);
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
    private function formatMessages(array $messages): array
    {
        $formatted = [];
        foreach ($messages as $message) {
            $parts = [];
            $toolCalls = [];
            $toolResults = [];
            foreach ($message->content as $block) {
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

            if (($item["type"] ?? null) === "message") {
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

    /** @return iterable<ModelStreamEvent> */
    private function streamResponsesSse(
        string $body,
        int|float $started,
        ?StreamOptions $options,
    ): iterable {
        yield new ModelMessageStartEvent(Role::Assistant);
        $textOpen = false;
        $toolOpen = false;
        $toolUse = false;
        $toolArgumentDeltaEmitted = false;
        $usage = null;
        $completedResponse = [];

        foreach (ProviderStreamDecoder::sseEvents($body) as $event) {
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

            if ($eventName === "response.output_text.delta") {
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

            $item = is_array($payload["item"] ?? null) ? $payload["item"] : [];
            if (
                $eventName === "response.output_item.added" &&
                ($item["type"] ?? null) === "function_call"
            ) {
                if ($textOpen) {
                    yield new ModelContentBlockStopEvent();
                    $textOpen = false;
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
