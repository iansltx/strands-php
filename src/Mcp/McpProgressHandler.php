<?php

declare(strict_types=1);

namespace Strands\Mcp;

interface McpProgressHandler
{
    public function handle(McpProgress $progress): void;
}
