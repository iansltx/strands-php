<?php

declare(strict_types=1);

namespace Strands\Memory;

interface MemoryStoreLifecycle
{
    public function initialize(): void;
}
