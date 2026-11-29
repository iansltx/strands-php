<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiConnectionStartEvent;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Messages\ContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;
use Strands\Support\Media;
use Strands\Tools\ToolSpec;

/** OpenAI Realtime sessions using the provider's bidirectional WebSocket protocol. */
final class OpenAIRealtimeModel implements RestartableBidiModel, AudioCapable
{
    public const string DEFAULT_MODEL = 'gpt-realtime';
    private const string ENDPOINT = 'wss://api.openai.com/v1/realtime';
    private const int SAMPLE_RATE = 24000;

    private readonly JsonTransport $transport;
    private readonly string $apiKey;
    private readonly ?string $organization;
    private readonly ?string $project;
    private ?string $connectionId = null;
    private ?TimeoutCancellation $deadline = null;
    private bool $receiving = false;
    private bool $announceConnection = false;
    private bool $responsePending = false;
    private bool $responseRequested = false;
    private bool $inputAudioPending = false;
    /** @var array<string, true> */
    private array $activeResponses = [];
    /** @var array<string, true> */
    private array $pendingTools = [];
    private OpenAIRealtimeEvents $events;

    /** @param array<string, mixed> $params Native session configuration overrides. */
    public function __construct(
        private readonly string $model = self::DEFAULT_MODEL,
        ?string $apiKey = null,
        private readonly ?string $transcriptionModelId = null,
        private readonly string $voice = 'alloy',
        private readonly array $params = [],
        ?JsonTransport $transport = null,
        private readonly string $endpoint = self::ENDPOINT,
        ?string $organization = null,
        ?string $project = null,
        private readonly float $timeoutSeconds = 3000.0,
        private readonly ?ConnectionConfig $connection = null,
    ) {
        $this->apiKey = $apiKey ?? (getenv('OPENAI_API_KEY') ?: '');
        if ($model === '' || $this->apiKey === '') {
            throw new \InvalidArgumentException('OpenAI Realtime requires a model ID and an API key.');
        }
        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0 || $timeoutSeconds > 3000) {
            throw new \InvalidArgumentException('OpenAI Realtime timeout must be between zero and 3000 seconds.');
        }
        $this->organization = $organization ?? (getenv('OPENAI_ORGANIZATION') ?: null);
        $this->project = $project ?? (getenv('OPENAI_PROJECT') ?: null);
        $this->transport = $transport ?? new WebSocketTransport();
        $this->events = new OpenAIRealtimeEvents(self::SAMPLE_RATE, false);
    }

    public function modelId(): string
    {
        return $this->model;
    }

    public function audioConfiguration(): AudioConfiguration
    {
        $session = $this->sessionConfig(null, []);
        return new AudioConfiguration(self::audioStream($session, 'input'), self::audioStream($session, 'output'));
    }

    /** @param array<string, mixed> $session */
    private static function audioStream(array $session, string $direction): AudioStreamConfig
    {
        $format = $session['audio'][$direction]['format'] ?? null;
        $type = is_array($format) ? ($format['type'] ?? null) : null;
        $rate = is_array($format) ? ($format['rate'] ?? null) : null;
        return new AudioStreamConfig(
            is_string($type) && $type !== 'audio/pcm' ? $type : 'pcm',
            is_int($rate) ? $rate : self::SAMPLE_RATE,
        );
    }

    public function connectionConfig(): ConnectionConfig
    {
        return $this->connection ?? new ConnectionConfig(restartAfterSeconds: $this->timeoutSeconds - 300);
    }

    public function restart(?string $systemPrompt, array $tools, array $messages, ?Cancellation $cancellation = null): void
    {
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
            throw new \LogicException('Stop the active OpenAI Realtime session before starting another.');
        }

        $session = $this->sessionConfig($systemPrompt, $tools);
        $outputRate = $session['audio']['output']['format']['rate'] ?? null;
        $transcription = ($session['audio']['input']['transcription'] ?? null) !== null;
        $this->events = new OpenAIRealtimeEvents(is_int($outputRate) ? $outputRate : self::SAMPLE_RATE, $transcription);
        $uri = new Uri($this->endpoint);
        if (!in_array($uri->getScheme(), ['wss', 'ws'], true) || $uri->getHost() === '') {
            throw new \InvalidArgumentException('OpenAI Realtime requires a WebSocket endpoint.');
        }
        $uri = $uri->withQuery(Query::build(array_replace(Query::parse($uri->getQuery()), ['model' => $this->model])));
        $headers = array_filter([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'OpenAI-Organization' => $this->organization,
            'OpenAI-Project' => $this->project,
        ], static fn (?string $header): bool => $header !== null && $header !== '');
        $this->connectionId = bin2hex(random_bytes(16));
        try {
            $this->transport->connect(new Request('GET', $uri, $headers), $cancellation);
            $this->transport->send(['type' => 'session.update', 'session' => $session]);
            $this->sendHistory($messages);
            $this->deadline = new TimeoutCancellation($this->timeoutSeconds);
            $this->announceConnection = true;
        } catch (\Throwable $exception) {
            $this->stop();
            throw $exception;
        }
    }

    public function stop(): void
    {
        if ($this->connectionId === null) {
            return;
        }
        $this->connectionId = null;
        $this->deadline = null;
        $this->announceConnection = false;
        $this->responseRequested = false;
        $this->responsePending = false;
        $this->inputAudioPending = false;
        $this->activeResponses = [];
        $this->pendingTools = [];
        $this->transport->close();
    }

    public function send(BidiMessage|AudioDelta $content): void
    {
        $this->requireConnection();
        if ($content instanceof AudioDelta) {
            $bytes = $content->source['bytes'] ?? null;
            if ($bytes === null || $content->format !== 'pcm') {
                throw new \InvalidArgumentException('OpenAI Realtime requires PCM audio bytes.');
            }
            $this->transport->send(['type' => 'input_audio_buffer.append', 'audio' => base64_encode($bytes)]);
            return;
        }
        if ($content->content === []) {
            throw new \InvalidArgumentException('An OpenAI Realtime input message requires content.');
        }

        $items = [];
        $parts = [];
        foreach ($content->content as $block) {
            if ($block instanceof ToolResultBlock) {
                $items[] = self::toolResult($block);
            } else {
                $parts[] = self::messagePart($block, Role::User);
            }
        }
        if ($items !== [] && $parts !== []) {
            throw new \InvalidArgumentException('Send tool results and user input in separate messages.');
        }
        if ($parts !== []) {
            $items[] = ['type' => 'message', 'role' => 'user', 'content' => $parts];
        }
        foreach ($items as $item) {
            $this->sendItem($item);
            if ($item['type'] === 'function_call_output') {
                unset($this->pendingTools[$item['call_id']]);
            }
        }
        $this->responsePending = true;
        $this->flushResponse();
    }

    /** @return iterable<BidiOutputEvent> */
    public function receive(?Cancellation $cancellation = null): iterable
    {
        $connectionId = $this->requireConnection();
        if ($this->receiving) {
            throw new \LogicException('Only one consumer may receive OpenAI Realtime events at a time.');
        }
        $this->receiving = true;
        $deadline = $this->deadline;
        $caller = $cancellation;
        if ($deadline !== null) {
            $cancellation = $cancellation === null ? $deadline : new CompositeCancellation($deadline, $cancellation);
        }
        try {
            if ($this->announceConnection) {
                $this->announceConnection = false;
                yield new BidiConnectionStartEvent($connectionId, $this->model);
            }
            while ($this->connectionId === $connectionId && ($event = $this->transport->receive($cancellation)) !== null) {
                $this->updateResponseState($event);
                foreach ($this->events->convert($event) as $output) {
                    yield $output;
                }
                if ($this->connectionId === $connectionId) {
                    $this->flushResponse();
                }
            }
        } catch (CancelledException $error) {
            if ($deadline?->isRequested() && !$caller?->isRequested()) {
                throw new ConnectionTimeoutError('OpenAI Realtime connection reached its maximum duration.', previous: $error);
            }
            throw $error;
        } finally {
            $this->receiving = false;
        }
    }

    /**
     * @param list<ToolSpec> $tools
     * @return array<string, mixed>
     */
    private function sessionConfig(?string $prompt, array $tools): array
    {
        $session = self::mergeConfig([
            'type' => 'realtime',
            'instructions' => $prompt ?? 'Speak clearly and keep responses concise.',
            'output_modalities' => ['audio'],
            'audio' => [
                'input' => [
                    'format' => ['type' => 'audio/pcm', 'rate' => self::SAMPLE_RATE],
                    'turn_detection' => ['type' => 'server_vad', 'threshold' => 0.5, 'prefix_padding_ms' => 300, 'silence_duration_ms' => 500],
                    'transcription' => $this->transcriptionModelId === null ? null : ['model' => $this->transcriptionModelId],
                ],
                'output' => ['format' => ['type' => 'audio/pcm', 'rate' => self::SAMPLE_RATE], 'voice' => $this->voice],
            ],
            'tools' => array_map(static fn (ToolSpec $tool): array => [
                'type' => 'function',
                'name' => $tool->name,
                'description' => $tool->description,
                'parameters' => $tool->normalized()['inputSchema']['json'],
            ], $tools),
        ], $this->params);
        $turn = $session['audio']['input']['turn_detection'] ?? null;
        if (!is_array($turn) || ($turn['create_response'] ?? true) !== true || ($turn['interrupt_response'] ?? true) !== true) {
            throw new \InvalidArgumentException('OpenAI Realtime requires turn detection with automatic responses and interruption.');
        }

        return $session;
    }

    /** @param list<Message> $messages */
    private function sendHistory(array $messages): void
    {
        $calls = [];
        foreach ($messages as $index => $message) {
            if (
                ($message->metadata['custom']['bidi']['kind'] ?? null) === 'tool_dispatch' ||
                ($messages[$index + 1]->metadata['custom']['bidi']['kind'] ?? null) === 'tool_dispatch'
            ) {
                continue;
            }
            $parts = [];
            foreach ($message->content as $block) {
                if ($block instanceof TextBlock || $block instanceof ImageBlock) {
                    $parts[] = self::messagePart($block, $message->role);
                } elseif ($block instanceof ToolUseBlock) {
                    $this->sendItem([
                        'type' => 'function_call', 'call_id' => $block->toolUseId, 'name' => $block->name, 'arguments' => Json::encode($block->input),
                    ]);
                    $calls[$block->toolUseId] = true;
                } elseif ($block instanceof ToolResultBlock && isset($calls[$block->toolUseId])) {
                    $this->sendItem(self::toolResult($block));
                }
            }
            if ($parts !== []) {
                $this->sendItem(['type' => 'message', 'role' => $message->role->value, 'content' => $parts]);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function messagePart(TextBlock|ImageBlock $block, Role $role): array
    {
        if ($block instanceof TextBlock) {
            return ['type' => $role === Role::Assistant ? 'output_text' : 'input_text', 'text' => $block->text];
        }
        if ($role !== Role::User || !isset($block->source['bytes'])) {
            throw new \InvalidArgumentException('OpenAI Realtime requires user image bytes.');
        }

        return ['type' => 'input_image', 'image_url' => Media::dataUrl($block->source['bytes'], Media::mimeTypeForFormat($block->format))];
    }

    /** @return array{type: 'function_call_output', call_id: string, output: string} */
    private static function toolResult(ToolResultBlock $block): array
    {
        if (!array_all($block->content, static fn (ContentBlock $content): bool => $content instanceof TextBlock || $content instanceof JsonBlock)) {
            throw new \InvalidArgumentException('OpenAI Realtime tool results require text or JSON content.');
        }

        return ['type' => 'function_call_output', 'call_id' => $block->toolUseId, 'output' => Json::encode($block->content)];
    }

    /** @param array<string, mixed> $item */
    private function sendItem(array $item): void
    {
        $this->transport->send(['type' => 'conversation.item.create', 'item' => ['id' => bin2hex(random_bytes(16)), ...$item]]);
    }

    /** @param array<string, mixed> $event */
    private function updateResponseState(array $event): void
    {
        $type = $event['type'] ?? null;
        $response = $event['response'] ?? null;
        $id = is_array($response) && is_string($response['id'] ?? null) ? $response['id'] : 'response';
        if ($type === 'response.created') {
            $this->responseRequested = false;
            $this->activeResponses[$id] = true;
        } elseif ($type === 'response.done') {
            unset($this->activeResponses[$id]);
            $this->responseRequested = false;
        } elseif ($type === 'input_audio_buffer.speech_started') {
            $this->inputAudioPending = true;
        } elseif ($type === 'input_audio_buffer.committed' || $type === 'input_audio_buffer.cleared') {
            $this->inputAudioPending = false;
        }

        $item = $event['item'] ?? null;
        if (
            $type === 'response.output_item.done' && is_array($item) && ($item['type'] ?? null) === 'function_call'
            && ($item['status'] ?? null) === 'completed' && is_string($item['call_id'] ?? null)
        ) {
            $this->pendingTools[$item['call_id']] = true;
        }
    }

    private function flushResponse(): void
    {
        if (!$this->responsePending || $this->responseRequested || $this->inputAudioPending || $this->activeResponses !== [] || $this->pendingTools !== []) {
            return;
        }

        $this->responsePending = false;
        $this->responseRequested = true;
        try {
            $this->transport->send(['type' => 'response.create']);
        } catch (\Throwable $exception) {
            $this->responseRequested = false;
            $this->responsePending = true;
            throw $exception;
        }
    }

    private function requireConnection(): string
    {
        return $this->connectionId ?? throw new \LogicException('Start the OpenAI Realtime session before using it.');
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function mergeConfig(array $defaults, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $current = $defaults[$key] ?? null;
            $defaults[$key] = is_array($current) && !array_is_list($current) && is_array($value) && !array_is_list($value)
                ? self::mergeConfig($current, $value) : $value;
        }

        return $defaults;
    }
}
