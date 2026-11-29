<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

use Strands\Messages\ContentBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;

/** Ordered complete input blocks. Send-time policy belongs to the model, not this value. */
final readonly class BidiMessage implements \JsonSerializable
{
    /** @param list<TextBlock|ImageBlock|ToolResultBlock> $content */
    public function __construct(public array $content)
    {
        if (!array_is_list($content)) {
            throw new \InvalidArgumentException('content must be an ordered list.');
        }
        foreach ($content as $block) {
            if (!$block instanceof TextBlock && !$block instanceof ImageBlock && !$block instanceof ToolResultBlock) {
                throw new \InvalidArgumentException('Bidi content must be text, image, or tool result.');
            }
        }
    }

    /** @return array{content: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return ['content' => array_map(static fn(ContentBlock $block): array => $block->toArray(), $this->content)];
    }

    /** @return array{content: list<array<string, mixed>>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $content = $data['content'] ?? null;
        if (!is_array($content) || !array_is_list($content)) {
            throw new \InvalidArgumentException('content must be a list.');
        }
        $blocks = [];
        foreach ($content as $block) {
            $block = ContentBlockFactory::fromArray(Wire::map(['block' => $block], 'block'));
            if (!$block instanceof TextBlock && !$block instanceof ImageBlock && !$block instanceof ToolResultBlock) {
                throw new \InvalidArgumentException('Unsupported Bidi input block.');
            }
            $blocks[] = $block;
        }
        return new self($blocks);
    }

    public static function fromMessage(Message $message): self
    {
        return self::fromArray(['content' => $message->toArray()['content']]);
    }
}
