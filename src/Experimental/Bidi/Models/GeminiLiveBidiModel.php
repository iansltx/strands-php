<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

use Strands\Experimental\Bidi\Types\BidiAudioStreamEvent;
use Strands\Experimental\Bidi\Types\BidiInterruptionEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiToolUseStreamEvent;
use Strands\Experimental\Bidi\Types\BidiTranscriptStreamEvent;
use Strands\Messages\ToolUseBlock;

class GeminiLiveBidiModel extends AbstractTransportBidiModel
{
    public const DEFAULT_MODEL_ID = "gemini-2.5-flash-native-audio-preview-09-2025";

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
        return "gemini_live";
    }

    protected function defaultTransport(): BidiTransport
    {
        return new GeminiLiveBidiTransport();
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    protected function convertProviderEvent(array $event): array
    {
        return $this->convertGeminiLiveEvent($event);
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    public function convertGeminiLiveEvent(array $event): array
    {
        if (($event["interrupted"] ?? false) === true) {
            return [new BidiInterruptionEvent("user_speech")];
        }

        $toolUseEvents = $this->toolUseEvents($event);
        if ($toolUseEvents !== []) {
            return $toolUseEvents;
        }

        if (isset($event["audio"]) || isset($event["data"])) {
            $audio = (string) ($event["audio"] ?? ($event["data"] ?? ""));
            if (($event["base64"] ?? true) === false) {
                $audio = base64_encode($audio);
            }

            return [
                new BidiAudioStreamEvent(
                    audio: $audio,
                    format: $this->audioFormat(),
                    sampleRate: $this->audioOutputRate(),
                    channels: $this->audioChannels(),
                ),
            ];
        }

        $text = $this->extractText($event);
        if ($text !== null) {
            $isFinal = (bool) ($event["is_final"] ?? true);
            $role = (string) ($event["role"] ?? "assistant");

            return [
                new BidiTranscriptStreamEvent(
                    delta: ["text" => $text],
                    text: $text,
                    role: $role === "user" ? "user" : "assistant",
                    isFinal: $isFinal,
                    currentTranscript: $isFinal ? $text : null,
                ),
            ];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    private function toolUseEvents(array $event): array
    {
        $calls = [];
        foreach (["function_calls", "functionCalls"] as $key) {
            if (is_array($event[$key] ?? null)) {
                /** @var list<array<string, mixed>> $functionCalls */
                $functionCalls = $event[$key];
                $calls = [...$calls, ...$functionCalls];
            }
        }

        foreach (["function_call", "functionCall", "toolUse"] as $key) {
            if (is_array($event[$key] ?? null)) {
                /** @var array<string, mixed> $call */
                $call = $event[$key];
                $calls[] = $call;
            }
        }

        foreach (["tool_call", "toolCall"] as $key) {
            if (!is_array($event[$key] ?? null)) {
                continue;
            }

            /** @var array<string, mixed> $toolCall */
            $toolCall = $event[$key];
            foreach (["function_calls", "functionCalls"] as $functionKey) {
                if (is_array($toolCall[$functionKey] ?? null)) {
                    /** @var list<array<string, mixed>> $functionCalls */
                    $functionCalls = $toolCall[$functionKey];
                    $calls = [...$calls, ...$functionCalls];
                }
            }
        }

        $events = [];
        foreach ($calls as $index => $call) {
            if (!is_array($call)) {
                continue;
            }

            /** @var array<string, mixed> $call */
            $name = (string) ($call["name"] ?? ($call["toolName"] ?? ""));
            if ($name === "") {
                continue;
            }

            $toolUseId =
                (string) ($call["id"] ??
                    ($call["toolUseId"] ?? ($call["call_id"] ?? "")));
            if ($toolUseId === "") {
                $toolUseId = "gemini-tool-" . ((string) ($index + 1));
            }

            $events[] = new BidiToolUseStreamEvent(
                new ToolUseBlock($name, $toolUseId, $this->toolInput($call)),
            );
        }

        return $events;
    }

    /** @param array<string, mixed> $call */
    private function toolInput(array $call): mixed
    {
        if (array_key_exists("args", $call)) {
            return $call["args"];
        }

        if (array_key_exists("input", $call)) {
            return $call["input"];
        }

        if (is_string($call["content"] ?? null)) {
            $decoded = json_decode($call["content"], true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /** @param list<mixed> $arguments */
    public function __call(string $name, array $arguments): mixed
    {
        $helper = strtolower($name);
        if (
            in_array(
                $helper,
                ["_convertgeminiliveevent", "_convert_gemini_live_event"],
                true,
            ) &&
            isset($arguments[0]) &&
            is_array($arguments[0])
        ) {
            /** @var array<string, mixed> $event */
            $event = $arguments[0];

            return $this->convertGeminiLiveEvent($event);
        }

        throw new \BadMethodCallException(
            sprintf('Unknown Gemini Live helper "%s".', $name),
        );
    }

    /** @param array<string, mixed> $event */
    private function extractText(array $event): ?string
    {
        foreach (["text", "transcript"] as $key) {
            if (isset($event[$key]) && is_scalar($event[$key])) {
                return (string) $event[$key];
            }
        }

        if (is_array($event["server_content"] ?? null)) {
            /** @var array<string, mixed> $serverContent */
            $serverContent = $event["server_content"];
            if (
                isset($serverContent["text"]) &&
                is_scalar($serverContent["text"])
            ) {
                return (string) $serverContent["text"];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function defaultConfig(): array
    {
        return [
            "audio" => [
                "input_rate" => 16000,
                "output_rate" => 24000,
                "channels" => 1,
                "format" => "pcm",
            ],
            "inference" => [
                "response_modalities" => ["AUDIO"],
                "input_audio_transcription" => true,
                "output_audio_transcription" => true,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $clientConfig
     * @return array<string, mixed>
     */
    private static function resolveClientConfig(array $clientConfig): array
    {
        if (!isset($clientConfig["api_key"])) {
            foreach (["GEMINI_API_KEY", "GOOGLE_API_KEY"] as $name) {
                $apiKey = getenv($name);
                if (is_string($apiKey) && $apiKey !== "") {
                    $clientConfig["api_key"] = $apiKey;
                    break;
                }
            }
        }

        return $clientConfig;
    }
}
