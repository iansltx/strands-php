<?php

declare(strict_types=1);

namespace Strands\Mcp;

interface McpElicitationHandler
{
    public function handle(McpElicitationRequest $request): McpElicitationResult;
}
