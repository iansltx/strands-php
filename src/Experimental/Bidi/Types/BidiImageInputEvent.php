<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiImageInputEvent extends BidiEvent implements BidiInputEvent
{
    public const TYPE = 'bidi_image_input';

    public function __construct(public string $image, public string $mimeType)
    {
        if ($this->mimeType === '') {
            throw new \InvalidArgumentException('mime_type cannot be empty.');
        }
    }

    /** @return array{type: string, image: string, mime_type: string} */
    public function toArray(): array
    {
        return ['type' => self::TYPE, 'image' => $this->image, 'mime_type' => $this->mimeType];
    }
}
