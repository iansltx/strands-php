<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures\Hooks;

use Strands\Hooks\HookProvider;
use Strands\Hooks\HookRegistry;

final class RegistryTestHookProvider implements HookProvider
{
    /** @param list<string> $calls */
    public function __construct(private array &$calls)
    {
    }

    public function registerHooks(HookRegistry $registry): void
    {
        $registry->add(RegistryBeforeEvent::class, function (): void {
            $this->calls[] = "provider";
        });
    }
}
