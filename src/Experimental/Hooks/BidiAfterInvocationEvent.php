<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

final class BidiAfterInvocationEvent extends BidiHookEvent
{
    public function shouldReverseCallbacks(): bool
    {
        return true;
    }
}
