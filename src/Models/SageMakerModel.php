<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\JsonValidationError;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelNetworkError;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;

final class SageMakerModel extends Model
{
    private ClientInterface $client;
    private string $region;
    private string $accessKeyId;
    private string $secretAccessKey;
    private ?string $sessionToken;

    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        private readonly string $endpointName,
        ?string $region = null,
        ?string $accessKeyId = null,
        ?string $secretAccessKey = null,
        ?string $sessionToken = null,
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct(["modelId" => $endpointName] + $additionalConfig);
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
        $this->client = $client ?? $this->createHttpClient('https://runtime.sagemaker.' . $this->region . '.amazonaws.com');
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
        $body = Json::encode($this->sagemakerPayload($messages, $options));
        $path =
            "/endpoints/" .
            rawurlencode($this->endpointName) .
            ($this->streamingEnabled()
                ? "/invocations-response-stream"
                : "/invocations");
        $headers = $this->signedHeaders(
            "POST",
            $path,
            $body,
            $this->sagemakerHeaders(),
        );
        try {
            $response = $this->client->request('POST', $path, [
                'headers' => $headers,
                'body' => $body,
                'stream' => $this->streamingEnabled(),
            ]);
            if ($response->getStatusCode() >= 400) {
                throw new RequestException('SageMaker request failed.', new Request('POST', $path), $response);
            }
        } catch (RequestException $exception) {
            throw $this->mapSageMakerError($exception);
        } catch (ConnectException $exception) {
            throw new ModelNetworkError($exception->getMessage(), 0, $exception);
        }

        $stream = new ProviderResponseStream($response, $signal);
        try {
            if ($stream->isAwsEventStream()) {
                $frames = AwsEventStreamDecoder::frames($stream->chunks(), $signal);
                yield from $this->streamSageMakerEvents(SageMakerResponseStream::events(SageMakerResponseStream::payloads($frames)), $started);
            } elseif ($stream->isSse() || $stream->isJsonLines(detect: true)) {
                yield from $this->streamSageMakerEvents(SageMakerResponseStream::events($stream->chunks()), $started);
            } else {
                $raw = $stream->contents();
                if (!$signal?->isCancelled()) {
                    $data = Json::decodeObject($raw);
                    $this->throwIfProviderErrorResponse($data, 'sagemaker');
                    yield from $this->emitSageMakerResponse($data, $started);
                }
            }
        } finally {
            $stream->close();
        }
    }

    private function mapSageMakerError(RequestException $exception): ModelException
    {
        $response = $exception->getResponse();
        if ($response?->getStatusCode() === 424) {
            $raw = (string) $response->getBody();
            try {
                $details = array_change_key_case(Json::decodeObject($raw), CASE_LOWER);
                if (in_array($details['originalstatuscode'] ?? null, [429, '429'], true)) {
                    $message = $details['originalmessage'] ?? $details['message'] ?? null;

                    return new ModelThrottledError(is_string($message) ? $message : 'SageMaker model container throttled the request.', 429, $exception);
                }
            } catch (JsonValidationError) {
                // Propagate the underlying service failure if the response has no container details.
            }
        }

        return $this->mapProviderException($exception, 'sagemaker');
    }

    /**
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private function sagemakerPayload(
        array $messages,
        ?StreamOptions $options,
    ): array {
        $toolSpecs = $options === null ? [] : $options->toolSpecs;
        $payload = Json::omitNull([
            "messages" => $this->formatMessages($messages, $options),
            "tools" => $this->formatTools($options),
            "tool_choice" =>
                $toolSpecs === [] ? null : $this->formatToolChoice($options),
            "stream" => $this->streamingEnabled(),
            "system" => $options?->systemPrompt,
            "service_tier" => $this->configValue("serviceTier", "service_tier"),
        ]);

        $parameters = $this->params();
        foreach (
            [
            "maxTokens" => "max_tokens",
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
                $parameters[$requestKey] = $value;
            }
        }
        if ($parameters !== []) {
            $payload["parameters"] = $parameters;
        }

        return array_replace(
            $payload,
            $this->additionalRequestFields(),
            $this->configArray("additionalArgs", "additional_args"),
        );
    }

    /** @return array<string, string> */
    private function sagemakerHeaders(): array
    {
        $headers = ['accept' => 'application/json', 'x-amzn-sagemaker-accept' => 'application/json'];
        foreach (
            [
            "targetModel" => [
                "target_model",
                "x-amzn-sagemaker-target-model",
            ],
            "targetVariant" => [
                "target_variant",
                "x-amzn-sagemaker-target-variant",
            ],
            "inferenceComponentName" => [
                "inference_component_name",
                "x-amzn-sagemaker-inference-component",
            ],
            "customAttributes" => [
                "custom_attributes",
                "x-amzn-sagemaker-custom-attributes",
            ],
            ] as $camelKey => [$snakeKey, $headerName]
        ) {
            $value = $this->configValue($camelKey, $snakeKey);
            if (is_string($value) && $value !== "") {
                $headers[$headerName] = $value;
            }
        }

        return $headers;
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
        if (is_string($options?->systemPrompt)) {
            $formatted[] = [
                "role" => "system",
                "content" => $options->systemPrompt,
            ];
        }

        $userToolResults = $this->configBool('toolResultsAsUserMessages', 'tool_results_as_user_messages');
        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolResultBlock) {
                    $content = $this->stringifyBlocks($block->content);
                    $formatted[] = $userToolResults ? [
                        'role' => 'user',
                        'content' => "Tool call ID '" . $block->toolUseId . "' returned: " . $content,
                    ] : [
                        "role" => "tool",
                        "tool_call_id" => $block->toolUseId,
                        "content" => $content,
                    ];
                    continue;
                }
            }

            $toolUses = $message->toolUses();
            if ($message->role === Role::Assistant && $toolUses !== []) {
                $formatted[] = Json::omitNull([
                    "role" => "assistant",
                    "content" =>
                        $message->text() === "" ? null : $message->text(),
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
                ]);
                continue;
            }

            if ($message->text() !== '') {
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
            $function = [
                "name" => $spec->name,
                "description" => $spec->description,
                "parameters" => $this->strictToolsEnabled()
                    ? $this->strictJsonSchema($spec->inputSchema)
                    : $spec->inputSchema,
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

    private function formatToolChoice(?StreamOptions $options): mixed
    {
        $toolChoice = $options?->toolChoice;
        if ($toolChoice === null) {
            return "auto";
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
     * @param array<string, mixed> $data
     * @return iterable<ModelStreamEvent>
     */
    private function emitSageMakerResponse(
        array $data,
        int|float $started,
    ): iterable {
        $choice = is_array($data["choices"][0] ?? null)
            ? $data["choices"][0]
            : null;
        if ($choice !== null) {
            yield from $this->emitOpenAICompatiblePayload($data, $started);

            return;
        }

        $text =
            (string) ($data["generated_text"] ??
                ($data["text"] ?? ($data["content"] ?? "")));

        yield new ModelMessageStartEvent(Role::Assistant);
        if ($text !== "") {
            yield new ModelContentBlockStartEvent();
            yield new ModelContentBlockDeltaEvent([
                "type" => "textDelta",
                "text" => $text,
            ]);
            yield new ModelContentBlockStopEvent();
        }
        yield new ModelMessageStopEvent(
            StopReason::EndTurn,
            $this->extractAdditionalResponseFields($data),
        );
        yield new ModelMetadataEvent(
            null,
            new Metrics(((float) hrtime(true) - (float) $started) / 1_000_000),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return iterable<ModelStreamEvent>
     */
    private function emitOpenAICompatiblePayload(
        array $data,
        int|float $started,
    ): iterable {
        $choice = is_array($data["choices"][0] ?? null)
            ? $data["choices"][0]
            : [];
        $message = is_array($choice["message"] ?? null)
            ? $choice["message"]
            : [];
        yield new ModelMessageStartEvent(Role::Assistant);
        $reasoning = $this->reasoningText($message);
        if ($reasoning !== null) {
            yield new ModelContentBlockStartEvent();
            yield new ModelContentBlockDeltaEvent([
                "type" => "reasoningContentDelta",
                "text" => $reasoning,
            ]);
            yield new ModelContentBlockStopEvent();
        }
        $content = (string) ($message["content"] ?? "");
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
        foreach ($toolCalls as $index => $toolCall) {
            if (is_array($toolCall)) {
                yield from $this->emitToolCall([$toolCall], (string) $index);
            }
        }

        yield new ModelMessageStopEvent(
            self::stopReason((string) ($choice['finish_reason'] ?? 'stop'), $toolCalls !== []),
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
     * @param iterable<array<string, mixed>> $events
     * @return iterable<ModelStreamEvent>
     */
    private function streamSageMakerEvents(
        iterable $events,
        int|float $started,
    ): iterable {
        $messageStarted = false;
        $textOpen = false;
        $reasoningOpen = false;
        $toolCalls = [];
        $finishReason = null;
        $usage = null;
        $lastEvent = [];

        foreach ($events as $event) {
            $this->throwIfProviderErrorResponse($event, 'sagemaker');
            if (!$messageStarted) {
                // A container can return a complete Chat Completions document on the streaming endpoint.
                if (is_array($event['choices'][0]['message'] ?? null)) {
                    yield from $this->emitOpenAICompatiblePayload($event, $started);
                    return;
                }
                yield new ModelMessageStartEvent(Role::Assistant);
                $messageStarted = true;
            }
            $lastEvent = $event;
            if (is_array($event["usage"] ?? null)) {
                $usage = Usage::fromProviderPayload($event["usage"]);
            }
            if ($finishReason !== null) {
                continue;
            }

            $choice = is_array($event["choices"][0] ?? null)
                ? $event["choices"][0]
                : null;
            if ($choice !== null) {
                $delta = is_array($choice["delta"] ?? null)
                    ? $choice["delta"]
                    : [];
                $reasoning = $this->reasoningText($delta);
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
                if (
                    isset($delta["content"]) &&
                    (string) $delta["content"] !== ""
                ) {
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

                $calls = $delta['tool_calls'] ?? null;
                if (is_array($calls)) {
                    foreach (array_is_list($calls) ? $calls : [$calls] as $index => $toolCall) {
                        if (is_array($toolCall)) {
                            $toolCalls[(int) ($toolCall['index'] ?? $index)][] = $toolCall;
                        }
                    }
                }
                if (is_array($choice['usage'] ?? null)) {
                    $usage ??= Usage::fromProviderPayload($choice['usage']);
                }

                if (isset($choice["finish_reason"])) {
                    $finishReason = (string) $choice["finish_reason"];
                }
                continue;
            }

            $tokenText =
                $event["token"]["text"] ??
                ($event["outputs"] ?? ($event["generated_text"] ?? null));
            if (is_string($tokenText) && $tokenText !== "") {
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
                    "text" => $tokenText,
                ]);
            }
        }

        if (!$messageStarted) {
            yield new ModelMessageStartEvent(Role::Assistant);
        }
        if ($textOpen || $reasoningOpen) {
            yield new ModelContentBlockStopEvent();
        }
        foreach ($toolCalls as $index => $deltas) {
            yield from $this->emitToolCall($deltas, (string) $index);
        }
        yield new ModelMessageStopEvent(
            self::stopReason($finishReason ?? 'stop', $toolCalls !== []),
            $this->extractAdditionalResponseFields($lastEvent),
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
     * @param list<array<string, mixed>> $deltas
     * @return iterable<ModelStreamEvent>
     */
    private function emitToolCall(array $deltas, string $index): iterable
    {
        $id = null;
        $name = null;
        $fragments = [];
        foreach ($deltas as $delta) {
            $function = is_array($delta['function'] ?? null) ? $delta['function'] : $delta;
            if (is_string($delta['id'] ?? null) && $delta['id'] !== '') {
                $id ??= $delta['id'];
            }
            if (is_string($function['name'] ?? null) && $function['name'] !== '') {
                $name ??= $function['name'];
            }
            if (isset($function['arguments'])) {
                $fragments[] = is_string($function['arguments']) ? $function['arguments'] : Json::encode($function['arguments']);
            }
        }
        if ($name === null) {
            throw new ModelException('The SageMaker model did not provide a tool name.');
        }
        yield new ModelContentBlockStartEvent([
            'type' => 'toolUseStart',
            'name' => $name,
            'toolUseId' => $id ?? 'sagemaker_tool_' . $index,
        ]);
        foreach ($fragments as $fragment) {
            yield new ModelContentBlockDeltaEvent(['type' => 'toolUseInputDelta', 'input' => $fragment]);
        }
        yield new ModelContentBlockStopEvent();
    }

    private static function stopReason(string $finishReason, bool $hasTools): StopReason
    {
        $reason = StopReason::fromProvider($finishReason);

        return $reason === StopReason::EndTurn && ($hasTools || $finishReason === 'tool_calls') ? StopReason::ToolUse : $reason;
    }

    /** @param array<string, mixed> $payload */
    private function reasoningText(array $payload): ?string
    {
        foreach (["reasoning_content", "reasoning"] as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && $value !== "") {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return array<string, string>
     */
    private function signedHeaders(
        string $method,
        string $path,
        string $payload,
        array $extraHeaders = [],
    ): array {
        $host = "runtime.sagemaker." . $this->region . ".amazonaws.com";
        $now = gmdate("Ymd\THis\Z");
        $date = substr($now, 0, 8);
        $headers =
            [
                "content-type" => "application/json",
                "host" => $host,
                "x-amz-date" => $now,
            ] + $extraHeaders;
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
            hash("sha256", $payload),
        ]);
        $credentialScope =
            $date . "/" . $this->region . "/sagemaker/aws4_request";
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
            "sagemaker",
            $dateRegionKey,
            true,
        );

        return hash_hmac("sha256", "aws4_request", $dateRegionServiceKey, true);
    }
}
