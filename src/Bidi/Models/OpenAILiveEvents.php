<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Strands\Bidi\Types\BidiAudioDeltaEvent;
use Strands\Bidi\Types\BidiAudioStartEvent;
use Strands\Bidi\Types\BidiAudioStopEvent;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiResponseStartEvent;
use Strands\Bidi\Types\BidiResponseStopEvent;
use Strands\Bidi\Types\BidiTextDeltaEvent;
use Strands\Bidi\Types\BidiTextStartEvent;
use Strands\Bidi\Types\BidiTextStopEvent;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Bidi\Types\BidiTranscriptDeltaEvent;
use Strands\Bidi\Types\BidiTranscriptStartEvent;
use Strands\Bidi\Types\BidiTranscriptStopEvent;
use Strands\Bidi\Types\BidiUsageEvent;
use Strands\Bidi\Types\TokenDetails;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;

/** @internal Converts a Live session's audio and delegated Responses events. */
final class OpenAILiveEvents
{
    private ?string $responseId = null;
    private ?string $audioId = null;
    /** @var array<string, OpenAILiveDelegation> */
    private array $delegations = [];

    /** @param array<string, true> $pendingTools */
    public function __construct(private readonly int $sampleRate, public array $pendingTools = [])
    {
    }

    /**
     * @param array<string, mixed> $frame
     * @return list<BidiOutputEvent>
     */
    public function convert(array $frame): array
    {
        $delta = is_string($frame['delta'] ?? null) ? $frame['delta'] : '';

        return match ($frame['type'] ?? null) {
            'session.output_audio.delta' => $this->audio($delta),
            'session.input_transcript.delta' => $this->transcript('user', $delta),
            'session.output_transcript.delta' => $this->transcript('assistant', $delta),
            'response.event' => $this->delegated($frame),
            'error' => self::fail($frame['error'] ?? []),
            default => [],
        };
    }

    /** @return list<BidiOutputEvent> */
    public function finish(): array
    {
        $events = [];
        foreach ($this->delegations as $delegation) {
            foreach ($delegation->textIds as $key => $id) {
                if ($id !== null) {
                    $events[] = new BidiTextStopEvent($id);
                    $delegation->textIds[$key] = null;
                }
            }
        }
        if ($this->audioId !== null) {
            $events[] = new BidiAudioStopEvent($this->audioId);
            $this->audioId = null;
        }
        if ($this->responseId !== null) {
            $events[] = new BidiResponseStopEvent($this->responseId);
            $this->responseId = null;
        }

        return $events;
    }

    /** @return list<BidiOutputEvent> */
    private function startResponse(): array
    {
        if ($this->responseId !== null) {
            return [];
        }
        $this->responseId = bin2hex(random_bytes(16));

        return [new BidiResponseStartEvent($this->responseId)];
    }

    /** @return list<BidiOutputEvent> */
    private function audio(string $delta): array
    {
        $events = $this->startResponse();
        if ($this->audioId === null) {
            $this->audioId = bin2hex(random_bytes(16));
            $events[] = new BidiAudioStartEvent($this->audioId);
        }
        $events[] = new BidiAudioDeltaEvent($delta, 'pcm', $this->sampleRate, 1, $this->audioId);

        return $events;
    }

    /**
     * @param 'user'|'assistant' $role
     * @return list<BidiOutputEvent>
     */
    private function transcript(string $role, string $delta): array
    {
        $id = bin2hex(random_bytes(16));

        return [
            ...($role === 'assistant' ? $this->startResponse() : []),
            new BidiTranscriptStartEvent($role, $id), new BidiTranscriptDeltaEvent($delta, $role, $id), new BidiTranscriptStopEvent($role, $id),
        ];
    }

    /**
     * @param array<string, mixed> $frame
     * @return list<BidiOutputEvent>
     */
    private function delegated(array $frame): array
    {
        $event = $frame['event'] ?? null;
        if (!is_array($event)) {
            return [];
        }
        $key = is_string($frame['delegation_id'] ?? null) ? $frame['delegation_id'] : '';
        $type = $event['type'] ?? '';
        if (in_array($type, ['response.failed', 'response.incomplete', 'error'], true)) {
            self::fail($event['response']['error'] ?? $event['response']['incomplete_details'] ?? $event);
        }
        if ($type === 'response.created' && is_string($event['response']['id'] ?? null)) {
            $this->delegations[$key] = new OpenAILiveDelegation($event['response']['id']);
            return [];
        }
        $delegation = $this->delegations[$key] ?? null;
        if ($delegation === null) {
            return [];
        }
        if ($type === 'response.completed') {
            return $this->delegationCompleted($key, $delegation, $event);
        }
        $item = $event['item'] ?? null;
        if ($type === 'response.output_item.done' && is_array($item) && ($item['type'] ?? null) === 'function_call') {
            $name = $item['name'] ?? null;
            $id = $item['call_id'] ?? null;
            $args = $item['arguments'] ?? null;
            if (!is_string($name) || !is_string($id) || !is_string($args)) {
                throw new ModelException('OpenAI Live returned a malformed delegated tool call.');
            }
            $delegation->tools[] = new ToolUseBlock($name, $id, Json::decodeObject($args));
            $this->pendingTools[$id] = true;
        }
        if ($type === 'response.output_text.delta' || $type === 'response.output_text.done') {
            return $this->delegationText($delegation, $event, $type === 'response.output_text.done');
        }

        return [];
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    private function delegationText(OpenAILiveDelegation $delegation, array $event, bool $done): array
    {
        $key = Json::encode([$event['item_id'] ?? null, $event['content_index'] ?? null]);
        $known = array_key_exists($key, $delegation->textIds);
        $events = $known ? [] : $this->finish();
        $id = $delegation->textIds[$key] ?? null;
        if ($id === null && (!$done || !$known)) {
            $delegation->textIds[$key] = $id = bin2hex(random_bytes(16));
            array_push($events, ...$this->startResponse());
            $events[] = new BidiTextStartEvent($id);
        }
        if ($id !== null && (!$done || !$known)) {
            $delta = $event['delta'] ?? $event['text'] ?? null;
            if (is_string($delta)) {
                $events[] = new BidiTextDeltaEvent($delta, $id);
            }
        }
        if ($done) {
            unset($delegation->textIds[$key]);
            if ($id !== null) {
                $events[] = new BidiTextStopEvent($id);
            }
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    private function delegationCompleted(string $key, OpenAILiveDelegation $delegation, array $event): array
    {
        if (($event['response']['id'] ?? null) !== $delegation->responseId) {
            throw new ModelException('OpenAI Live completed an unexpected delegated response.');
        }
        $events = [];
        foreach (array_filter($delegation->textIds, is_string(...)) as $id) {
            $events[] = new BidiTextStopEvent($id);
        }
        unset($this->delegations[$key]);
        if ($delegation->tools !== []) {
            $events = [...$events, ...$this->finish(), ...$this->startResponse(), new BidiToolUseBlocksEvent($delegation->tools)];
        }
        $usage = $event['response']['usage'] ?? null;
        if (is_array($usage)) {
            $input = self::tokenCount($usage['input_tokens'] ?? null);
            $output = self::tokenCount($usage['output_tokens'] ?? null);
            $events[] = new BidiUsageEvent(
                $input,
                $output,
                isset($usage['total_tokens']) ? self::tokenCount($usage['total_tokens']) : $input + $output,
                new TokenDetails(cacheRead: self::tokenCount($usage['input_tokens_details']['cached_tokens'] ?? null)),
                new TokenDetails(reasoning: self::tokenCount($usage['output_tokens_details']['reasoning_tokens'] ?? null)),
            );
        }

        return $events;
    }

    public static function fail(mixed $details): never
    {
        $details = is_array($details) ? $details : [];
        $code = is_string($details['code'] ?? null) ? $details['code'] : 'backend_error';
        $message = is_string($details['message'] ?? null) ? $details['message'] : 'The session or its delegated response failed.';
        throw $code === 'rate_limit_exceeded' ? new ModelThrottledError($message) : new ModelException('OpenAI Live ' . $code . ': ' . $message);
    }

    private static function tokenCount(mixed $count): int
    {
        return is_int($count) ? max(0, $count) : 0;
    }
}
