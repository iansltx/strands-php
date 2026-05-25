<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

use Strands\Experimental\Bidi\Types\BidiAudioStreamEvent;
use Strands\Experimental\Bidi\Types\BidiInterruptionEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiResponseCompleteEvent;
use Strands\Experimental\Bidi\Types\BidiResponseStartEvent;
use Strands\Experimental\Bidi\Types\BidiToolUseStreamEvent;
use Strands\Experimental\Bidi\Types\BidiTranscriptStreamEvent;
use Strands\Experimental\Bidi\Types\BidiUsageEvent;
use Strands\Experimental\Bidi\Types\ModalityUsage;
use Strands\Messages\ToolUseBlock;

class OpenAIRealtimeBidiModel extends AbstractTransportBidiModel
{
    public const DEFAULT_MODEL_ID = "gpt-realtime";

    /** @var array<string, array{name: string, arguments: string}> */
    private array $functionCallBuffer = [];

    /**
     * @param array<string, mixed> $providerConfig
     * @param array<string, mixed> $clientConfig
     */
    public function __construct(
        string $modelId = self::DEFAULT_MODEL_ID,
        array $providerConfig = [],
        array $clientConfig = [],
        ?BidiTransport $transport = null,
    ) {
        parent::__construct(
            modelId: $modelId,
            config: self::mergeConfig(self::defaultConfig(), $providerConfig),
            clientConfig: self::resolveClientConfig($clientConfig),
            transport: $transport,
        );
    }

    protected function providerName(): string
    {
        return "openai_realtime";
    }

    protected function defaultTransport(): BidiTransport
    {
        return new OpenAIRealtimeBidiTransport();
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    protected function convertProviderEvent(array $event): array
    {
        return $this->convertOpenAIEvent($event);
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    public function convertOpenAIEvent(array $event): array
    {
        $type = (string) ($event["type"] ?? "");

        return match ($type) {
            "response.created" => [
                new BidiResponseStartEvent(
                    responseId: (string) ($event["response"]["id"] ?? null ?:
                    "response"),
                ),
            ],
            "response.output_item.added" => $this->captureFunctionCall($event),
            "response.function_call_arguments.delta"
                => $this->bufferFunctionCallArguments($event),
            "response.function_call_arguments.done"
                => $this->functionCallDoneEvents($event),
            "response.output_audio.delta" => [
                new BidiAudioStreamEvent(
                    audio: (string) ($event["delta"] ?? ""),
                    format: $this->audioFormat(),
                    sampleRate: $this->audioOutputRate(),
                    channels: $this->audioChannels(),
                ),
            ],
            "response.output_text.delta",
            "response.output_audio_transcript.delta"
                => [$this->textEvent((string) ($event["delta"] ?? ""), false)],
            "response.output_text.done" => [
                $this->textEvent((string) ($event["text"] ?? ""), true),
            ],
            "response.output_audio_transcript.done" => [
                $this->textEvent((string) ($event["transcript"] ?? ""), true),
            ],
            "conversation.item.input_audio_transcription.delta" => [
                $this->textEvent(
                    (string) ($event["delta"] ?? ""),
                    false,
                    "user",
                ),
            ],
            "conversation.item.input_audio_transcription.completed" => [
                $this->textEvent(
                    (string) ($event["transcript"] ?? ""),
                    true,
                    "user",
                ),
            ],
            "input_audio_buffer.speech_started" => [
                new BidiInterruptionEvent("user_speech"),
            ],
            "response.cancelled" => [
                new BidiResponseCompleteEvent(
                    responseId: (string) ($event["response"]["id"] ?? null ?:
                    "response"),
                    stopReason: "interrupted",
                ),
            ],
            "response.done" => $this->responseDoneEvents($event),
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    private function captureFunctionCall(array $event): array
    {
        $item = is_array($event["item"] ?? null) ? $event["item"] : $event;
        /** @var array<string, mixed> $item */
        if (($item["type"] ?? null) !== "function_call") {
            return [];
        }

        $callId = (string) ($item["call_id"] ?? ($item["id"] ?? ""));
        $name = (string) ($item["name"] ?? "");
        if ($callId === "" || $name === "") {
            return [];
        }

        $this->functionCallBuffer[$callId] = [
            "name" => $name,
            "arguments" => (string) ($item["arguments"] ?? ""),
        ];

        return [];
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    private function bufferFunctionCallArguments(array $event): array
    {
        $callId = (string) ($event["call_id"] ?? "");
        if ($callId === "") {
            return [];
        }

        $this->functionCallBuffer[$callId] ??= [
            "name" => (string) ($event["name"] ?? ""),
            "arguments" => "",
        ];
        $this->functionCallBuffer[$callId]["arguments"] .=
            (string) ($event["delta"] ?? "");

        return [];
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    private function functionCallDoneEvents(array $event): array
    {
        $callId = (string) ($event["call_id"] ?? "");
        if ($callId === "") {
            return [];
        }

        $functionCall = $this->functionCallBuffer[$callId] ?? [
            "name" => (string) ($event["name"] ?? ""),
            "arguments" => "",
        ];
        $name = (string) ($event["name"] ?? $functionCall["name"]);
        $arguments =
            (string) ($event["arguments"] ?? $functionCall["arguments"]);
        unset($this->functionCallBuffer[$callId]);

        if ($name === "") {
            return [];
        }

        $input = json_decode($arguments === "" ? "{}" : $arguments, true);
        if (!is_array($input)) {
            $input = [];
        }

        return [
            new BidiToolUseStreamEvent(
                new ToolUseBlock($name, $callId, $input),
            ),
        ];
    }

    /** @param list<mixed> $arguments */
    public function __call(string $name, array $arguments): mixed
    {
        $helper = strtolower($name);
        if (
            in_array(
                $helper,
                ["_convertopenaievent", "_convert_openai_event"],
                true,
            ) &&
            isset($arguments[0]) &&
            is_array($arguments[0])
        ) {
            /** @var array<string, mixed> $event */
            $event = $arguments[0];

            return $this->convertOpenAIEvent($event);
        }

        throw new \BadMethodCallException(
            sprintf('Unknown OpenAI Realtime helper "%s".', $name),
        );
    }

    private function textEvent(
        string $text,
        bool $isFinal,
        string $role = "assistant",
    ): BidiTranscriptStreamEvent {
        $normalizedRole = $role === "user" ? "user" : "assistant";

        return new BidiTranscriptStreamEvent(
            delta: ["text" => $text],
            text: $text,
            role: $normalizedRole,
            isFinal: $isFinal,
            currentTranscript: $isFinal ? $text : null,
        );
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    private function responseDoneEvents(array $event): array
    {
        $response = is_array($event["response"] ?? null)
            ? $event["response"]
            : [];
        $status = (string) ($response["status"] ?? "completed");
        $stopReason = match ($status) {
            "cancelled", "incomplete" => "interrupted",
            "failed" => "error",
            default => "complete",
        };

        /** @var list<BidiOutputEvent> $events */
        $events = [
            new BidiResponseCompleteEvent(
                responseId: (string) ($response["id"] ?? null ?: "response"),
                stopReason: $stopReason,
            ),
        ];

        if (is_array($response["usage"] ?? null)) {
            /** @var array<string, mixed> $usage */
            $usage = $response["usage"];
            $events[] = new BidiUsageEvent(
                inputTokens: (int) ($usage["input_tokens"] ?? 0),
                outputTokens: (int) ($usage["output_tokens"] ?? 0),
                totalTokens: (int) ($usage["total_tokens"] ?? 0),
                modalityDetails: $this->modalityDetails($usage),
                cacheReadInputTokens: $this->cachedTokens($usage),
            );
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $usage
     * @return list<ModalityUsage>
     */
    private function modalityDetails(array $usage): array
    {
        $input = is_array($usage["input_token_details"] ?? null)
            ? $usage["input_token_details"]
            : [];
        $output = is_array($usage["output_token_details"] ?? null)
            ? $usage["output_token_details"]
            : [];

        /** @var list<ModalityUsage> $details */
        $details = [];
        $textInput = (int) ($input["text_tokens"] ?? 0);
        $textOutput = (int) ($output["text_tokens"] ?? 0);
        if ($textInput > 0 || $textOutput > 0) {
            $details[] = new ModalityUsage("text", $textInput, $textOutput);
        }

        $audioInput = (int) ($input["audio_tokens"] ?? 0);
        $audioOutput = (int) ($output["audio_tokens"] ?? 0);
        if ($audioInput > 0 || $audioOutput > 0) {
            $details[] = new ModalityUsage("audio", $audioInput, $audioOutput);
        }

        return $details;
    }

    /** @param array<string, mixed> $usage */
    private function cachedTokens(array $usage): ?int
    {
        $input = is_array($usage["input_token_details"] ?? null)
            ? $usage["input_token_details"]
            : [];
        $cached = (int) ($input["cached_tokens"] ?? 0);

        return $cached > 0 ? $cached : null;
    }

    /** @return array<string, mixed> */
    private static function defaultConfig(): array
    {
        return [
            "audio" => [
                "input_rate" => 24000,
                "output_rate" => 24000,
                "channels" => 1,
                "format" => "pcm",
                "voice" => "alloy",
            ],
            "inference" => [],
        ];
    }

    /**
     * @param array<string, mixed> $clientConfig
     * @return array<string, mixed>
     */
    private static function resolveClientConfig(array $clientConfig): array
    {
        if (!isset($clientConfig["api_key"])) {
            $apiKey = getenv("OPENAI_API_KEY");
            if (is_string($apiKey) && $apiKey !== "") {
                $clientConfig["api_key"] = $apiKey;
            }
        }

        foreach (["organization", "project"] as $key) {
            if (isset($clientConfig[$key])) {
                continue;
            }
            $environment = getenv("OPENAI_" . strtoupper($key));
            if (is_string($environment) && $environment !== "") {
                $clientConfig[$key] = $environment;
            }
        }

        return $clientConfig;
    }
}
