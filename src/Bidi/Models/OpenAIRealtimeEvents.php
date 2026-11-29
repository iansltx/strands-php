<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Strands\Bidi\Types\BidiAudioDeltaEvent;
use Strands\Bidi\Types\BidiAudioStartEvent;
use Strands\Bidi\Types\BidiAudioStopEvent;
use Strands\Bidi\Types\BidiBargeInEvent;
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
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;

/** @internal */
final class OpenAIRealtimeEvents
{
    /** @var array<string, string> */
    private array $audio = [];

    /** @var array<string, bool> */
    private array $transcripts = [];

    /** @var array<string, string> */
    private array $parts = [];

    public function __construct(private readonly int $sampleRate, private readonly bool $inputTranscription)
    {
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    public function convert(array $event): array
    {
        $id = is_string($event['response_id'] ?? null) ? $event['response_id'] : 'response';
        $item = is_string($event['item_id'] ?? null) ? $event['item_id'] : 'input';
        $delta = is_string($event['delta'] ?? null) ? $event['delta'] : '';
        $response = is_array($event['response'] ?? null) ? $event['response'] : [];
        $responseId = is_string($response['id'] ?? null) ? $response['id'] : 'response';

        return match ($event['type'] ?? null) {
            'response.created' => [new BidiResponseStartEvent($responseId)],
            'response.content_part.added' => ($event['part']['type'] ?? null) === 'audio' ? $this->startAudio($id) : [],
            'response.output_audio.delta' => $delta === '' ? [] : [
                ...$this->startAudio($id), new BidiAudioDeltaEvent($delta, 'pcm', $this->sampleRate, 1, $this->audio[$id]),
            ],
            'response.output_audio.done' => $this->stopAudio($id),
            'response.output_text.delta' => $this->assistantDelta($id . ':text', $event, $delta, true),
            'response.output_audio_transcript.delta' => $this->assistantDelta($id, $event, $delta, false),
            'input_audio_buffer.committed' => $this->inputTranscription ? $this->startTranscript('user', $item) : [],
            'conversation.item.input_audio_transcription.delta' => $this->transcriptDelta('user', $item, $delta),
            'conversation.item.input_audio_transcription.segment' => $this->transcriptDelta(
                is_string($event['segment']['role'] ?? null) ? $event['segment']['role'] : 'user',
                $item,
                is_string($event['segment']['text'] ?? null) ? $event['segment']['text'] : '',
            ),
            'conversation.item.input_audio_transcription.completed' => $this->stopTranscript(
                'user',
                $item, is_string($event['transcript'] ?? null) ? $event['transcript'] : '',
            ),
            'conversation.item.input_audio_transcription.failed', 'error' => $this->error($event['error'] ?? null),
            'response.output_item.done' => $this->toolCall($event['item'] ?? null),
            'response.done' => $this->responseDone($responseId, $response),
            default => [],
        };
    }

    /** @return list<BidiOutputEvent> */
    private function startAudio(string $response): array
    {
        if (isset($this->audio[$response])) {
            return [];
        }
        $contentId = $this->audio[$response] = $response . ':audio';

        return [new BidiAudioStartEvent($contentId)];
    }

    /** @return list<BidiOutputEvent> */
    private function stopAudio(string $response): array
    {
        $contentId = $this->audio[$response] ?? null;
        unset($this->audio[$response]);

        return $contentId === null ? [] : [new BidiAudioStopEvent($contentId)];
    }

    /** @return list<BidiOutputEvent> */
    private function startTranscript(string $role, string $id): array
    {
        if (isset($this->transcripts[$id])) {
            return [];
        }
        $this->transcripts[$id] = false;

        return [new BidiTranscriptStartEvent($role, $id)];
    }

    /** @return list<BidiOutputEvent> */
    private function transcriptDelta(string $role, string $id, string $text): array
    {
        if ($text === '') {
            return [];
        }
        $events = $this->startTranscript($role, $id);
        $this->transcripts[$id] = true;
        $events[] = new BidiTranscriptDeltaEvent($text, $role, $id);

        return $events;
    }

    /** @return list<BidiOutputEvent> */
    private function stopTranscript(string $role, string $id, string $text): array
    {
        $events = $this->startTranscript($role, $id);
        if ($text !== '' && !$this->transcripts[$id]) {
            $events[] = new BidiTranscriptDeltaEvent($text, $role, $id);
        }
        unset($this->transcripts[$id]);
        $events[] = new BidiTranscriptStopEvent($role, $id);

        return $events;
    }

    /**
     * @param array<string, mixed> $event
     * @return list<BidiOutputEvent>
     */
    private function assistantDelta(string $content, array $event, string $delta, bool $text): array
    {
        if ($delta === '') {
            return [];
        }
        $item = is_string($event['item_id'] ?? null) ? $event['item_id'] : '';
        $index = is_int($event['content_index'] ?? null) ? $event['content_index'] : 0;
        $part = $item . ':' . $index;
        $previous = $this->parts[$content] ?? null;
        $this->parts[$content] = $part;
        if ($previous !== null && $previous !== $part) {
            $delta = "\n\n" . $delta;
        }
        if (!$text) {
            return $this->transcriptDelta('assistant', $content, $delta);
        }

        return $previous === null
            ? [new BidiTextStartEvent($content), new BidiTextDeltaEvent($delta, $content)]
            : [new BidiTextDeltaEvent($delta, $content)];
    }

    /** @return list<BidiOutputEvent> */
    private function toolCall(mixed $item): array
    {
        if (!is_array($item) || ($item['type'] ?? null) !== 'function_call' || ($item['status'] ?? null) !== 'completed') {
            return [];
        }
        if (!is_string($item['name'] ?? null) || !is_string($item['call_id'] ?? null)) {
            throw new ModelException('OpenAI Realtime sent a tool call without a name or ID.');
        }
        $arguments = is_string($item['arguments'] ?? null) && $item['arguments'] !== '' ? $item['arguments'] : '{}';

        return [new BidiToolUseBlocksEvent([new ToolUseBlock($item['name'], $item['call_id'], Json::decodeObject($arguments))])];
    }

    /**
     * @param array<string, mixed> $response
     * @return list<BidiOutputEvent>
     */
    private function responseDone(string $id, array $response): array
    {
        $events = [];
        if (($response['status'] ?? null) === 'cancelled' && ($response['status_details']['reason'] ?? null) === 'turn_detected') {
            $events[] = new BidiBargeInEvent();
        }
        $events = [...$events, ...$this->stopAudio($id)];
        $parts = self::responseText($response['output'] ?? null);
        if (isset($this->transcripts[$id]) || $parts['transcript'] !== '') {
            $events = [...$events, ...$this->stopTranscript('assistant', $id, $parts['transcript'])];
        }
        $textId = $id . ':text';
        if (isset($this->parts[$textId]) || $parts['text'] !== '') {
            if (!isset($this->parts[$textId])) {
                $events[] = new BidiTextStartEvent($textId);
                $events[] = new BidiTextDeltaEvent($parts['text'], $textId);
            }
            $events[] = new BidiTextStopEvent($textId);
        }
        unset($this->parts[$id], $this->parts[$textId]);
        if (is_array($response['usage'] ?? null)) {
            $events[] = self::usage($response['usage']);
        }
        $events[] = new BidiResponseStopEvent($id);

        return $events;
    }

    /** @return array{text: string, transcript: string} */
    private static function responseText(mixed $output): array
    {
        $text = [];
        $transcript = [];
        foreach (is_array($output) ? $output : [] as $item) {
            if (!is_array($item) || ($item['role'] ?? null) !== 'assistant' || !is_array($item['content'] ?? null)) {
                continue;
            }
            foreach ($item['content'] as $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (($part['type'] ?? null) === 'output_text' && is_string($part['text'] ?? null)) {
                    $text[] = $part['text'];
                }
                if (($part['type'] ?? null) === 'output_audio' && is_string($part['transcript'] ?? null)) {
                    $transcript[] = $part['transcript'];
                }
            }
        }

        return ['text' => implode("\n\n", $text), 'transcript' => implode("\n\n", $transcript)];
    }

    /** @param array<string, mixed> $data */
    private static function usage(array $data): BidiUsageEvent
    {
        $input = is_int($data['input_tokens'] ?? null) ? $data['input_tokens'] : 0;
        $output = is_int($data['output_tokens'] ?? null) ? $data['output_tokens'] : 0;

        return new BidiUsageEvent(
            $input,
            $output,
            is_int($data['total_tokens'] ?? null) ? $data['total_tokens'] : $input + $output,
            self::tokenDetails($data['input_token_details'] ?? null),
            self::tokenDetails($data['output_token_details'] ?? null),
        );
    }

    private static function tokenDetails(mixed $data): ?TokenDetails
    {
        if (!is_array($data) || $data === []) {
            return null;
        }
        $details = [];
        foreach (['text', 'audio', 'image', 'video', 'reasoning', 'cache_read'] as $kind) {
            $key = $kind === 'cache_read' ? 'cached_tokens' : $kind . '_tokens';
            if (is_int($data[$key] ?? null)) {
                $details[$kind] = $data[$key];
            }
        }

        return $details === [] ? null : TokenDetails::fromArray($details);
    }

    /** @return list<BidiOutputEvent> */
    private function error(mixed $error): array
    {
        if (is_array($error) && ($error['code'] ?? null) === 'response_cancel_not_active') {
            return [];
        }

        $message = is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : 'OpenAI Realtime session failed.';
        if (is_array($error) && in_array($error['code'] ?? null, ['session_expired', 'session_timeout'], true)) {
            throw new ConnectionTimeoutError($message);
        }
        throw new ModelException($message);
    }
}
