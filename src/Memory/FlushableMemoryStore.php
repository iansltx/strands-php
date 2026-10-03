<?php

declare(strict_types=1);

namespace Strands\Memory;

interface FlushableMemoryStore
{
    public function flush(): void;
}
