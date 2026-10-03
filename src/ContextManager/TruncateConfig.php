<?php

declare(strict_types=1);

namespace Strands\ContextManager;

/**
 * Configuration for the truncate method.
 *
 * previewTokens: number of tokens to keep as preview text. Defaults to 1,000.
 * preview: which portion of the text to keep as preview. Defaults to head_tail.
 */
final readonly class TruncateConfig
{
    public function __construct(
        public int $previewTokens = 1000,
        public TruncatePreview $preview = TruncatePreview::HeadTail,
    ) {
    }
}
