<?php

/**
 * Derived from strands-py/src/strands/bidi/models/openai/live.py (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Sync\LocalMutex;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use Revolt\EventLoop;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiConnectionStartEvent;
use Strands\Bidi\Types\BidiConnectionStopEvent;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Exceptions\ModelException;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Runtime\AggregateException;
use Strands\Support\Json;
use Strands\Support\Media;
use Strands\Tools\ToolSpec;

/** OpenAI Live audio sessions with Responses delegation and saved-session forks. */
final class OpenAILiveModel implements RestartableBidiModel, AudioCapable
{
    private const string ENDPOINT = 'wss://api.openai.com/v1/live/sessions';

    private readonly JsonTransport $transport;
    private readonly LocalMutex $sendLock;
    private readonly string $apiKey;
    private readonly Uri $endpoint;
    private readonly ?string $organization;
    private readonly ?string $project;
    private OpenAILiveEvents $events;
    private ?string $sessionId = null;
    private ?string $sessionModel = null;
    private bool $connected = false;
    private bool $closed = false;
    private bool $receiving = false;
    private bool $announce = false;
    private ?DeferredCancellation $receiver = null;
    /** @var DeferredFuture<null>|null */
    private ?DeferredFuture $activeRead = null;

    /** @param string|array{id: string}|null $voice */
    public function __construct(
        private readonly string $model,
        private readonly OpenAILiveDelegationConfig $delegation,
        #[\SensitiveParameter] ?string $apiKey = null,
        private readonly string|array|null $voice = null,
        private readonly int $sampleRate = 24_000,
        ?JsonTransport $transport = null,
        string $endpoint = self::ENDPOINT,
        ?string $organization = null,
        ?string $project = null,
        private readonly ConnectionConfig $connection = new ConnectionConfig(autoRestart: false),
    ) {
        $this->apiKey = $apiKey ?? (getenv('OPENAI_API_KEY') ?: '');
        $this->organization = $organization ?? (getenv('OPENAI_ORGANIZATION') ?: null);
        $this->project = $project ?? (getenv('OPENAI_PROJECT') ?: null);
        $this->endpoint = new Uri($endpoint);
        if ($model === '' || $this->apiKey === '' || !in_array($sampleRate, [16_000, 24_000], true)) {
            throw new \InvalidArgumentException('OpenAI Live requires a model ID, an API key, and a sample rate of 16000 or 24000 Hz.');
        }
        if (!in_array($this->endpoint->getScheme(), ['wss', 'ws'], true) || $this->endpoint->getHost() === '') {
            throw new \InvalidArgumentException('OpenAI Live requires a WebSocket endpoint.');
        }
        $this->transport = $transport ?? new WebSocketTransport();
        $this->events = new OpenAILiveEvents($sampleRate);
        $this->sendLock = new LocalMutex();
    }

    public function modelId(): string
    {
        return $this->model;
    }

    public function audioConfiguration(): AudioConfiguration
    {
        return AudioConfiguration::pcm($this->sampleRate, $this->sampleRate);
    }

    public function connectionConfig(): ConnectionConfig
    {
        return $this->connection;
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
        $audio = $this->audioConfig();
        if ($this->voice !== null) {
            $audio['output'] = ['voice' => $this->voice];
        }
        $session = Json::omitNull([
            'model' => $this->model, 'store' => true, 'instructions' => $systemPrompt, 'audio' => $audio,
            'input' => self::history($messages), 'delegation' => $this->delegation->wire($systemPrompt, $tools),
        ]);
        $this->open($this->endpoint, $session, [], $cancellation);
    }

    public function restart(?string $systemPrompt, array $tools, array $messages, ?Cancellation $cancellation = null): void
    {
        $parent = $this->sessionId ?? throw new \LogicException('OpenAI Live requires a saved session ID to fork.');
        $pending = $this->events->pendingTools;
        $this->stop();
        $endpoint = $this->endpoint->withPath(rtrim($this->endpoint->getPath(), '/') . '/' . rawurlencode($parent) . '/fork');
        $this->open($endpoint, ['audio' => $this->audioConfig()], $pending, $cancellation);
    }

    public function send(BidiMessage|AudioDelta $content): void
    {
        $lock = $this->sendLock->acquire();
        try {
            $this->requireSession();
            if ($content instanceof AudioDelta) {
                $bytes = $content->source['bytes'] ?? null;
                if ($content->format !== 'pcm' || $bytes === null || strlen($bytes) % 2 !== 0) {
                    throw new \InvalidArgumentException('OpenAI Live audio must contain complete PCM16 samples.');
                }
                $this->transport->send(['type' => 'session.input_audio.append', 'audio' => base64_encode($bytes)]);
                return;
            }
            foreach ($this->items($content) as $item) {
                $this->transport->send(['type' => 'response.item.create', 'item' => $item]);
                if ($item['type'] === 'function_call_output') {
                    unset($this->events->pendingTools[$item['call_id']]);
                }
            }
            if ($this->events->pendingTools === []) {
                $this->transport->send(['type' => 'response.create']);
            }
        } finally {
            $lock->release();
        }
    }

    /** @return iterable<BidiOutputEvent> */
    public function receive(?Cancellation $cancellation = null): iterable
    {
        $id = $this->requireSession();
        if ($this->receiving) {
            throw new \LogicException('Only one OpenAI Live event reader may be active.');
        }
        $this->receiving = true;
        $this->receiver = new DeferredCancellation();
        $signal = $this->receiver->getCancellation();
        $cancellation = $cancellation === null ? $signal : new CompositeCancellation($signal, $cancellation);
        try {
            if ($this->announce) {
                $this->announce = false;
                yield new BidiConnectionStartEvent($id, $this->sessionModel ?? $this->model);
            }
            while ($this->connected && ($event = $this->next($cancellation)) !== null) {
                if (($event['type'] ?? null) === 'session.closed') {
                    $this->closed = true;
                    $reason = $event['reason'] ?? null;
                    if ($reason === 'expired') {
                        throw new ConnectionTimeoutError('OpenAI Live session expired.');
                    }
                    if ($reason !== 'close_requested') {
                        throw new ModelException('OpenAI Live session closed: ' . (is_string($reason) ? $reason : 'unknown'));
                    }
                    yield from $this->events->finish();
                    yield new BidiConnectionStopEvent($id, 'user_request');
                    return;
                }
                yield from $this->events->convert($event);
            }
            if ($this->connected) {
                $this->closed = true;
                throw new ModelException('OpenAI Live closed without a session close event.');
            }
        } finally {
            $this->receiver = null;
            $this->receiving = false;
        }
    }

    public function stop(): void
    {
        if (!$this->connected) {
            return;
        }
        $this->connected = false;
        $this->receiver?->cancel();
        $lock = $this->sendLock->acquire();
        try {
            try {
                if ($this->sessionId !== null && !$this->closed) {
                    $this->finishSession();
                }
            } catch (\Throwable $error) {
                try {
                    $this->transport->close();
                } catch (\Throwable $cleanup) {
                    AggregateException::throwIfAny([$error, $cleanup]);
                }
                throw $error;
            }
            $this->transport->close();
        } finally {
            $this->sessionId = null;
            $this->sessionModel = null;
            $this->closed = true;
            $this->announce = false;
            $lock->release();
        }
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, true> $pending
     */
    private function open(Uri $endpoint, array $session, array $pending, ?Cancellation $cancellation): void
    {
        if ($this->connected || $this->receiving) {
            throw new \LogicException('Stop the active OpenAI Live connection before opening another.');
        }
        $headers = Json::omitNull(['Authorization' => 'Bearer ' . $this->apiKey,
            'OpenAI-Organization' => $this->organization, 'OpenAI-Project' => $this->project]);
        $this->transport->connect(new Request('GET', $endpoint, $headers), $cancellation);
        $this->connected = true;
        $this->closed = false;
        try {
            $this->transport->send(['type' => 'session.start', 'session' => $session]);
            $started = $this->transport->receive($cancellation);
            if (($started['type'] ?? null) === 'error') {
                OpenAILiveEvents::fail($started['error'] ?? []);
            }
            $id = $started['session']['id'] ?? null;
            if (($started['type'] ?? null) !== 'session.started' || !is_string($id) || $id === '') {
                throw new ModelException('OpenAI Live did not acknowledge session setup.');
            }
            $this->sessionId = $id;
            $this->sessionModel = is_string($started['session']['model'] ?? null) ? $started['session']['model'] : null;
            $this->events = new OpenAILiveEvents($this->sampleRate, $pending);
            $this->announce = true;
        } catch (\Throwable $error) {
            try {
                $this->stop();
            } catch (\Throwable $cleanup) {
                AggregateException::throwIfAny([$error, $cleanup]);
            }
            throw $error;
        }
    }

    private function finishSession(): void
    {
        $this->transport->send(['type' => 'session.close']);
        $deadline = new DeferredCancellation();
        $timer = EventLoop::delay(2, static fn () => $deadline->cancel());
        try {
            $cancellation = $deadline->getCancellation();
            $this->activeRead?->getFuture()->await($cancellation);
            while (!$this->closed && ($event = $this->transport->receive($cancellation)) !== null) {
                if (($event['type'] ?? null) === 'error') {
                    OpenAILiveEvents::fail($event['error'] ?? []);
                }
                $this->closed = ($event['type'] ?? null) === 'session.closed';
            }
            if (!$this->closed) {
                throw new ModelException('OpenAI Live disconnected before finalizing the session.');
            }
        } finally {
            EventLoop::cancel($timer);
        }
    }

    /** @return array<string, mixed>|null */
    private function next(Cancellation $cancellation): ?array
    {
        $this->activeRead = $active = new DeferredFuture();
        try {
            return $this->transport->receive($cancellation);
        } finally {
            $this->activeRead = null;
            $active->complete(null);
        }
    }

    private function requireSession(): string
    {
        return $this->connected && !$this->closed && $this->sessionId !== null
            ? $this->sessionId : throw new \LogicException('Start OpenAI Live before exchanging events.');
    }

    /** @return array{format: array{type: 'audio/pcm', rate: int}} */
    private function audioConfig(): array
    {
        return ['format' => ['type' => 'audio/pcm', 'rate' => $this->sampleRate]];
    }

    /**
     * @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    private static function history(array $messages): array
    {
        $items = [];
        foreach ($messages as $message) {
            $blocks = array_filter($message->content, static fn (ContentBlock $block): bool => $block instanceof TextBlock);
            $text = implode("\n", array_map(static fn (TextBlock $block): string => $block->text, $blocks));
            if ($text !== '') {
                $items[] = ['role' => $message->role->value, 'content' => [[
                    'type' => $message->role === Role::Assistant ? 'output_text' : 'input_text', 'text' => $text,
                ]]];
            }
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private function items(BidiMessage $message): array
    {
        if ($message->content === []) {
            throw new \InvalidArgumentException('OpenAI Live messages must contain at least one block.');
        }
        $items = [];
        $parts = [];
        $pending = $this->events->pendingTools;
        foreach ($message->content as $block) {
            if ($block instanceof ToolResultBlock) {
                $id = $block->toolUseId;
                if (!isset($pending[$id])) {
                    throw new \InvalidArgumentException('Tool results must match pending OpenAI Live calls.');
                }
                unset($pending[$id]);
                $output = [['type' => 'input_text', 'text' => Json::encode(['status' => $block->status])]];
                array_push($output, ...array_map(self::part(...), $block->content));
                $items[] = ['type' => 'function_call_output', 'call_id' => $id, 'output' => $output];
            } else {
                $part = self::part($block);
                $parts[] = $part['type'] === 'input_image' ? $part + ['detail' => 'auto'] : $part;
            }
        }
        if ($parts !== []) {
            $items[] = ['type' => 'message', 'role' => 'user', 'content' => $parts];
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private static function part(ContentBlock $block): array
    {
        return match (true) {
            $block instanceof TextBlock => ['type' => 'input_text', 'text' => $block->text],
            $block instanceof JsonBlock => ['type' => 'input_text', 'text' => Json::encode($block->json)],
            $block instanceof ImageBlock && isset($block->source['bytes']) => ['type' => 'input_image',
                'image_url' => Media::dataUrl($block->source['bytes'], Media::mimeTypeForFormat($block->format))],
            $block instanceof DocumentBlock && isset($block->source['bytes']) => ['type' => 'input_file',
                'filename' => ($block->name === '' ? 'document' : $block->name) . '.' . $block->format,
                'file_data' => Media::dataUrl($block->source['bytes'], Media::mimeTypeForFormat($block->format))],
            default => throw new \InvalidArgumentException('OpenAI Live cannot send the requested content block.'),
        };
    }
}
