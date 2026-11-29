<?php

declare(strict_types=1);

namespace Strands\Messages;

final class ContentBlockFactory
{
    private const array KEYS = [
        'text', 'json', 'injected', 'summary', 'toolUse', 'toolResult', 'toolReference', 'reasoningContent',
        'reasoning', 'cachePoint', 'guardContent', 'image', 'audio', 'video', 'document', 'citationsContent', 'citations',
    ];

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): ContentBlock
    {
        return self::hydrate($data, null);
    }

    /** @param array<string, mixed> $data */
    public static function fromSavedArray(array $data, bool $warn = true): ContentBlock
    {
        return self::hydrate($data, $warn);
    }

    /**
     * @internal
     * @param array<array-key, mixed> $data
     */
    public static function recognizes(array $data): bool
    {
        return array_intersect(self::KEYS, array_keys($data)) !== [];
    }

    /** @param array<string, mixed> $data */
    private static function hydrate(array $data, ?bool $warn): ContentBlock
    {
        if (array_key_exists("text", $data)) {
            $offloaded = $data['offloaded'] ?? null;
            if (is_array($offloaded) && in_array($offloaded['method'] ?? null, ['drop', 'truncate', 'summarize'], true)) {
                $ref = $offloaded['ref'] ?? null;
                $tokens = $offloaded['tokens'] ?? null;
                return new OffloadedBlock(
                    (string) $data['text'],
                    $offloaded['method'],
                    is_string($ref) ? $ref : null,
                    is_int($tokens) ? $tokens : null,
                );
            }
            return new TextBlock((string) $data["text"]);
        }

        if (array_key_exists("json", $data)) {
            return new JsonBlock($data["json"]);
        }

        if (array_key_exists("injected", $data)) {
            $block = $data["injected"];
            if (!is_array($block) || !is_string($block['text'] ?? null) || !is_string($block['source'] ?? null)) {
                throw new \InvalidArgumentException('Injected content requires string text and source.');
            }

            return new InjectedBlock($block['text'], $block['source']);
        }

        if (array_key_exists('summary', $data)) {
            $block = $data['summary'];
            if (
                !is_array($block) || !is_string($block['text'] ?? null)
                || (isset($block['provider']) && !is_string($block['provider']))
                || (isset($block['signature']) && !is_string($block['signature']))
            ) {
                throw new \InvalidArgumentException('A summary requires text and may carry a string provider and signature.');
            }
            return new SummaryBlock($block['text'], $block['provider'] ?? null, $block['signature'] ?? null);
        }

        if (array_key_exists("toolUse", $data)) {
            /** @var array{toolUse: array<string, mixed>} $data */
            return ToolUseBlock::fromArray($data);
        }

        if (array_key_exists("toolResult", $data)) {
            /** @var array{toolResult: array<string, mixed>} $data */
            return $warn === null ? ToolResultBlock::fromArray($data) : ToolResultBlock::fromSavedArray($data, $warn);
        }

        if (array_key_exists('toolReference', $data)) {
            $reference = $data['toolReference'];
            if (!is_array($reference) || !is_string($reference['name'] ?? null)) {
                throw new \InvalidArgumentException('A tool reference requires a tool name.');
            }
            return new ToolReferenceBlock($reference['name']);
        }

        if (
            array_key_exists("reasoningContent", $data) ||
            array_key_exists("reasoning", $data)
        ) {
            /** @var array<string, array<string, mixed>> $data */
            return ReasoningBlock::fromArray($data);
        }

        if (array_key_exists("cachePoint", $data)) {
            /** @var array{cachePoint: array<string, mixed>} $data */
            return CachePointBlock::fromArray($data);
        }

        if (array_key_exists("guardContent", $data)) {
            /** @var array{guardContent: array<string, mixed>} $data */
            return GuardContentBlock::fromArray($data);
        }

        if (array_key_exists("image", $data)) {
            /** @var array{image: array{format: string, source: array<string, mixed>}} $data */
            return ImageBlock::fromArray($data);
        }

        if (array_key_exists("audio", $data)) {
            /** @var array{audio: array{format: string, source: array<string, mixed>}} $data */
            return AudioBlock::fromArray($data);
        }

        if (array_key_exists("video", $data)) {
            /** @var array{video: array{format: string, source: array<string, mixed>}} $data */
            return VideoBlock::fromArray($data);
        }

        if (array_key_exists("document", $data)) {
            /** @var array{document: array<string, mixed>} $data */
            return DocumentBlock::fromArray($data);
        }

        if (
            array_key_exists("citationsContent", $data) ||
            array_key_exists("citations", $data)
        ) {
            /** @var array<string, array<string, mixed>> $data */
            return CitationsBlock::fromArray($data);
        }

        if ($warn === null) {
            throw new \InvalidArgumentException('Unknown content block data.');
        }
        if ($warn) {
            error_log('Saved content block kept in history and omitted from model requests. Block keys: ' . implode(', ', array_keys($data)));
        }

        return new UnknownBlock($data);
    }
}
