<?php

declare(strict_types=1);

namespace Strands\Handlers;

final class NullCallbackHandler implements CallbackHandler
{
    public function __invoke(object $event): void
    {
    }
}
