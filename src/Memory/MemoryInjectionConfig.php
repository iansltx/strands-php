<?php

declare(strict_types=1);

namespace Strands\Memory;

use Strands\Injection\InjectionContext;
use Strands\Injection\InjectionTrigger;

final readonly class MemoryInjectionConfig
{
    /** @var \Closure(InjectionContext): (string|null)|null */
    public ?\Closure $query;

    /** @var \Closure(list<MemoryEntry>): string|null */
    public ?\Closure $format;

    /** @var \Closure(InjectionContext): bool|InjectionTrigger */
    public \Closure|InjectionTrigger $trigger;

    /**
     * @param callable(InjectionContext): (string|null)|null $query
     * @param callable(list<MemoryEntry>): string|null $format
     * @param callable(InjectionContext): bool|InjectionTrigger $trigger
     */
    public function __construct(
        public int $maxEntries = 5,
        ?callable $query = null,
        ?callable $format = null,
        callable|InjectionTrigger $trigger = InjectionTrigger::UserTurn,
    ) {
        if ($maxEntries < 1) {
            throw new \InvalidArgumentException('Memory injection entry limit must be positive.');
        }
        $this->query = $query === null ? null : \Closure::fromCallable($query);
        $this->format = $format === null ? null : \Closure::fromCallable($format);
        $this->trigger = $trigger instanceof InjectionTrigger ? $trigger : \Closure::fromCallable($trigger);
    }
}
