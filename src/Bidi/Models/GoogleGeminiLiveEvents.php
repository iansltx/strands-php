<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Strands\Bidi\Types\BidiAudioDeltaEvent;
use Strands\Bidi\Types\BidiAudioStartEvent;
use Strands\Bidi\Types\BidiAudioStopEvent;
use Strands\Bidi\Types\BidiBargeInEvent;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiReasoningDeltaEvent;
use Strands\Bidi\Types\BidiReasoningStartEvent;
use Strands\Bidi\Types\BidiReasoningStopEvent;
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
use Strands\Messages\ToolUseBlock;

/** @internal */
final class GoogleGeminiLiveEvents
{
    private ?string $responseId = null;
    private ?string $inputTranscriptId = null;

    /** @var array<'text'|'audio'|'reasoning'|'transcript', string> */
    private array $output = [];

    /** @var array<string, string> */
    public array $toolNames = [];

    public function __construct(private readonly int $outputRate)
    {
    }

    public function idle(): bool
    {
        return $this->responseId === null && $this->inputTranscriptId === null && $this->toolNames === [];
    }

    public function resetStreams(): void
    {
        $this->responseId = null;
        $this->inputTranscriptId = null;
        $this->output = [];
    }

    /**
     * @param array<string, mixed> $message
     * @return list<BidiOutputEvent>
     */
    public function convert(array $message): array
    {
        $events = [];
        if (is_array($message['serverContent'] ?? null)) {
            $events = $this->serverContent($message['serverContent']);
        }
        if (is_array($message['toolCall']['functionCalls'] ?? null)) {
            $uses = [];
            foreach ($message['toolCall']['functionCalls'] as $call) {
                if (is_array($call) && is_string($call['id'] ?? null) && is_string($call['name'] ?? null)) {
                    $this->toolNames[$call['id']] = $call['name'];
                    $uses[] = new ToolUseBlock($call['name'], $call['id'], $call['args'] ?? []);
                }
            }
            if ($uses !== []) {
                $events = [...$events, ...$this->startResponse(), new BidiToolUseBlocksEvent($uses)];
            }
        }
        if (is_array($message['toolCallCancellation']['ids'] ?? null)) {
            foreach ($message['toolCallCancellation']['ids'] as $id) {
                if (is_string($id)) {
                    unset($this->toolNames[$id]);
                }
            }
        }
        if (is_array($message['usageMetadata'] ?? null)) {
            $events[] = self::usage($message['usageMetadata']);
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $content
     * @return list<BidiOutputEvent>
     */
    private function serverContent(array $content): array
    {
        $events = [];
        if (($content['interrupted'] ?? false) === true) {
            $events = [new BidiBargeInEvent(), ...$this->stopResponse()];
        }
        if (is_array($content['inputTranscription'] ?? null)) {
            $events = [...$events, ...$this->inputTranscript($content['inputTranscription'])];
        }
        if (is_array($content['modelTurn']['parts'] ?? null)) {
            foreach ($content['modelTurn']['parts'] as $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (is_string($part['text'] ?? null) && $part['text'] !== '') {
                    $kind = ($part['thought'] ?? false) === true ? 'reasoning' : 'text';
                    $events = [...$events, ...$this->delta($kind, $part['text'])];
                }
                $audio = $part['inlineData'] ?? null;
                if (is_array($audio) && is_string($audio['data'] ?? null)) {
                    $mime = $audio['mimeType'] ?? '';
                    if (is_string($mime) && str_starts_with($mime, 'audio/')) {
                        $events = [...$events, ...$this->delta('audio', $audio['data'])];
                    }
                }
            }
        }
        $transcript = $content['outputTranscription']['text'] ?? null;
        if (is_string($transcript) && $transcript !== '') {
            $events = [...$events, ...$this->delta('transcript', $transcript)];
        }
        if (($content['turnComplete'] ?? false) === true) {
            $events = [...$events, ...$this->stopInputTranscript(), ...$this->stopResponse()];
        }

        return $events;
    }

    /** @return list<BidiOutputEvent> */
    private function startResponse(): array
    {
        if ($this->responseId !== null) {
            return [];
        }
        $this->responseId = bin2hex(random_bytes(12));

        return [new BidiResponseStartEvent($this->responseId)];
    }

    /**
     * @param 'text'|'audio'|'reasoning'|'transcript' $kind
     * @return list<BidiOutputEvent>
     */
    private function delta(string $kind, string $data): array
    {
        $events = $this->startResponse();
        if (!isset($this->output[$kind])) {
            $id = $this->output[$kind] = $this->responseId . ':' . $kind;
            $events[] = match ($kind) {
                'audio' => new BidiAudioStartEvent($id),
                'reasoning' => new BidiReasoningStartEvent($id),
                'transcript' => new BidiTranscriptStartEvent('assistant', $id),
                default => new BidiTextStartEvent($id),
            };
        }
        $id = $this->output[$kind];
        $events[] = match ($kind) {
            'audio' => new BidiAudioDeltaEvent($data, 'pcm', $this->outputRate, 1, $id),
            'reasoning' => new BidiReasoningDeltaEvent($data, $id),
            'transcript' => new BidiTranscriptDeltaEvent($data, 'assistant', $id),
            default => new BidiTextDeltaEvent($data, $id),
        };

        return $events;
    }

    /** @return list<BidiOutputEvent> */
    private function stopResponse(): array
    {
        $events = [];
        foreach ($this->output as $kind => $id) {
            $events[] = match ($kind) {
                'audio' => new BidiAudioStopEvent($id),
                'reasoning' => new BidiReasoningStopEvent($id),
                'transcript' => new BidiTranscriptStopEvent('assistant', $id),
                default => new BidiTextStopEvent($id),
            };
        }
        $this->output = [];
        if ($this->responseId !== null) {
            $events[] = new BidiResponseStopEvent($this->responseId);
            $this->responseId = null;
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<BidiOutputEvent>
     */
    private function inputTranscript(array $data): array
    {
        $events = [];
        $text = $data['text'] ?? null;
        if (is_string($text) && $text !== '') {
            if ($this->inputTranscriptId === null) {
                $this->inputTranscriptId = bin2hex(random_bytes(12));
                $events[] = new BidiTranscriptStartEvent('user', $this->inputTranscriptId);
            }
            $events[] = new BidiTranscriptDeltaEvent($text, 'user', $this->inputTranscriptId);
        }

        return ($data['finished'] ?? false) === true ? [...$events, ...$this->stopInputTranscript()] : $events;
    }

    /** @return list<BidiOutputEvent> */
    private function stopInputTranscript(): array
    {
        $id = $this->inputTranscriptId;
        $this->inputTranscriptId = null;

        return $id === null ? [] : [new BidiTranscriptStopEvent('user', $id)];
    }

    /** @param array<string, mixed> $data */
    private static function usage(array $data): BidiUsageEvent
    {
        $in = self::details($data['promptTokensDetails'] ?? null);
        $out = self::details($data['responseTokensDetails'] ?? ($data['candidatesTokensDetails'] ?? null));
        if (is_int($data['cachedContentTokenCount'] ?? null)) {
            $in['cache_read'] = $data['cachedContentTokenCount'];
        }
        if (is_int($data['thoughtsTokenCount'] ?? null)) {
            $out['reasoning'] = $data['thoughtsTokenCount'];
        }
        $input = $data['promptTokenCount'] ?? null;
        $output = $data['responseTokenCount'] ?? ($data['candidatesTokenCount'] ?? null);

        return new BidiUsageEvent(
            is_int($input) ? $input : 0,
            is_int($output) ? $output : 0,
            is_int($data['totalTokenCount'] ?? null) ? $data['totalTokenCount'] : 0,
            $in === [] ? null : TokenDetails::fromArray($in),
            $out === [] ? null : TokenDetails::fromArray($out),
        );
    }

    /** @return array<string, int> */
    private static function details(mixed $details): array
    {
        $counts = [];
        foreach (is_array($details) ? $details : [] as $detail) {
            if (!is_array($detail) || !is_string($detail['modality'] ?? null) || !is_int($detail['tokenCount'] ?? null)) {
                continue;
            }
            $modality = strtolower($detail['modality']);
            if (in_array($modality, ['text', 'audio', 'image', 'video'], true)) {
                $counts[$modality] = $detail['tokenCount'];
            }
        }

        return $counts;
    }
}
