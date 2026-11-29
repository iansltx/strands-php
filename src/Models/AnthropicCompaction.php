<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Exceptions\ModelException;
use Strands\Messages\Message;
use Strands\Messages\SummaryBlock;
use Strands\Support\Json;

/** @internal The checkpoint format of Anthropic on-demand compaction. */
final class AnthropicCompaction
{
    public const string BETA = 'compact-2026-09-04';

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function fromLatest(array $messages): array
    {
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            $message = $messages[$index];
            for ($position = count($message->content) - 1; $position >= 0; $position--) {
                $block = $message->content[$position];
                if ($block instanceof SummaryBlock && $block->provider === 'anthropic') {
                    return [
                        new Message($message->role, array_slice($message->content, $position), $message->metadata, $message->trackingId),
                        ...array_slice($messages, $index + 1),
                    ];
                }
            }
        }

        return $messages;
    }

    /**
     * @param iterable<array{event: ?string, data: string}> $events
     * @return array<string, mixed>
     */
    public static function assemble(iterable $events): array
    {
        $blocks = [];
        $usage = [];
        $stop = null;
        foreach ($events as $event) {
            $payload = Json::decodeObject($event['data']);
            $type = $payload['type'] ?? $event['event'];
            $index = $payload['index'] ?? null;
            if ($type === 'error') {
                $error = $payload['error'] ?? null;
                $message = is_array($error) ? ($error['message'] ?? null) : null;
                throw new ModelException(is_string($message) ? $message : 'Anthropic compaction stream failed.');
            }
            if ($type === 'message_start' && is_array($payload['message'] ?? null)) {
                $message = $payload['message'];
                $usage = is_array($message['usage'] ?? null) ? $message['usage'] : [];
                $blocks = is_array($message['content'] ?? null) ? $message['content'] : [];
            } elseif ($type === 'content_block_start' && is_int($index) && is_array($payload['content_block'] ?? null)) {
                $blocks[$index] = $payload['content_block'];
            } elseif (
                $type === 'content_block_delta' && is_int($index) && is_array($blocks[$index] ?? null)
                && ($blocks[$index]['type'] ?? null) === 'compaction' && is_array($payload['delta'] ?? null)
            ) {
                $delta = $payload['delta'];
                if (($delta['type'] ?? null) === 'compaction_delta' && array_key_exists('content', $delta)) {
                    $blocks[$index]['content'] = $delta['content'];
                }
                if (is_string($delta['signature'] ?? null)) {
                    $blocks[$index]['signature'] = $delta['signature'];
                }
            } elseif ($type === 'message_delta') {
                if (is_array($payload['usage'] ?? null)) {
                    $usage = array_replace($usage, $payload['usage']);
                }
                if (is_array($payload['delta'] ?? null)) {
                    $stop = $payload['delta']['stop_reason'] ?? $stop;
                }
            } elseif ($type === 'message_stop') {
                break;
            }
        }

        return ['content' => array_values($blocks), 'usage' => $usage, 'stop_reason' => $stop];
    }
}
