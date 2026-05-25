<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Session\SessionType;
use Strands\Session\SnapshotScope;
use Strands\Tools\InvalidToolUseNameException;
use Strands\Tools\StructuredOutputTool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolName;
use Strands\Tools\ToolUseValidator;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class ToolAndEnumPolishCoverageTest extends TestCase
{
    public function testStructuredOutputToolHandlesInvalidInputValidationAndSuccess(): void
    {
        $tool = new StructuredOutputTool([
            "type" => "object",
            "required" => ["answer"],
            "properties" => [
                "answer" => ["type" => "integer"],
            ],
        ]);

        $invalidInput = $tool->stream(
            $this->toolContext(new ToolUseBlock("structured_output", "tool-1", "invalid")),
        );
        iterator_to_array($invalidInput, false);
        self::assertSame(
            "Error: Structured output input must be a JSON object.",
            $invalidInput->getReturn()->content[0]->text,
        );

        $invalidSchema = $tool->stream(
            $this->toolContext(new ToolUseBlock("structured_output", "tool-2", ["answer" => "bad"])),
        );
        iterator_to_array($invalidSchema, false);
        self::assertSame(
            'Error: Property "answer" must be of type integer.',
            $invalidSchema->getReturn()->content[0]->text,
        );

        $valid = $tool->stream(
            $this->toolContext(new ToolUseBlock("structured_output", "tool-3", ["answer" => 4])),
        );
        iterator_to_array($valid, false);

        self::assertSame("structured_output", $tool->name());
        self::assertStringContainsString("structured JSON", $tool->description());
        self::assertInstanceOf(JsonBlock::class, $valid->getReturn()->content[0]);
        self::assertSame(["answer" => 4], $valid->getReturn()->content[0]->json);
    }

    public function testToolNameAndToolUseValidatorCoverRemainingValidationBranches(): void
    {
        $tooLong = str_repeat("a", ToolName::MAX_LENGTH + 1);

        try {
            ToolName::assertValid($tooLong);
            self::fail("Expected too-long tool name to throw.");
        } catch (InvalidToolUseNameException $exception) {
            self::assertStringContainsString(
                "invalid tool name length",
                $exception->getMessage(),
            );
        }

        try {
            ToolUseValidator::validate([]);
            self::fail("Expected missing tool name to throw.");
        } catch (InvalidToolUseNameException $exception) {
            self::assertSame("tool name missing", $exception->getMessage());
        }

        $this->expectException(InvalidToolUseNameException::class);
        $this->expectExceptionMessage("tool name must be a string");
        ToolUseValidator::validate(["name" => 123]);
    }

    public function testTextAndJsonBlocksAndEnumsRoundTrip(): void
    {
        $text = TextBlock::fromArray(["text" => "hello"]);
        $json = JsonBlock::fromArray(["json" => ["ok" => true]]);

        self::assertSame("textBlock", $text->type());
        self::assertSame(["text" => "hello"], $text->toArray());
        self::assertSame($text->toArray(), $text->jsonSerialize());

        self::assertSame("jsonBlock", $json->type());
        self::assertSame(["json" => ["ok" => true]], $json->toArray());
        self::assertSame($json->toArray(), $json->jsonSerialize());

        self::assertSame(SessionType::Agent, SessionType::fromValue(SessionType::Agent));
        self::assertSame(
            SnapshotScope::Agent,
            SnapshotScope::fromValue(SnapshotScope::Agent),
        );
    }

    private function toolContext(ToolUseBlock $toolUse): ToolContext
    {
        return new ToolContext(
            $toolUse,
            new Agent(new AgentConfig(new ScriptedModel([Events::text("ok")]))),
            new StateStore(),
        );
    }
}
