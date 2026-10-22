<?php

declare(strict_types=1);

namespace Strands\Sandbox;

final readonly class OutputFile
{
    /** @param string $content Raw file bytes, not base64. */
    public function __construct(
        public string $name,
        public string $content,
        public string $mimeType = 'application/octet-stream',
    ) {
    }
}
