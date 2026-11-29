<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

final readonly class ConsoleIOConfig
{
    public function __construct(
        public string $placeholder = '',
        public bool $showText = true,
        public bool $showReasoning = true,
        public bool $showTranscript = true,
        public bool $showTools = true,
    ) {
    }
}
