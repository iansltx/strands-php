<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Messages\ContentBlock;

final readonly class OffloadedBlockReference
{
    public function __construct(
        public string $reference,
        public ContentBlock $block,
        public string $description,
    ) {
        if ($this->reference === '') {
            throw new \InvalidArgumentException(
                'Offloaded block reference cannot be empty.',
            );
        }

        if ($this->description === '') {
            throw new \InvalidArgumentException(
                'Offloaded block description cannot be empty.',
            );
        }
    }
}
