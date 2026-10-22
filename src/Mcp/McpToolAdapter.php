<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Generator;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\SchemaValidator;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolName;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

final readonly class McpToolAdapter implements Tool
{
    public function __construct(
        private McpClient $client,
        public McpTool $remoteTool,
        private string $localName,
    ) {
        ToolName::assertValid($localName);
    }

    public static function fromRemoteTool(
        McpClient $client,
        McpTool $remoteTool,
        ?McpClientConfig $config = null,
    ): self {
        $resolvedConfig = $config ?? new McpClientConfig();

        return new self(
            $client,
            $remoteTool,
            $resolvedConfig->localToolName($remoteTool->name),
        );
    }

    public function client(): McpClient
    {
        return $this->client;
    }

    public function name(): string
    {
        return $this->localName;
    }

    public function description(): string
    {
        return $this->remoteTool->description;
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec(
            $this->localName,
            $this->remoteTool->description,
            $this->remoteTool->inputSchema,
            $this->remoteTool->outputSchema,
            $this->remoteTool->annotations,
        );
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        /** @var iterable<int, ToolStreamEvent> $empty */
        $empty = [];
        yield from $empty;

        $input = $context->toolUse->input;
        if (!is_array($input)) {
            $input = [];
        }

        /** @var array<string, mixed> $input */
        $validationError = SchemaValidator::validate(
            $input,
            $this->remoteTool->inputSchema,
        );
        if ($validationError !== null) {
            return new ToolResultBlock(
                toolUseId: $context->toolUse->toolUseId,
                status: 'error',
                content: [new TextBlock('Error: ' . $validationError)],
            );
        }

        try {
            return $this->client
                ->callTool(
                    $this->remoteTool->name,
                    $input,
                    cancellation: $context->cancellationSignal === null
                        ? null
                        : new McpCancellationToken($context->cancellationSignal),
                )
                ->toToolResultBlock($context->toolUse->toolUseId);
        } catch (\Throwable $exception) {
            return new ToolResultBlock(
                toolUseId: $context->toolUse->toolUseId,
                status: 'error',
                content: [new TextBlock('Error: ' . $exception->getMessage())],
                error: $exception,
            );
        }
    }
}
