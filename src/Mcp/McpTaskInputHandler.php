<?php

declare(strict_types=1);

namespace Strands\Mcp;

interface McpTaskInputHandler
{
    public function handle(McpTaskInputRequest $request, string $key): McpTaskInputResponse;
}
