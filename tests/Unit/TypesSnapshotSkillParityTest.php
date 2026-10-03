<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\Messages\Message;
use Strands\Types\PaginatedList;
use Strands\Types\SnapshotException;
use Strands\VendedPlugins\Skill;

final class TypesSnapshotSkillParityTest extends TestCase
{
    public function testPaginatedListBehavesLikeAListWithToken(): void
    {
        /** @var PaginatedList<string> $list */
        $list = new PaginatedList(["alpha", "beta"], "next-page");

        self::assertSame("next-page", $list->paginationToken);
        self::assertSame("next-page", $list->pagination_token);
        self::assertSame("next-page", $list->token());
        self::assertSame("next-page", $list->paginationToken());
        self::assertCount(2, $list);
        self::assertSame(["alpha", "beta"], $list->all());
        self::assertSame("alpha", $list[0]);
        self::assertSame(["alpha", "beta"], iterator_to_array($list));
        self::assertSame('["alpha","beta"]', json_encode($list));

        $list[] = "gamma";
        unset($list[1]);

        self::assertSame(["alpha", "gamma"], $list->toArray());
    }

    public function testSnapshotResolvesSelectiveVersionedSessionData(): void
    {
        $snapshot = new Snapshot(
            messages: [Message::user("hello")],
            appState: ["answer" => 42],
            modelState: ["response_id" => "resp_1"],
            systemPrompt: "Be helpful.",
            conversationManagerClass: "ExampleConversationManager",
            conversationManagerState: ["window" => 3],
            interruptState: ["pending" => false],
            createdAt: "2025-01-15T12:00:00.000000Z",
        );

        self::assertSame(
            [
                Snapshot::FIELD_MESSAGES,
                Snapshot::FIELD_STATE,
                Snapshot::FIELD_CONVERSATION_MANAGER_STATE,
                Snapshot::FIELD_SYSTEM_PROMPT,
                Snapshot::FIELD_MODEL_STATE,
            ],
            Snapshot::resolveFields(
                preset: Snapshot::PRESET_SESSION,
                include: [Snapshot::FIELD_SYSTEM_PROMPT],
                exclude: [Snapshot::FIELD_INTERRUPT_STATE],
            ),
        );

        $selected = $snapshot->select(
            preset: Snapshot::PRESET_SESSION,
            include: [Snapshot::FIELD_SYSTEM_PROMPT],
            exclude: [Snapshot::FIELD_INTERRUPT_STATE],
            appData: ["workflow" => "unit-test"],
        );
        $dict = $selected->toDict();

        self::assertSame(Snapshot::SCOPE_AGENT, $dict["scope"]);
        self::assertSame(Snapshot::SCHEMA_VERSION, $dict["schema_version"]);
        self::assertSame("2025-01-15T12:00:00.000000Z", $dict["created_at"]);
        self::assertSame(["workflow" => "unit-test"], $dict["app_data"]);
        self::assertSame(
            [
                Snapshot::FIELD_MESSAGES,
                Snapshot::FIELD_STATE,
                Snapshot::FIELD_CONVERSATION_MANAGER_STATE,
                Snapshot::FIELD_SYSTEM_PROMPT,
                Snapshot::FIELD_MODEL_STATE,
            ],
            array_keys($dict["data"]),
        );
        self::assertSame(
            "hello",
            $dict["data"]["messages"][0]["content"][0]["text"],
        );
        self::assertSame(["answer" => 42], $dict["data"]["state"]);
        self::assertSame("Be helpful.", $dict["data"]["system_prompt"]);
        self::assertSame(["response_id" => "resp_1"], $dict["data"]["model_state"]);

        self::assertSame($dict, Snapshot::fromDict($dict)->toDict());
    }

    public function testSnapshotRejectsInvalidVersionAndEmptySelection(): void
    {
        $this->expectException(SnapshotException::class);
        Snapshot::resolveFields();
    }

    public function testSnapshotFromDictRejectsUnsupportedSchemaVersion(): void
    {
        $this->expectException(SnapshotException::class);
        $this->expectExceptionMessage("Unsupported snapshot schema version");

        Snapshot::fromDict([
            "scope" => Snapshot::SCOPE_AGENT,
            "schema_version" => "99.0",
            "created_at" => "2025-01-15T12:00:00Z",
            "data" => [],
            "app_data" => [],
        ]);
    }

    public function testSkillLoadsFromContentWithMetadataAndAliases(): void
    {
        $skill = Skill::fromContent(
            $this->skillContent(
                name: "pdf-helper",
                description: "Use this skill when: the user asks about PDFs",
                body: "# Instructions\nRead the PDF carefully.",
                extraFrontmatter: "allowed-tools: shell editor\nmetadata:\n  owner: docs\n  priority: 2\nlicense: Apache-2.0\ncompatibility: php>=8.5\n",
            ),
        );

        self::assertSame("pdf-helper", $skill->name);
        self::assertSame(
            "Use this skill when: the user asks about PDFs",
            $skill->description,
        );
        self::assertSame(
            "# Instructions\nRead the PDF carefully.",
            $skill->content,
        );
        self::assertSame($skill->content, $skill->instructions);
        self::assertSame(["shell", "editor"], $skill->allowedTools);
        self::assertSame(["shell", "editor"], $skill->allowed_tools);
        self::assertSame(
            ["owner" => "docs", "priority" => 2],
            $skill->metadata,
        );
        self::assertSame("Apache-2.0", $skill->license);
        self::assertSame("php>=8.5", $skill->compatibility);
    }

    public function testSkillLoadsFromFileAndDirectoryInSortedOrder(): void
    {
        $directory = $this->temporaryDirectory();
        mkdir($directory . "/tone");
        file_put_contents(
            $directory . "/tone/skill.md",
            $this->skillContent("tone", "Style responses.", "Be concise."),
        );
        mkdir($directory . "/math");
        file_put_contents(
            $directory . "/math/SKILL.md",
            $this->skillContent("math", "Do arithmetic.", "Show work."),
        );
        mkdir($directory . "/empty");

        $math = Skill::fromFile($directory . "/math");
        self::assertSame(realpath($directory . "/math"), $math->path);
        self::assertSame("Show work.", $math->content);

        $skills = Skill::fromDirectory($directory);
        self::assertSame(
            ["math", "tone"],
            array_map(static fn(Skill $skill): string => $skill->name, $skills),
        );
    }

    public function testSkillLoadsFromUrlWithInjectedGuzzleClient(): void
    {
        $mock = new MockHandler([
            new Response(
                200,
                [],
                $this->skillContent(
                    "remote-skill",
                    "Fetched over HTTP.",
                    "Use remote instructions.",
                ),
            ),
        ]);
        $client = new Client(["handler" => HandlerStack::create($mock)]);

        $skill = Skill::fromUrl(
            "https://example.test/SKILL.md",
            client: $client,
        );

        self::assertSame("remote-skill", $skill->name);
        self::assertSame("Use remote instructions.", $skill->instructions);
    }

    public function testSkillStrictModeRejectsInvalidName(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Skill::fromContent(
            $this->skillContent("BadName", "Invalid.", "Body."),
            true,
        );
    }

    private function temporaryDirectory(): string
    {
        $directory =
            sys_get_temp_dir() . "/strands-skill-" . bin2hex(random_bytes(4));
        if (!mkdir($directory) && !is_dir($directory)) {
            throw new \RuntimeException(
                sprintf("Unable to create %s.", $directory),
            );
        }

        return $directory;
    }

    private function skillContent(
        string $name,
        string $description,
        string $body,
        string $extraFrontmatter = "",
    ): string {
        return sprintf(
            "---\nname: %s\ndescription: %s\n%s---\n%s\n",
            $name,
            $description,
            $extraFrontmatter,
            $body,
        );
    }
}
