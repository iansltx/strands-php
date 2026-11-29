<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

use Strands\Messages\ToolUseBlock;

final readonly class BidiToolUseBlocksEvent extends BidiEvent
{
    public const string TYPE = 'bidi_tool_use_blocks';

    /** @param list<ToolUseBlock> $toolUses */
    public function __construct(public array $toolUses)
    {
        if (!array_is_list($toolUses)) {
            throw new \InvalidArgumentException('tool_uses must be an ordered list.');
        }
        foreach ($toolUses as $toolUse) {
            if (!$toolUse instanceof ToolUseBlock) {
                throw new \InvalidArgumentException('tool_uses must contain ToolUseBlock values.');
            }
        }
    }

    public function type(): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'tool_uses' => array_map(static fn(ToolUseBlock $use): array => $use->toArray()['toolUse'], $this->toolUses),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        $uses = $data['tool_uses'] ?? null;
        if (!is_array($uses) || !array_is_list($uses)) {
            throw new \InvalidArgumentException('tool_uses must be a list.');
        }
        $blocks = [];
        foreach ($uses as $use) {
            $use = Wire::map(['use' => $use], 'use');
            $blocks[] = new ToolUseBlock(
                Wire::string($use, 'name'),
                Wire::string($use, 'toolUseId'),
                $use['input'] ?? [],
                isset($use['reasoningSignature']) ? Wire::string($use, 'reasoningSignature') : null,
            );
        }
        return new self($blocks);
    }
}
