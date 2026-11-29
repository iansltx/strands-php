<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Messages\AudioBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\VideoBlock;

/** @internal Collects notices within one formatted provider request. */
final class SkippedProviderContent
{
    /** @var array<string, int> */
    private array $counts = [];

    public static function hasLocation(ContentBlock $block): bool
    {
        return ($block instanceof ImageBlock || $block instanceof DocumentBlock || $block instanceof AudioBlock
            || $block instanceof VideoBlock) && isset($block->source['location']);
    }

    public function add(string $description): void
    {
        $this->counts[$description] = ($this->counts[$description] ?? 0) + 1;
    }

    public function log(string $provider): void
    {
        foreach ($this->counts as $description => $count) {
            error_log(sprintf('count=<%d> | %s skipped %s.', $count, $provider, $description));
        }
    }
}
