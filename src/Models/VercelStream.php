<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Exceptions\ContextWindowOverflowError;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelNetworkError;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Support\Json;

/** @internal Serializes concurrent V3 content parts into the SDK's single open content block. */
final class VercelStream
{
    /** @var array<string, array{start: array<string, mixed>|null, deltas: list<array<string, mixed>>, opened: bool, ended: bool}> */
    private array $blocks = [];

    /** @var array<string, bool> Whether each incremental tool is run by the client. */
    private array $incrementalTools = [];
    private bool $clientToolCompleted = false;
    private bool $providerTool = false;

    /**
     * @param array<string, mixed> $part
     * @return iterable<ModelStreamEvent>
     */
    public function accept(array $part): iterable
    {
        $type = self::string($part['type'] ?? null);
        $id = self::string($part['id'] ?? null);
        switch ($type) {
            case 'stream-start':
                yield new ModelMessageStartEvent(Role::Assistant);
                return;
            case 'text-start':
                $this->open('text:' . $id, null);
                break;
            case 'reasoning-start':
                $this->open('reasoning:' . $id, null);
                break;
            case 'text-delta':
                $this->append('text:' . $id, ['type' => 'textDelta', 'text' => self::string($part['delta'] ?? null)]);
                break;
            case 'reasoning-delta':
                $this->append('reasoning:' . $id, ['type' => 'reasoningContentDelta', 'text' => self::string($part['delta'] ?? null)]);
                break;
            case 'text-end':
                $this->end('text:' . $id);
                break;
            case 'reasoning-end':
                $this->end('reasoning:' . $id);
                break;
            case 'tool-input-start':
                $clientTool = ($part['providerExecuted'] ?? false) !== true;
                $this->incrementalTools[$id] = $clientTool;
                if ($clientTool) {
                    $this->openTool($id, self::string($part['toolName'] ?? null));
                } else {
                    $this->providerTool = true;
                }
                break;
            case 'tool-input-delta':
                $this->append('tool:' . $id, ['type' => 'toolUseInputDelta', 'input' => self::string($part['delta'] ?? null)]);
                break;
            case 'tool-input-end':
                $this->end('tool:' . $id);
                $this->clientToolCompleted = $this->clientToolCompleted || ($this->incrementalTools[$id] ?? false);
                break;
            case 'tool-call':
                $id = self::string($part['toolCallId'] ?? null);
                if (isset($this->incrementalTools[$id])) {
                    return;
                }
                if (($part['providerExecuted'] ?? false) === true) {
                    $this->providerTool = true;
                    return;
                }
                $this->openTool($id, self::string($part['toolName'] ?? null));
                $input = $part['input'] ?? new \stdClass();
                $this->append('tool:' . $id, ['type' => 'toolUseInputDelta', 'input' => is_string($input) ? $input : Json::encode($input)]);
                $this->end('tool:' . $id);
                $this->clientToolCompleted = true;
                break;
            case 'finish':
                $finish = $part['finishReason'] ?? null;
                $stop = $this->stopReason(is_array($finish) ? $finish : []);
                yield from $this->drain(finishing: true);
                yield new ModelMetadataEvent(self::usage($part['usage'] ?? null));
                yield new ModelMessageStopEvent($stop);
                return;
            case 'error':
                $error = $part['error'] ?? null;
                $detail = is_array($error) ? ($error['message'] ?? null) : null;
                throw new ModelException('Language model stream error: ' . (is_string($detail) ? $detail : Json::stringify($error)));
            default:
                return;
        }

        yield from $this->drain();
    }

    /** @param array<string, mixed>|null $start */
    private function open(string $key, ?array $start): void
    {
        $this->blocks[$key] ??= ['start' => $start, 'deltas' => [], 'opened' => false, 'ended' => false];
    }

    private function openTool(string $id, string $name): void
    {
        $this->open('tool:' . $id, ['type' => 'toolUseStart', 'name' => $name, 'toolUseId' => $id]);
    }

    /** @param array<string, mixed> $delta */
    private function append(string $key, array $delta): void
    {
        if (isset($this->blocks[$key])) {
            $this->blocks[$key]['deltas'][] = $delta;
        }
    }

    private function end(string $key): void
    {
        if (isset($this->blocks[$key])) {
            $this->blocks[$key]['ended'] = true;
        }
    }

    /** @return iterable<ModelStreamEvent> */
    private function drain(bool $finishing = false): iterable
    {
        foreach ($this->blocks as $key => $block) {
            if ($finishing && !$block['ended']) {
                unset($this->blocks[$key]);
                continue;
            }
            if (!$block['opened']) {
                $this->blocks[$key]['opened'] = true;
                yield new ModelContentBlockStartEvent($block['start']);
            }
            $this->blocks[$key]['deltas'] = [];
            foreach ($block['deltas'] as $delta) {
                yield new ModelContentBlockDeltaEvent($delta);
            }
            if (!$block['ended']) {
                return;
            }
            unset($this->blocks[$key]);
            yield new ModelContentBlockStopEvent();
        }
    }

    /** @param array<array-key, mixed> $finish */
    private function stopReason(array $finish): StopReason
    {
        return match ($finish['unified'] ?? null) {
            'length' => StopReason::MaxTokens,
            'content-filter' => StopReason::ContentFiltered,
            'tool-calls' => !$this->clientToolCompleted && $this->providerTool ? StopReason::EndTurn : StopReason::ToolUse,
            'error' => throw new ModelException('Model finished with error: ' . self::string($finish['raw'] ?? null)),
            default => $this->clientToolCompleted ? StopReason::ToolUse : StopReason::EndTurn,
        };
    }

    private static function usage(mixed $usage): Usage
    {
        $input = is_array($usage) ? ($usage['inputTokens'] ?? []) : [];
        $output = is_array($usage) ? ($usage['outputTokens'] ?? []) : [];
        $inputTotal = is_array($input) && is_int($input['total'] ?? null) ? $input['total'] : 0;
        $outputTotal = is_array($output) && is_int($output['total'] ?? null) ? $output['total'] : 0;
        $cacheRead = is_array($input) && is_int($input['cacheRead'] ?? null) ? $input['cacheRead'] : null;
        $cacheWrite = is_array($input) && is_int($input['cacheWrite'] ?? null) ? $input['cacheWrite'] : null;

        return new Usage($inputTotal, $outputTotal, $cacheRead, $cacheWrite, $inputTotal + $outputTotal);
    }

    /** @param array<string, mixed> $error */
    public static function failure(array $error, ?\Throwable $previous = null): ModelException
    {
        $message = self::string($error['message'] ?? null);
        $status = $error['statusCode'] ?? null;
        if ($status === 429) {
            return new ModelThrottledError($message, 429, $previous);
        }
        $text = strtolower($message . ' ' . self::string($error['responseBody'] ?? null));
        $overflow = preg_match('/too many tokens|context length|context_length_exceeded|max_tokens exceeded|too many total text bytes|input is too long for requested model|prompt is too long|input too long/', $text) === 1;
        if ($overflow) {
            return new ContextWindowOverflowError($message, 0, $previous);
        }
        $label = 'Language model stream error: ' . $message;
        $network = ($error['networkError'] ?? false) === true || ($status === null && ($error['isRetryable'] ?? false) === true);

        return $network ? new ModelNetworkError($label, 0, $previous) : new ModelException($label, 0, $previous);
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
