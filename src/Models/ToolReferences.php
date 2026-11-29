<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolReferenceBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

/** @internal Projects deferred tool schemas and references at the model boundary. */
final class ToolReferences
{
    public const string LOADER = 'load_tools';

    public static function holdsReference(ToolResultBlock $result): bool
    {
        return array_any($result->content, static fn (ContentBlock $block): bool => $block instanceof ToolReferenceBlock);
    }

    /**
     * @param list<Message> $messages
     * @param list<ToolSpec> $toolSpecs
     * @param list<string> $nativeTools
     * @return list<Message>
     */
    public static function render(array $messages, array $toolSpecs, array $nativeTools = [], bool $forCounting = false): array
    {
        $specs = $native = null;
        foreach ($messages as $index => $message) {
            $content = $message->content;
            foreach ($content as $position => $block) {
                if (!$block instanceof ToolResultBlock || !self::holdsReference($block)) {
                    continue;
                }
                $specs ??= array_column($toolSpecs, null, 'name');
                $native ??= array_fill_keys($nativeTools, true);
                // Claude accepts a result consisting solely of references to tools deferred on this request.
                $allNative = array_all(
                    $block->content,
                    static fn (ContentBlock $item): bool => $item instanceof ToolReferenceBlock && isset($native[$item->name], $specs[$item->name]),
                );
                if ($allNative) {
                    continue;
                }
                $items = array_map(static function (ContentBlock $item) use ($specs, $forCounting): ContentBlock {
                    if (!$item instanceof ToolReferenceBlock) {
                        return $item;
                    }
                    $spec = $specs[$item->name] ?? null;
                    if ($spec === null) {
                        return new TextBlock("Loaded tool {$item->name}, which this request doesn't include.");
                    }

                    return $forCounting ? new JsonBlock($spec->inputSchema)
                        : new TextBlock($item->name . ' parameters: ' . Json::encode($spec->inputSchema));
                }, $block->content);
                $content[$position] = new ToolResultBlock($block->toolUseId, $block->status, $items, $block->error);
            }
            if ($content !== $message->content) {
                $messages[$index] = new Message($message->role, $content, $message->metadata, $message->trackingId);
            }
        }

        return $messages;
    }

    public static function unopenedSpecs(StreamOptions $options, bool $hint): StreamOptions
    {
        $deferred = array_fill_keys($options->deferredTools, true);
        $message = $hint ? "\nCall " . self::LOADER . ' with this name for its parameters first.' : '';
        $specs = array_map(
            static fn (ToolSpec $spec): ToolSpec => isset($deferred[$spec->name])
                ? new ToolSpec($spec->name, $spec->description . $message)
                : $spec,
            $options->toolSpecs,
        );

        return $options->withTools($specs, $options->toolChoice);
    }
}
