<?php

/**
 * Derived from strands-py/src/strands/bidi/models/bedrock.py (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Amp\Cancellation;
use Amp\Sync\LocalMutex;
use GuzzleHttp\Psr7\Request;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiConnectionStartEvent;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Exceptions\ModelException;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;
use Strands\Support\AwsCredentialProvider;

/** Nova Sonic with continuous PCM input, transcripts, and native tool events. */
final class BedrockNovaSonicModel implements RestartableBidiModel, AudioCapable
{
    private const array TEXT_CONFIG = ['mediaType' => 'text/plain'];
    private const array JSON_CONFIG = ['mediaType' => 'application/json'];
    private const int HISTORY_MESSAGE_BYTES = 50 * 1024;
    private const int HISTORY_TOTAL_BYTES = 200 * 1024;

    private readonly JsonTransport $transport;
    private readonly LocalMutex $sendLock;
    private readonly string $endpoint;
    private ?string $connectionId = null;
    private ?string $audioContentId = null;
    private bool $receiving = false;
    private bool $announced = false;
    /** @var array<string, array{connection: string, use: ToolUseBlock}> */
    private array $toolOrigins = [];

    /** @param array<string, mixed> $params Native Nova sessionStart settings. */
    public function __construct(
        private readonly string $model = 'amazon.nova-sonic-v1:0',
        ?string $region = null,
        #[\SensitiveParameter] ?string $accessKeyId = null,
        #[\SensitiveParameter] ?string $secretAccessKey = null,
        #[\SensitiveParameter] ?string $sessionToken = null,
        private readonly string $voice = 'matthew',
        private readonly int $inputSampleRate = 16_000,
        private readonly int $outputSampleRate = 16_000,
        private readonly array $params = [],
        ?JsonTransport $transport = null,
        ?string $endpoint = null,
        private readonly ConnectionConfig $connectionConfig = new ConnectionConfig(restartAfterSeconds: 420),
    ) {
        $region = AwsCredentialProvider::region($region, 'us-east-1');
        if ($model === '' || $voice === '' || preg_match('/\A[a-z]{2}(?:-[a-z0-9]+)+-\d+\z/', $region) !== 1) {
            throw new \InvalidArgumentException('Nova Sonic requires a model ID, a voice, and a valid AWS region.');
        }
        $rates = [8_000, 16_000, 24_000];
        if (!in_array($inputSampleRate, $rates, true) || !in_array($outputSampleRate, $rates, true)) {
            throw new \InvalidArgumentException('Nova Sonic sample rates must be 8000, 16000, or 24000 Hz.');
        }
        $suffix = str_starts_with($region, 'cn-') ? 'amazonaws.com.cn' : 'amazonaws.com';
        $this->endpoint = $endpoint ?? sprintf('https://bedrock-runtime.%s.%s', $region, $suffix);
        $this->transport = $transport ?? new NovaSonicHttpTransport($region, $accessKeyId, $secretAccessKey, $sessionToken);
        $this->sendLock = new LocalMutex();
    }

    public function modelId(): string
    {
        return $this->model;
    }

    public function audioConfiguration(): AudioConfiguration
    {
        return AudioConfiguration::pcm($this->inputSampleRate, $this->outputSampleRate);
    }

    public function connectionConfig(): ConnectionConfig
    {
        return $this->connectionConfig;
    }

    public function restart(?string $systemPrompt, array $tools, array $messages, ?Cancellation $cancellation = null): void
    {
        $origins = $this->toolOrigins;
        $this->stop();
        $this->start($systemPrompt, $tools, $messages, $cancellation);
        $this->toolOrigins = $origins;
    }

    /**
     * @param list<ToolSpec> $tools
     * @param list<Message> $messages
     */
    public function start(
        ?string $systemPrompt = null,
        array $tools = [],
        array $messages = [],
        ?Cancellation $cancellation = null,
    ): void {
        $lock = $this->sendLock->acquire();
        try {
            if ($this->connectionId !== null || $this->receiving) {
                throw new \LogicException('Stop the active Nova Sonic connection before starting another.');
            }
            $history = self::history($messages);
            $this->connectionId = bin2hex(random_bytes(16));
            try {
                $request = new Request('POST', rtrim($this->endpoint, '/') . '/model/' . rawurlencode($this->model)
                    . '/invoke-with-bidirectional-stream', ['content-type' => NovaSonicSigner::MEDIA_TYPE]);
                $this->transport->connect($request, $cancellation);
                $this->event('sessionStart', $this->params);
                $this->event('promptStart', $this->prompt($tools));
                $this->text($systemPrompt ?? '', 'SYSTEM', false);
                foreach ($history as [$role, $text]) {
                    $this->text($text, $role, false);
                }
            } catch (\Throwable $error) {
                $this->connectionId = null;
                $this->transport->close();
                throw $error;
            }
        } finally {
            $lock->release();
        }
    }

    public function send(BidiMessage|AudioDelta $content): void
    {
        $lock = $this->sendLock->acquire();
        try {
            $this->connection();
            if ($content instanceof AudioDelta) {
                $this->audio($content);
                return;
            }
            foreach ($content->content as $block) {
                if ($block instanceof TextBlock) {
                    continue;
                }
                if (
                    !$block instanceof ToolResultBlock || !array_all($block->content, static fn (ContentBlock $item): bool =>
                    $item instanceof TextBlock || $item instanceof JsonBlock)
                ) {
                    throw new \InvalidArgumentException('Nova Sonic accepts text and tool results containing text or JSON.');
                }
            }
            $text = [];
            foreach ($content->content as $block) {
                if ($block instanceof TextBlock) {
                    $text[] = $block->text;
                } elseif ($block instanceof ToolResultBlock) {
                    $this->toolResult($block);
                }
            }
            if ($text !== []) {
                $this->text(implode("\n", $text), 'USER', true);
            }
        } finally {
            $lock->release();
        }
    }

    /** @return iterable<BidiOutputEvent> */
    public function receive(?Cancellation $cancellation = null): iterable
    {
        $connection = $this->connection();
        if ($this->receiving) {
            throw new \LogicException('Only one Nova Sonic event reader may be active.');
        }
        $this->receiving = true;
        $events = new NovaSonicEvents($this->outputSampleRate);
        try {
            if (!$this->announced) {
                $this->announced = true;
                yield new BidiConnectionStartEvent($connection, $this->model);
            }
            while ($this->connectionId === $connection && ($event = $this->transport->receive($cancellation)) !== null) {
                foreach ($events->convert($event) as $output) {
                    if ($output instanceof BidiToolUseBlocksEvent) {
                        foreach ($output->toolUses as $use) {
                            $this->toolOrigins[$use->toolUseId] = ['connection' => $connection, 'use' => $use];
                        }
                    }
                    yield $output;
                }
            }
            yield from $events->finish();
        } catch (ModelException $error) {
            if (
                !$error instanceof ConnectionTimeoutError && (stripos($error->getMessage(), 'modelTimeoutException') !== false
                || str_contains($error->getMessage(), 'InternalErrorCode=531'))
            ) {
                throw new ConnectionTimeoutError($error->getMessage(), previous: $error);
            }
            throw $error;
        } finally {
            $this->receiving = false;
        }
    }

    public function stop(): void
    {
        $lock = $this->sendLock->acquire();
        try {
            if ($this->connectionId === null) {
                return;
            }
            try {
                if ($this->audioContentId !== null) {
                    $this->event('contentEnd', $this->content($this->audioContentId));
                }
                $this->event('promptEnd', ['promptName' => $this->connectionId]);
                $this->event('sessionEnd', []);
            } catch (\Exception) {
                // The stream can have already closed or failed when the reader ends.
            } finally {
                $this->connectionId = null;
                $this->audioContentId = null;
                $this->announced = false;
                $this->toolOrigins = [];
                $this->transport->close();
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * @param list<ToolSpec> $tools
     * @return array<string, mixed>
     */
    private function prompt(array $tools): array
    {
        $prompt = [
            'promptName' => $this->connection(),
            'textOutputConfiguration' => self::TEXT_CONFIG,
            'audioOutputConfiguration' => $this->audioConfig($this->outputSampleRate) + ['voiceId' => $this->voice],
        ];
        if ($tools !== []) {
            $prompt['toolUseOutputConfiguration'] = self::JSON_CONFIG;
            $prompt['toolConfiguration'] = ['tools' => array_map(static fn (ToolSpec $tool): array => ['toolSpec' => [
                'name' => $tool->name,
                'description' => $tool->description,
                'inputSchema' => ['json' => Json::encode($tool->inputSchema['json'] ?? $tool->inputSchema)],
            ]], $tools)];
        }

        return $prompt;
    }

    private function audio(AudioDelta $audio): void
    {
        $bytes = $audio->source['bytes'] ?? null;
        if ($audio->format !== 'pcm' || $bytes === null || strlen($bytes) % 2 !== 0) {
            throw new \InvalidArgumentException('Nova Sonic input must contain complete PCM16 samples.');
        }
        if ($bytes === '') {
            return;
        }
        if ($this->audioContentId === null) {
            $id = bin2hex(random_bytes(16));
            $this->event('contentStart', $this->content($id) + [
                'type' => 'AUDIO', 'interactive' => true, 'role' => 'USER',
                'audioInputConfiguration' => $this->audioConfig($this->inputSampleRate),
            ]);
            $this->audioContentId = $id;
        }
        $this->event('audioInput', $this->content($this->audioContentId) + ['content' => base64_encode($bytes)]);
    }

    private function text(string $text, string $role, bool $interactive): void
    {
        $content = $this->content(bin2hex(random_bytes(16)));
        $this->event('contentStart', $content + [
            'type' => 'TEXT', 'interactive' => $interactive, 'role' => $role, 'textInputConfiguration' => self::TEXT_CONFIG,
        ]);
        $this->event('textInput', $content + ['content' => $text]);
        $this->event('contentEnd', $content);
    }

    private function toolResult(ToolResultBlock $result): void
    {
        $origin = $this->toolOrigins[$result->toolUseId] ?? null;
        $content = $this->content(bin2hex(random_bytes(16)));
        $blocks = array_map(static fn (ContentBlock $block): array => $block->toArray(), $result->content);
        if ($origin !== null && $origin['connection'] !== $this->connection()) {
            $this->text(sprintf(
                'Tool %s returned %s for %s: %s',
                $origin['use']->name,
                $result->status,
                Json::encode($origin['use']->input),
                Json::encode($blocks)
            ), 'USER', true);
            unset($this->toolOrigins[$result->toolUseId]);
            return;
        }
        $this->event('contentStart', $content + [
            'type' => 'TOOL', 'interactive' => false, 'role' => 'TOOL',
            'toolResultInputConfiguration' => ['toolUseId' => $result->toolUseId, 'type' => 'TEXT', 'textInputConfiguration' => self::TEXT_CONFIG],
        ]);
        $this->event('toolResult', $content + ['content' => Json::encode(count($blocks) === 1 ? $blocks[0] : ['content' => $blocks])]);
        $this->event('contentEnd', $content);
        unset($this->toolOrigins[$result->toolUseId]);
    }

    /** @return array{promptName: string, contentName: string} */
    private function content(string $id): array
    {
        return ['promptName' => $this->connection(), 'contentName' => $id];
    }

    /** @return array<string, int|string> */
    private function audioConfig(int $rate): array
    {
        return ['mediaType' => 'audio/lpcm', 'sampleRateHertz' => $rate, 'sampleSizeBits' => 16,
            'channelCount' => 1, 'audioType' => 'SPEECH', 'encoding' => 'base64'];
    }

    /** @param array<string, mixed> $data */
    private function event(string $type, array $data): void
    {
        $this->transport->send(['event' => [$type => $data === [] ? new \stdClass() : $data]]);
    }

    /**
     * @param list<Message> $messages
     * @return list<array{string, string}>
     */
    private static function history(array $messages): array
    {
        $history = [];
        $bytes = 0;
        foreach (array_reverse($messages) as $message) {
            $blocks = array_filter($message->content, static fn (ContentBlock $block): bool => $block instanceof TextBlock);
            if ($blocks === []) {
                continue;
            }
            $text = implode("\n", array_map(static fn (TextBlock $block): string => $block->text, $blocks));
            if (strlen($text) > self::HISTORY_MESSAGE_BYTES) {
                $text = substr($text, 0, self::HISTORY_MESSAGE_BYTES);
                for ($cut = 0; $cut < 3 && preg_match('//u', $text) !== 1; $cut++) {
                    $text = substr($text, 0, -1);
                }
            }
            $bytes += strlen($text);
            if ($bytes > self::HISTORY_TOTAL_BYTES) {
                break;
            }
            $history[] = [strtoupper($message->role->value), $text];
        }

        return array_reverse($history);
    }

    private function connection(): string
    {
        return $this->connectionId ?? throw new \LogicException('Start Nova Sonic before exchanging events.');
    }
}
