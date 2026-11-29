<?php

declare(strict_types=1);

namespace Strands\ContextManager;

/**
 * Full configuration for a ContextManager instance.
 */
final readonly class ContextManagerConfig
{
    /**
     * @param list<ContextStrategy|string>|null $strategies Ordered pipeline of
     *   context reduction strategies. Entries may be strategy instances or
     *   preset name strings.
     * @param ArchiveConfig|bool|null $stash Deprecated name for archive.
     */
    public function __construct(
        public ?array $strategies = null,
        public ArchiveConfig|bool|null $stash = null,
        public ArchiveConfig|bool|null $archive = null,
    ) {
    }
}
