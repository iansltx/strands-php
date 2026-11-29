<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Amp\Cancellation;
use Amp\Sync\LocalMutex;
use GuzzleHttp\Psr7\Request;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiConnectionRestartEvent;
use Strands\Bidi\Types\BidiConnectionStartEvent;
use Strands\Bidi\Types\BidiConnectionWarningEvent;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Exceptions\ModelException;
use Strands\Messages\ContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Runtime\AggregateException;
use Strands\Support\Media;
use Strands\Tools\ToolSpec;

/** Gemini Live with native WebSocket input, tool results, and session resumption. */
final class GoogleGeminiLiveModel implements RestartableBidiModel, AudioCapable
{
    private const string ENDPOINT = 'wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContent';

    private readonly string $apiKey;
    private readonly LocalMutex $socketLock;
    private readonly JsonTransport $transport;
    private GoogleGeminiLiveEvents $events;
    private ?string $connectionId = null;
    private ?string $resumptionHandle = null;
    private ?string $usedHandle = null;
    private bool $receiving = false;
    private bool $warned = false;
    private bool $announceConnection = false;

    /** @var array<string, mixed> */
    private array $setup = [];

    /** @param array<string, mixed> $params Native Live API setup overrides. */
    public function __construct(
        private readonly string $model,
        ?string $apiKey = null,
        private readonly ?string $voice = null,
        private readonly int $inputSampleRate = 16000,
        private readonly int $outputSampleRate = 24000,
        private readonly array $params = [],
        ?JsonTransport $transport = null,
        private readonly string $endpoint = self::ENDPOINT,
        private readonly bool $realtimeTextInput = false,
        private readonly ConnectionConfig $connection = new ConnectionConfig(restartAfterSeconds: 540),
    ) {
        $this->apiKey = $apiKey ?? (getenv('GOOGLE_API_KEY') ?: (getenv('GEMINI_API_KEY') ?: ''));
        if ($model === '' || $this->apiKey === '' || min($inputSampleRate, $outputSampleRate) < 1) {
            throw new \InvalidArgumentException('Gemini Live requires a model ID, API key, and positive sample rates.');
        }
        $this->transport = $transport ?? new WebSocketTransport();
        $this->socketLock = new LocalMutex();
        $this->events = new GoogleGeminiLiveEvents($outputSampleRate);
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
        return $this->connection;
    }

    public function restart(?string $systemPrompt, array $tools, array $messages, ?Cancellation $cancellation = null): void
    {
        $handle = $this->resumptionHandle;
        if ($this->connectionId !== null && $handle !== null && $handle !== $this->usedHandle) {
            $this->reconnect($handle, $cancellation);
            $this->announceConnection = true;
            return;
        }
        $this->stop();
        $this->start($systemPrompt, $tools, $messages, $cancellation);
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
        if ($this->connectionId !== null || $this->receiving) {
            throw new \LogicException('Stop the active Gemini Live connection before starting another.');
        }
        $history = self::history($messages);
        $this->setup = $this->setup($systemPrompt, $tools);
        $this->events = new GoogleGeminiLiveEvents($this->outputSampleRate);
        $this->connectionId = bin2hex(random_bytes(16));
        $lock = $this->socketLock->acquire();
        try {
            $this->openSocket($history === [] ? $this->setup : [
                ...$this->setup, 'historyConfig' => ['initialHistoryInClientContent' => true],
            ], $cancellation);
            if ($history !== []) {
                $this->transport->send(['clientContent' => ['turns' => $history, 'turnComplete' => true]]);
            }
            $this->announceConnection = true;
        } catch (\Throwable $error) {
            $this->closeAfterFailure($error);
        } finally {
            $lock->release();
        }
    }

    public function stop(): void
    {
        if ($this->connectionId === null) {
            return;
        }
        $this->connectionId = null;
        $this->resumptionHandle = null;
        $this->usedHandle = null;
        $this->warned = false;
        $this->announceConnection = false;
        $this->transport->close();
    }

    public function send(BidiMessage|AudioDelta $content): void
    {
        $lock = $this->socketLock->acquire();
        try {
            $this->requireConnection();
            if ($content instanceof AudioDelta) {
                $bytes = $content->source['bytes'] ?? null;
                if ($bytes === null || $content->format !== 'pcm') {
                    throw new \InvalidArgumentException('Gemini Live requires PCM audio bytes.');
                }
                $this->transport->send(['realtimeInput' => ['audio' => [
                    'data' => base64_encode($bytes), 'mimeType' => 'audio/pcm;rate=' . $this->inputSampleRate,
                ]]]);
            } else {
                $this->sendMessage($content);
            }
        } finally {
            $lock->release();
        }
    }

    /** @return iterable<BidiOutputEvent> */
    public function receive(?Cancellation $cancellation = null): iterable
    {
        $connectionId = $this->requireConnection();
        if ($this->receiving) {
            throw new \LogicException('Only one consumer may receive Gemini Live events at a time.');
        }
        $this->receiving = true;
        try {
            if ($this->announceConnection) {
                $this->announceConnection = false;
                yield new BidiConnectionStartEvent($connectionId, $this->model);
            }
            while ($this->connectionId !== null) {
                $message = $this->transport->receive($cancellation);
                if ($message !== null) {
                    $this->captureHandle($message['sessionResumptionUpdate'] ?? null);
                    if (isset($message['goAway'])) {
                        $this->warned = true;
                        $time = $message['goAway']['timeLeft'] ?? '';
                        $seconds = is_string($time) && preg_match('/^(\d+(?:\.\d+)?)s$/D', $time, $matches) === 1
                            ? (float) $matches[1] : 0.0;
                        yield new BidiConnectionWarningEvent($seconds);
                    }
                    yield from $this->events->convert($message);
                }

                $handle = $this->resumptionHandle;
                if (
                    $this->connection->autoRestart && $this->connectionId !== null && $handle !== null && $handle !== $this->usedHandle &&
                    ($message === null || ($this->warned && $this->events->idle()))
                ) {
                    $interrupted = !$this->events->idle();
                    yield new BidiConnectionRestartEvent($interrupted ? 'timeout' : 'scheduled', turnInterrupted: $interrupted);
                    $this->reconnect($handle, $cancellation);
                    yield new BidiConnectionStartEvent($this->requireConnection(), $this->model);
                } elseif ($message === null) {
                    if ($this->warned) {
                        throw new ConnectionTimeoutError('Gemini Live closed after a GoAway event.');
                    }
                    return;
                }
            }
        } finally {
            $this->receiving = false;
        }
    }

    /** @param array<string, mixed> $setup */
    private function openSocket(array $setup, ?Cancellation $cancellation): void
    {
        $this->transport->connect(new Request('GET', $this->endpoint, ['x-goog-api-key' => $this->apiKey]), $cancellation);
        $this->transport->send(['setup' => $setup]);
        $confirmation = $this->transport->receive($cancellation);
        if ($confirmation === null || !array_key_exists('setupComplete', $confirmation)) {
            throw new ModelException('Gemini Live closed or rejected the session setup.');
        }
    }

    private function reconnect(string $handle, ?Cancellation $cancellation): void
    {
        $lock = $this->socketLock->acquire();
        try {
            $this->requireConnection();
            $this->usedHandle = $handle;
            $this->transport->close();
            $this->openSocket([...$this->setup, 'sessionResumption' => ['handle' => $handle]], $cancellation);
            $this->connectionId = bin2hex(random_bytes(16));
            $this->events->resetStreams();
            $this->warned = false;
        } catch (\Throwable $error) {
            $this->closeAfterFailure($error);
        } finally {
            $lock->release();
        }
    }

    private function captureHandle(mixed $update): void
    {
        if (!is_array($update)) {
            return;
        }
        if (($update['resumable'] ?? false) !== true) {
            $this->resumptionHandle = null;
        } elseif (is_string($update['newHandle'] ?? null) && $update['newHandle'] !== '') {
            $this->resumptionHandle = $update['newHandle'];
        }
    }

    private function sendMessage(BidiMessage $message): void
    {
        if ($message->content === []) {
            throw new \InvalidArgumentException('A Gemini Live message requires content.');
        }
        $parts = [];
        $responses = [];
        $resultCount = 0;
        $onlyText = true;
        foreach ($message->content as $block) {
            if ($block instanceof ToolResultBlock) {
                $resultCount++;
                $name = $this->events->toolNames[$block->toolUseId] ?? null;
                if ($name !== null) {
                    $responses[] = self::result($block, $name);
                }
            } elseif ($block instanceof TextBlock) {
                $parts[] = ['text' => $block->text];
            } else {
                $onlyText = false;
                $parts[] = self::image($block);
            }
        }
        if ($resultCount > 0 && $parts !== []) {
            throw new \InvalidArgumentException('Send tool results and user input in separate messages.');
        }
        if ($responses !== []) {
            $this->transport->send(['toolResponse' => ['functionResponses' => $responses]]);
            foreach ($responses as $response) {
                unset($this->events->toolNames[$response['id']]);
            }
        }
        if ($parts !== []) {
            if ($onlyText && $this->realtimeTextInput) {
                $this->transport->send(['realtimeInput' => ['text' => implode("\n", array_column($parts, 'text'))]]);
            } else {
                $this->transport->send(['clientContent' => ['turns' => [['role' => 'user', 'parts' => $parts]], 'turnComplete' => true]]);
            }
        }
    }

    /** @return array{id: string, name: string, response: array<string, mixed>} */
    private static function result(ToolResultBlock $result, string $name): array
    {
        $content = array_map(static function (ContentBlock $block): array {
            if (!$block instanceof TextBlock && !$block instanceof JsonBlock) {
                throw new \InvalidArgumentException('Gemini Live tool results require text or JSON content.');
            }
            return $block->toArray();
        }, $result->content);

        return [
            'id' => $result->toolUseId, 'name' => $name,
            'response' => count($content) === 1 ? $content[0] : ['result' => $content],
        ];
    }

    /** @return array<string, mixed> */
    private static function image(ImageBlock $block): array
    {
        if (!isset($block->source['bytes'])) {
            throw new \InvalidArgumentException('Gemini Live requires image bytes.');
        }
        return ['inlineData' => ['data' => Media::encodeBase64($block->source['bytes']), 'mimeType' => Media::mimeTypeForFormat($block->format)]];
    }

    /**
     * @param list<ToolSpec> $tools
     * @return array<string, mixed>
     */
    private function setup(?string $systemPrompt, array $tools): array
    {
        $setup = [
            'model' => str_starts_with($this->model, 'models/') ? $this->model : 'models/' . $this->model,
            'generationConfig' => ['responseModalities' => ['AUDIO']],
            'inputAudioTranscription' => new \stdClass(),
            'outputAudioTranscription' => new \stdClass(),
            'contextWindowCompression' => ['slidingWindow' => new \stdClass()],
            'sessionResumption' => new \stdClass(),
        ];
        if ($this->voice !== null) {
            $setup['generationConfig']['speechConfig'] = [
                'voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $this->voice]],
            ];
        }
        if ($systemPrompt !== null) {
            $setup['systemInstruction'] = ['parts' => [['text' => $systemPrompt]]];
        }
        if ($tools !== []) {
            $setup['tools'] = [['functionDeclarations' => array_map(static fn (ToolSpec $tool): array => [
                'name' => $tool->name, 'description' => $tool->description, 'parameters' => $tool->normalized()['inputSchema']['json'],
            ], $tools)]];
        }

        return array_replace_recursive($setup, $this->params);
    }

    /**
     * @param list<Message> $messages
     * @return list<array{role: string, parts: non-empty-list<array{text: string}>}>
     */
    private static function history(array $messages): array
    {
        $turns = [];
        foreach ($messages as $message) {
            $parts = [];
            foreach ($message->content as $block) {
                if ($block instanceof TextBlock) {
                    $parts[] = ['text' => $block->text];
                }
            }
            if ($parts !== []) {
                $turns[] = ['role' => $message->role === Role::Assistant ? 'model' : 'user', 'parts' => $parts];
            }
        }

        return $turns;
    }

    private function requireConnection(): string
    {
        return $this->connectionId ?? throw new \LogicException('Start the Gemini Live connection before using it.');
    }

    private function closeAfterFailure(\Throwable $primary): never
    {
        try {
            $this->stop();
        } catch (\Throwable $secondary) {
            AggregateException::throwIfAny([$primary, $secondary]);
        }
        throw $primary;
    }
}
