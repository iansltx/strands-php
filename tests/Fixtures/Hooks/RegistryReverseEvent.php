<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures\Hooks;

use Strands\Hooks\HookEvent;

final class RegistryReverseEvent extends HookEvent
{
    public function shouldReverseCallbacks(): bool
    {
        return true;
    }
}
