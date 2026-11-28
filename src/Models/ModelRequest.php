<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Messages\AudioBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\VideoBlock;
use Strands\Support\Media;

/** @internal */
final class ModelRequest
{
    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function prepare(Model $model, array $messages): array
    {
        $capabilities = null;
        foreach ($messages as $index => $message) {
            $content = [];
            foreach ($message->content as $block) {
                if ($block instanceof ReasoningBlock && $block->providerData !== null) {
                    $capabilities ??= $model->modelInfo()->capabilities;
                    $candidate = $block->forProvider($capabilities->reasoningProvider);
                    if ($candidate !== null) {
                        $content[] = $candidate;
                    }
                } elseif ($block instanceof ToolResultBlock) {
                    $items = [];
                    foreach ($block->content as $item) {
                        $items[] = self::mediaForModel($model, $item, $capabilities);
                    }
                    $content[] = $items === $block->content
                        ? $block
                        : new ToolResultBlock($block->toolUseId, $block->status, $items, $block->error);
                } else {
                    $content[] = self::mediaForModel($model, $block, $capabilities);
                }
            }
            if ($content !== $message->content) {
                if ($content === []) {
                    $content = [new TextBlock('[blank text]')];
                }
                $messages[$index] = new Message($message->role, $content, $message->metadata, $message->trackingId);
            }
        }

        return $messages;
    }

    private static function mediaForModel(
        Model $model,
        ContentBlock $block,
        ?ModelCapabilities &$capabilities,
    ): ContentBlock {
        if (
            !$block instanceof ImageBlock && !$block instanceof DocumentBlock
            && !$block instanceof AudioBlock && !$block instanceof VideoBlock
        ) {
            return $block;
        }

        $format = strtolower($block->format);
        $mime = $block instanceof AudioBlock ? "audio/$format" : Media::toMimeType($format);
        $capabilities ??= $model->modelInfo()->capabilities;
        if ($mime === null || $capabilities->acceptsMimeType($mime)) {
            return $block;
        }

        $kind = match (true) {
            $block instanceof DocumentBlock => 'document' . ($block->name === '' ? '' : ' "' . $block->name . '"'),
            $block instanceof ImageBlock => 'image',
            $block instanceof VideoBlock => 'video',
            default => 'audio',
        };

        return new TextBlock(sprintf("[%s omitted: this model can't read %s]", $kind, $mime));
    }
}
