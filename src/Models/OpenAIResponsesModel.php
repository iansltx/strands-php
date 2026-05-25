<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Support\Json;

final class OpenAIResponsesModel extends Model
{
    private ClientInterface $client;
    private string $apiKey;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = "gpt-4.1-mini",
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct(["modelId" => $modelId] + $additionalConfig);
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

    public function isStateful(): bool
    {
        return true;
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
                "Authorization" => "Bearer " . $this->apiKey,
                "Content-Type" => "application/json",
            ],
            "json" => $body,
        ];
        if (($body["stream"] ?? false) === true) {
            $requestOptions["stream"] = true;
        }

        $response = $this->client->request(
            "POST",
            "/v1/responses",
            $requestOptions,
        );
        $rawBody = (string) $response->getBody();
        if (ProviderStreamDecoder::isSse($rawBody)) {
            yield from $this->streamResponsesSse($rawBody, $started, $options);

            return;
        }

        yield from $this->emitResponsesPayload(
            Json::decodeObject($rawBody),
            $started,
            $options,
        );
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

        $previousResponseId = $options?->modelState?->get("response_id");
        if (is_string($previousResponseId) && $previousResponseId !== "") {
            $body["previous_response_id"] = $previousResponseId;
        }

        if ($this->streamingEnabled()) {
            $body["stream"] = true;
        }

        $serviceTier = $this->configValue("serviceTier", "service_tier");
        if ($serviceTier !== null) {
            $body["service_tier"] = $serviceTier;
        }

        return $this->mergeProviderRequestFields($body);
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
            foreach ($message->content as $block) {
                if ($block instanceof ToolResultBlock) {
                    $parts[] = [
                        "type" => "function_call_output",
                        "call_id" => $block->toolUseId,
                        "output" => $this->stringifyToolResult($block),
                    ];
                    continue;
                }

                $text =
                    $block instanceof TextBlock
                        ? $block->text
                        : Json::encode($block->toArray());
                $parts[] = [
                    "type" =>
                        $message->role === Role::Assistant
                            ? "output_text"
                            : "input_text",
                    "text" => $text,
                ];
            }

            $formatted[] = [
                "role" => $message->role->value,
                "content" => $parts,
            ];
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

    private function stringifyToolResult(ToolResultBlock $toolResult): string
    {
        $chunks = [];
        foreach ($toolResult->content as $block) {
            $chunks[] =
                $block instanceof TextBlock
                    ? $block->text
                    : Json::encode($block->toArray());
        }

        return implode("\n", $chunks);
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
        if ($options?->modelState !== null && isset($data["id"])) {
            $options->modelState->set("response_id", (string) $data["id"]);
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
            $toolUse ? StopReason::ToolUse : StopReason::EndTurn,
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
        $stopReason = StopReason::EndTurn;

        foreach (ProviderStreamDecoder::sseEvents($body) as $event) {
            if ($event["data"] === "[DONE]") {
                break;
            }

            $payload = Json::decodeObject($event["data"]);
            $eventName = $event["event"] ?? (string) ($payload["type"] ?? "");
            $response = is_array($payload["response"] ?? null)
                ? $payload["response"]
                : [];
            if ($options?->modelState !== null && isset($response["id"])) {
                $options->modelState->set(
                    "response_id",
                    (string) $response["id"],
                );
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
                if ($options?->modelState !== null && isset($response["id"])) {
                    $options->modelState->set(
                        "response_id",
                        (string) $response["id"],
                    );
                }
                if (is_array($response["usage"] ?? null)) {
                    $usage = Usage::fromArray($response["usage"]);
                }
                continue;
            }

            if ($eventName === "response.failed") {
                $stopReason = StopReason::Error;
            }
        }

        if ($textOpen || $toolOpen) {
            yield new ModelContentBlockStopEvent();
        }

        yield new ModelMessageStopEvent(
            $toolUse ? StopReason::ToolUse : $stopReason,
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
