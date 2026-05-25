<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

use Strands\Experimental\Bidi\Types\BidiAudioInputEvent;
use Strands\Experimental\Bidi\Types\BidiConnectionStartEvent;
use Strands\Experimental\Bidi\Types\BidiEvent;
use Strands\Experimental\Bidi\Types\BidiImageInputEvent;
use Strands\Experimental\Bidi\Types\BidiInputEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiTextInputEvent;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\ToolSpec;

abstract class AbstractTransportBidiModel implements BidiModel
{
    /** @var array<string, mixed> */
    protected array $config;

    /** @var array<string, mixed> */
    protected array $clientConfig;

    protected ?string $connectionId = null;

    protected readonly BidiTransport $transport;

    private bool $connectionStartEmitted = false;

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $clientConfig
     */
    public function __construct(
        protected readonly string $modelId,
        array $config,
        array $clientConfig = [],
        ?BidiTransport $transport = null,
    ) {
        $this->config = $config;
        $this->clientConfig = $clientConfig;
        $this->transport = $transport ?? $this->defaultTransport();
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return $this->config;
    }

    public function modelId(): string
    {
        return $this->modelId;
    }

    public function connectionId(): ?string
    {
        return $this->connectionId;
    }

    /** @return array<string, mixed> */
    public function clientConfig(): array
    {
        return $this->clientConfig;
    }

    public function transport(): BidiTransport
    {
        return $this->transport;
    }

    /**
     * @param list<ToolSpec> $tools
     * @param list<Message> $messages
     * @param array<string, mixed> $options
     */
    public function start(
        ?string $systemPrompt = null,
        array $tools = [],
        array $messages = [],
        array $options = [],
    ): void {
        if ($this->connectionId !== null) {
            throw new \RuntimeException(
                "model already started | call stop before starting again",
            );
        }

        $this->connectionStartEmitted = false;
        $this->connectionId = $this->transport()->connect([
            "provider" => $this->providerName(),
            "model" => $this->modelId,
            "config" => $this->config,
            "client_config" => $this->clientConfig,
            "system_prompt" => $systemPrompt,
            "tools" => array_map(
                static fn(ToolSpec $tool): array => $tool->toArray(),
                $tools,
            ),
            "messages" => array_map(
                static fn(Message $message): array => $message->toArray(),
                $messages,
            ),
            "options" => $options,
        ]);
    }

    public function stop(): void
    {
        if ($this->connectionId === null) {
            return;
        }

        $this->transport()->close();
        $this->connectionId = null;
        $this->connectionStartEmitted = false;
    }

    /** @return iterable<BidiOutputEvent|\Throwable> */
    public function receive(): iterable
    {
        if ($this->connectionId === null) {
            throw new \RuntimeException(
                "model not started | call start before receiving",
            );
        }

        if (!$this->connectionStartEmitted) {
            $this->connectionStartEmitted = true;
            yield new BidiConnectionStartEvent(
                $this->connectionId,
                $this->modelId,
            );
        }

        foreach ($this->transport()->receive() as $event) {
            foreach ($this->normalizeOutput($event) as $normalized) {
                yield $normalized;
            }
        }
    }

    public function send(BidiInputEvent|ToolResultBlock $content): void
    {
        if ($this->connectionId === null) {
            throw new \RuntimeException(
                "model not started | call start before sending",
            );
        }

        $this->transport()->send($this->payloadFromInput($content));
    }

    abstract protected function providerName(): string;

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    abstract protected function convertProviderEvent(array $event): array;

    protected function defaultTransport(): BidiTransport
    {
        return new FakeBidiTransport();
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected static function mergeConfig(
        array $defaults,
        array $overrides,
    ): array {
        foreach ($overrides as $key => $value) {
            if (
                isset($defaults[$key]) &&
                is_array($defaults[$key]) &&
                is_array($value)
            ) {
                /** @var array<string, mixed> $defaultChild */
                $defaultChild = $defaults[$key];
                /** @var array<string, mixed> $overrideChild */
                $overrideChild = $value;
                $defaults[$key] = self::mergeConfig(
                    $defaultChild,
                    $overrideChild,
                );
            } else {
                $defaults[$key] = $value;
            }
        }

        return $defaults;
    }

    /** @return array<string, mixed> */
    protected function payloadFromInput(
        BidiInputEvent|ToolResultBlock $content,
    ): array {
        if ($content instanceof BidiTextInputEvent) {
            return [
                "type" => "text",
                "provider" => $this->providerName(),
                "text" => $content->text,
                "role" => $content->role,
            ];
        }

        if ($content instanceof BidiAudioInputEvent) {
            return [
                "type" => "audio",
                "provider" => $this->providerName(),
                "audio" => $content->audio,
                "format" => $content->format,
                "sample_rate" => $content->sampleRate,
                "channels" => $content->channels,
            ];
        }

        if ($content instanceof BidiImageInputEvent) {
            return [
                "type" => "image",
                "provider" => $this->providerName(),
                "image" => $content->image,
                "mime_type" => $content->mimeType,
            ];
        }

        return [
            "type" => "tool_result",
            "provider" => $this->providerName(),
            "tool_result" => $content->toArray()["toolResult"],
        ];
    }

    /**
     * @param array<string, mixed>|BidiOutputEvent|\Throwable $event
     * @return list<BidiOutputEvent|\Throwable>
     */
    private function normalizeOutput(
        array|BidiOutputEvent|\Throwable $event,
    ): array {
        if ($event instanceof \Throwable) {
            return [$event];
        }

        if ($event instanceof BidiOutputEvent) {
            return [$event];
        }

        $typed = $this->typedOutputEvent($event);
        if ($typed instanceof BidiOutputEvent) {
            return [$typed];
        }

        return $this->convertProviderEvent($event);
    }

    /** @param array<string, mixed> $event */
    private function typedOutputEvent(array $event): ?BidiOutputEvent
    {
        if (!isset($event["type"]) || !is_string($event["type"])) {
            return null;
        }

        try {
            $typed = BidiEvent::fromArray($event);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $typed instanceof BidiOutputEvent ? $typed : null;
    }

    protected function audioOutputRate(): int
    {
        return $this->intConfig(["audio", "output_rate"], 24000);
    }

    protected function audioChannels(): int
    {
        return $this->intConfig(["audio", "channels"], 1);
    }

    protected function audioFormat(): string
    {
        return $this->stringConfig(["audio", "format"], "pcm");
    }

    /** @param list<string> $path */
    protected function intConfig(array $path, int $default): int
    {
        $value = $this->configValue($path);

        return is_numeric($value) ? (int) $value : $default;
    }

    /** @param list<string> $path */
    protected function stringConfig(array $path, string $default): string
    {
        $value = $this->configValue($path);

        return is_string($value) && $value !== "" ? $value : $default;
    }

    /** @param list<string> $path */
    private function configValue(array $path): mixed
    {
        $cursor = $this->config;
        foreach ($path as $part) {
            if (!is_array($cursor) || !array_key_exists($part, $cursor)) {
                return null;
            }
            $cursor = $cursor[$part];
        }

        return $cursor;
    }
}
