<?php

declare(strict_types=1);

namespace Strands\Mcp;

interface McpClosableTransport
{
    public function close(): void;
}
