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
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Bidi\Types\BidiTranscriptDeltaEvent;
use Strands\Bidi\Types\BidiTranscriptStartEvent;
use Strands\Bidi\Types\BidiTranscriptStopEvent;
use Strands\Bidi\Types\BidiUsageEvent;
use Strands\Bidi\Types\TokenDetails;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;

/** @internal Tracks the boundaries of Nova's audio and transcript content. */
final class NovaSonicEvents
{
    private ?string $responseId = null;
    private ?string $audioId = null;
    /** @var array{id: string, role: 'user'|'assistant', tail: string}|null */
    private ?array $transcript = null;
    /** @var array<string, true> */
    private array $finalText = [];
    private bool $toolTurn = false;

    public function __construct(private readonly int $sampleRate)
    {
    }

    /**
     * @param array<string, mixed> $wire
     * @return list<BidiOutputEvent>
     */
    public function convert(array $wire): array
    {
        $event = $wire['event'] ?? null;
        if (!is_array($event)) {
            return [];
        }
        foreach ($event as $name => $data) {
            if (!is_array($data)) {
                continue;
            }

            return match ($name) {
                'contentStart' => $this->startContent($data),
                'textOutput' => $this->text($data),
                'audioOutput' => $this->audio($data),
                'toolUse' => $this->tool($data),
                'contentEnd' => $this->endContent($data),
                'completionEnd' => !$this->toolTurn && $this->audioId === null ? $this->finish() : [],
                'usageEvent' => [$this->usage($data)],
                default => [],
            };
        }

        return [];
    }

    /** @return list<BidiOutputEvent> */
    public function finish(): array
    {
        $events = [];
        if ($this->audioId !== null) {
            $events[] = new BidiAudioStopEvent($this->audioId);
            $this->audioId = null;
        }
        array_push($events, ...$this->closeTranscript());
        if ($this->responseId !== null) {
            $events[] = new BidiResponseStopEvent($this->responseId);
            $this->responseId = null;
        }
        $this->toolTurn = false;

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
    private function closeTranscript(): array
    {
        if ($this->transcript === null) {
            return [];
        }
        $event = new BidiTranscriptStopEvent($this->transcript['role'], $this->transcript['id']);
        $this->transcript = null;

        return [$event];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<BidiOutputEvent>
     */
    private function startContent(array $data): array
    {
        $id = $data['contentId'] ?? null;
        $type = $data['type'] ?? null;
        $role = strtolower(trim(is_string($data['role'] ?? null) ? $data['role'] : ''));
        if (!is_string($id) || !in_array($role, ['user', 'assistant', 'tool'], true)) {
            return [];
        }
        $fields = $data['additionalModelFields'] ?? null;
        $extra = is_string($fields) ? json_decode($fields, true) : $fields;
        if ($role === 'assistant' && $type === 'TEXT' && ($extra['generationStage'] ?? null) === 'FINAL') {
            $this->finalText[$id] = true;
            return [];
        }
        $events = $this->startResponse();
        if ($this->transcript !== null && $this->transcript['role'] === 'user' && $role !== 'user') {
            array_push($events, ...$this->closeTranscript());
        }
        if ($role === 'assistant') {
            $this->toolTurn = false;
        }
        if (($role === 'user' || $role === 'assistant') && $type === 'TEXT' && $this->transcript === null) {
            $this->transcript = ['id' => $id, 'role' => $role, 'tail' => ''];
            $events[] = new BidiTranscriptStartEvent($role, $id);
        } elseif ($role === 'assistant' && $type === 'AUDIO' && $this->audioId === null) {
            $this->audioId = $id;
            $events[] = new BidiAudioStartEvent($id);
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<BidiOutputEvent>
     */
    private function text(array $data): array
    {
        $chunk = $data['content'] ?? null;
        $id = $data['contentId'] ?? null;
        if (!is_string($chunk) || $chunk === '' || $this->transcript === null || (is_string($id) && isset($this->finalText[$id]))) {
            return [];
        }
        $tail = $this->transcript['tail'];
        if ($tail !== '' && preg_match('/\s$/uD', $tail) === 0 && preg_match('/^\s/u', $chunk) === 0) {
            $chunk = ' ' . $chunk;
        }
        preg_match('/.$/usD', $chunk, $matches);
        $this->transcript['tail'] = $matches[0] ?? '';

        return [new BidiTranscriptDeltaEvent($chunk, $this->transcript['role'], $this->transcript['id'])];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<BidiOutputEvent>
     */
    private function audio(array $data): array
    {
        $chunk = $data['content'] ?? null;
        if ($this->audioId === null || !is_string($chunk)) {
            return [];
        }

        return [new BidiAudioDeltaEvent($chunk, 'pcm', $this->sampleRate, 1, $this->audioId)];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<BidiOutputEvent>
     */
    private function tool(array $data): array
    {
        $id = $data['toolUseId'] ?? null;
        $name = $data['toolName'] ?? null;
        $input = $data['content'] ?? null;
        if (!is_string($id) || !is_string($name) || !is_string($input)) {
            return [];
        }
        $this->toolTurn = true;

        return [...$this->startResponse(), new BidiToolUseBlocksEvent([new ToolUseBlock($name, $id, Json::decodeObject($input))])];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<BidiOutputEvent>
     */
    private function endContent(array $data): array
    {
        $id = $data['contentId'] ?? null;
        if (is_string($id) && isset($this->finalText[$id])) {
            unset($this->finalText[$id]);
            return [];
        }
        $reason = $data['stopReason'] ?? null;
        if ($reason === 'INTERRUPTED') {
            return [new BidiBargeInEvent(), ...$this->finish()];
        }
        if (($data['type'] ?? null) === 'AUDIO' && $reason === 'END_TURN') {
            return $this->finish();
        }

        return [];
    }

    /** @param array<string, mixed> $data */
    private function usage(array $data): BidiUsageEvent
    {
        $delta = $data['details']['delta'] ?? [];
        $in = $delta['input'] ?? [];
        $out = $delta['output'] ?? [];
        $input = new TokenDetails(self::tokens($in['textTokens'] ?? null), self::tokens($in['speechTokens'] ?? null));
        $output = new TokenDetails(self::tokens($out['textTokens'] ?? null), self::tokens($out['speechTokens'] ?? null));
        $inputTotal = ($input->text ?? 0) + ($input->audio ?? 0);
        $outputTotal = ($output->text ?? 0) + ($output->audio ?? 0);

        return new BidiUsageEvent($inputTotal, $outputTotal, $inputTotal + $outputTotal, $input, $output);
    }

    private static function tokens(mixed $count): int
    {
        return is_int($count) ? max(0, $count) : 0;
    }
}
