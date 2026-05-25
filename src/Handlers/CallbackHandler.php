<?php

declare(strict_types=1);

namespace Strands\Handlers;

interface CallbackHandler
{
    public function __invoke(object $event): void;
}
