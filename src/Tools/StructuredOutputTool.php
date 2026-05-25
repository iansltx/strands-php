<?php

declare(strict_types=1);

namespace Strands\Tools;

use Generator;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;

final readonly class StructuredOutputTool implements Tool
{
    public const NAME = "structured_output";

    /** @param array<string, mixed> $schema */
    public function __construct(private array $schema)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return "Return structured JSON that matches the output schema.";
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec(self::NAME, $this->description(), $this->schema);
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        yield from [];

        $input = $context->toolUse->input;
        if (!is_array($input)) {
            return new ToolResultBlock(
                toolUseId: $context->toolUse->toolUseId,
                status: "error",
                content: [
                    new TextBlock(
                        "Error: Structured output input must be a JSON object.",
                    ),
                ],
            );
        }

        /** @var array<string, mixed> $input */
        $validationError = SchemaValidator::validate($input, $this->schema);
        if ($validationError !== null) {
            return new ToolResultBlock(
                toolUseId: $context->toolUse->toolUseId,
                status: "error",
                content: [new TextBlock("Error: " . $validationError)],
            );
        }

        return new ToolResultBlock(
            toolUseId: $context->toolUse->toolUseId,
            status: "success",
            content: [new JsonBlock($input)],
        );
    }
}
