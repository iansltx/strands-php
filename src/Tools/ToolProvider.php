<?php

declare(strict_types=1);

namespace Strands\Tools;

interface ToolProvider
{
    /** @return iterable<mixed> */
    public function tools(): iterable;
}
