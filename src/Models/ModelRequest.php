<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Messages\AudioBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\UnknownBlock;
use Strands\Messages\VideoBlock;
use Strands\Support\Media;

/** @internal */
final class ModelRequest
{
    /** @param list<Message> $messages */
    public static function countTokens(Model $model, array $messages, StreamOptions $options): int
    {
        $messages = ToolReferences::render($messages, $options->toolSpecs, forCounting: true);
        if ($options->deferredTools !== []) {
            $options = ToolReferences::unopenedSpecs($options, $model->modelInfo()->capabilities->deferredToolLoading === 'stubs');
        }

        return $model->countTokens(self::prepare($model, $messages), $options);
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function prepare(Model $model, array $messages, int &$dynamicTrailingBlocks = 0): array
    {
        $messages = self::withoutUnknownContent($messages, $dynamicTrailingBlocks);
        $capabilities = null;
        $latestUser = null;
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            if ($messages[$index]->role === Role::User) {
                $latestUser = $index;
                break;
            }
        }
        foreach ($messages as $index => $message) {
            $content = [];
            foreach ($message->content as $position => $block) {
                if ($block instanceof InjectedBlock) {
                    $capabilities ??= $model->modelInfo()->capabilities;
                    if ($capabilities->temporaryMessages === true) {
                        $content[] = $block;
                    } elseif ($index === $latestUser) {
                        $dynamicTrailingBlocks = max($dynamicTrailingBlocks, count($message->content) - $position);
                        $separator = $content !== [] && !str_starts_with($block->text, "\n") ? "\n\n" : '';
                        $content[] = new TextBlock($separator . $block->text);
                    }
                } elseif ($block instanceof ReasoningBlock && $block->providerData !== null) {
                    $capabilities ??= $model->modelInfo()->capabilities;
                    $candidate = $block->forProvider($capabilities->reasoningProvider);
                    if ($candidate !== null) {
                        $content[] = $candidate;
                    }
                } elseif ($block instanceof SummaryBlock) {
                    $capabilities ??= $model->modelInfo()->capabilities;
                    $content[] = $block->provider !== null && $block->provider === $model->providerName() && $capabilities->serverSideSummary === true
                        ? $block : new TextBlock($block->text);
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

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function withoutUnknownContent(array $messages, int &$dynamicTrailingBlocks = 0): array
    {
        if ($dynamicTrailingBlocks > 0) {
            foreach (array_reverse($messages) as $message) {
                if ($message->role === Role::User) {
                    $tail = array_slice($message->content, -$dynamicTrailingBlocks);
                    $dynamicTrailingBlocks -= count(array_filter($tail, static fn (ContentBlock $block): bool => $block instanceof UnknownBlock));
                    break;
                }
            }
        }
        foreach ($messages as $index => $message) {
            $content = self::withoutUnknownBlocks($message->content);
            if ($content !== $message->content) {
                $messages[$index] = new Message($message->role, $content, $message->metadata, $message->trackingId);
            }
        }

        return $messages;
    }

    /**
     * @param list<ContentBlock> $blocks
     * @return list<ContentBlock>
     */
    private static function withoutUnknownBlocks(array $blocks): array
    {
        $content = [];
        foreach ($blocks as $block) {
            if ($block instanceof UnknownBlock) {
                continue;
            }
            if ($block instanceof ToolResultBlock) {
                $items = self::withoutUnknownBlocks($block->content);
                if ($items !== $block->content) {
                    $block = new ToolResultBlock($block->toolUseId, $block->status, $items, $block->error);
                }
            }
            $content[] = $block;
        }

        return $content === [] && $blocks !== [] ? [new TextBlock('[unsupported content omitted]')] : $content;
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
