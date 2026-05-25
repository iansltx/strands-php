<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

use Strands\Experimental\Bidi\Types\BidiAudioStreamEvent;
use Strands\Experimental\Bidi\Types\BidiInterruptionEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiResponseStartEvent;
use Strands\Experimental\Bidi\Types\BidiToolUseStreamEvent;
use Strands\Experimental\Bidi\Types\BidiTranscriptStreamEvent;
use Strands\Experimental\Bidi\Types\BidiUsageEvent;
use Strands\Messages\ToolUseBlock;

class NovaSonicBidiModel extends AbstractTransportBidiModel
{
    public const NOVA_SONIC_V1_MODEL_ID = "amazon.nova-sonic-v1:0";
    public const NOVA_SONIC_V2_MODEL_ID = "amazon.nova-2-sonic-v1:0";
    public const DEFAULT_MODEL_ID = self::NOVA_SONIC_V2_MODEL_ID;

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
        self::assertSupportedTurnDetection($modelId, $providerConfig);

        parent::__construct(
            modelId: $modelId,
            config: self::mergeConfig(self::defaultConfig(), $providerConfig),
            clientConfig: self::resolveClientConfig($clientConfig),
            transport: $transport,
        );
    }

    protected function providerName(): string
    {
        return "nova_sonic";
    }

    protected function defaultTransport(): BidiTransport
    {
        return new NovaSonicBidiTransport();
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    protected function convertProviderEvent(array $event): array
    {
        return $this->convertNovaEvent($event);
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    public function convertNovaEvent(array $event): array
    {
        if (is_array($event["toolUse"] ?? null)) {
            /** @var array<string, mixed> $toolUse */
            $toolUse = $event["toolUse"];

            return [
                new BidiToolUseStreamEvent(
                    new ToolUseBlock(
                        name: (string) ($toolUse["toolName"] ??
                            ($toolUse["name"] ?? "")),
                        toolUseId: (string) ($toolUse["toolUseId"] ??
                            ($toolUse["id"] ?? "")),
                        input: $this->toolInput($toolUse),
                    ),
                ),
            ];
        }

        if (is_array($event["audioOutput"] ?? null)) {
            /** @var array<string, mixed> $audio */
            $audio = $event["audioOutput"];

            return [
                new BidiAudioStreamEvent(
                    audio: (string) ($audio["content"] ?? ""),
                    format: $this->audioFormat(),
                    sampleRate: $this->audioOutputRate(),
                    channels: $this->audioChannels(),
                ),
            ];
        }

        if (is_array($event["textOutput"] ?? null)) {
            /** @var array<string, mixed> $text */
            $text = $event["textOutput"];
            $content = (string) ($text["content"] ?? "");
            $role = strtolower((string) ($text["role"] ?? "assistant"));

            return [
                new BidiTranscriptStreamEvent(
                    delta: ["text" => $content],
                    text: $content,
                    role: $role === "user" ? "user" : "assistant",
                    isFinal: (bool) ($text["isFinal"] ?? true),
                    currentTranscript: $content,
                ),
            ];
        }

        if (is_array($event["contentStart"] ?? null)) {
            /** @var array<string, mixed> $contentStart */
            $contentStart = $event["contentStart"];

            return [
                new BidiResponseStartEvent(
                    responseId: (string) ($contentStart["contentId"] ?? null ?:
                    "response"),
                ),
            ];
        }

        if (($event["stopReason"] ?? null) === "INTERRUPTED") {
            return [new BidiInterruptionEvent("user_speech")];
        }

        if (is_array($event["usageEvent"] ?? null)) {
            /** @var array<string, mixed> $usage */
            $usage = $event["usageEvent"];

            return [
                new BidiUsageEvent(
                    inputTokens: (int) ($usage["totalInputTokens"] ?? 0),
                    outputTokens: (int) ($usage["totalOutputTokens"] ?? 0),
                    totalTokens: (int) ($usage["totalTokens"] ?? 0),
                ),
            ];
        }

        return [];
    }

    /** @param array<string, mixed> $toolUse */
    private function toolInput(array $toolUse): mixed
    {
        if (array_key_exists("input", $toolUse)) {
            return $toolUse["input"];
        }

        if (is_string($toolUse["content"] ?? null)) {
            $decoded = json_decode($toolUse["content"], true);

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
                ["_convertnovaevent", "_convert_nova_event"],
                true,
            ) &&
            isset($arguments[0]) &&
            is_array($arguments[0])
        ) {
            /** @var array<string, mixed> $event */
            $event = $arguments[0];

            return $this->convertNovaEvent($event);
        }

        throw new \BadMethodCallException(
            sprintf('Unknown Nova Sonic helper "%s".', $name),
        );
    }

    /** @return array<string, mixed> */
    private static function defaultConfig(): array
    {
        return [
            "audio" => [
                "input_rate" => 16000,
                "output_rate" => 16000,
                "channels" => 1,
                "format" => "pcm",
                "voice" => "matthew",
            ],
            "inference" => [],
            "turn_detection" => [],
        ];
    }

    /**
     * @param array<string, mixed> $clientConfig
     * @return array<string, mixed>
     */
    private static function resolveClientConfig(array $clientConfig): array
    {
        if (!isset($clientConfig["region"])) {
            foreach (["AWS_REGION", "AWS_DEFAULT_REGION"] as $name) {
                $region = getenv($name);
                if (is_string($region) && $region !== "") {
                    $clientConfig["region"] = $region;
                    break;
                }
            }
        }

        $clientConfig["region"] ??= "us-east-1";

        return $clientConfig;
    }

    /** @param array<string, mixed> $providerConfig */
    private static function assertSupportedTurnDetection(
        string $modelId,
        array $providerConfig,
    ): void {
        $turnDetection = $providerConfig["turn_detection"] ?? [];
        if (!is_array($turnDetection) || $turnDetection === []) {
            return;
        }

        if ($modelId === self::NOVA_SONIC_V1_MODEL_ID) {
            throw new \InvalidArgumentException(
                "turn_detection is only supported in Nova Sonic v2.",
            );
        }

        $sensitivity = $turnDetection["endpointingSensitivity"] ?? null;
        if (
            $sensitivity !== null &&
            !in_array($sensitivity, ["HIGH", "MEDIUM", "LOW"], true)
        ) {
            throw new \InvalidArgumentException(
                "Invalid endpointingSensitivity. Must be HIGH, MEDIUM, or LOW.",
            );
        }
    }
}
