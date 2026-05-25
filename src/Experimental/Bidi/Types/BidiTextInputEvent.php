<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiTextInputEvent extends BidiEvent implements BidiInputEvent
{
    public const TYPE = 'bidi_text_input';

    public function __construct(public string $text, public string $role = 'user')
    {
        self::assertIn($this->role, ['user', 'assistant'], 'role');
    }

    /** @return array{type: string, text: string, role: string} */
    public function toArray(): array
    {
        return ['type' => self::TYPE, 'text' => $this->text, 'role' => $this->role];
    }
}
