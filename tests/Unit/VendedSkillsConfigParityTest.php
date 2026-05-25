<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Experimental\AgentConfigLoader;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\BedrockModel;
use Strands\Models\Model;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\ToolContext;
use Strands\VendedPlugins\AgentSkills;
use Strands\VendedPlugins\FileOffloadedContentStore;
use Strands\VendedPlugins\S3OffloadedContentStore;
use Strands\VendedPlugins\Skill;

final class VendedSkillsConfigParityTest extends TestCase
{
    public function testAgentSkillsAcceptsMixedSourcesAndListsResources(): void
    {
        $directory = $this->temporaryDirectory();
        try {
            $skillDirectory = $directory . "/math";
            mkdir($skillDirectory . "/scripts", recursive: true);
            mkdir($skillDirectory . "/references", recursive: true);
            mkdir($skillDirectory . "/assets", recursive: true);
            file_put_contents(
                $skillDirectory . "/SKILL.md",
                $this->skillContent(
                    "math",
                    "Do arithmetic.",
                    "Show your work.",
                    "allowed-tools:\n  - shell\n  - editor\ncompatibility: php>=8.5\n",
                ),
            );
            file_put_contents($skillDirectory . "/scripts/run.php", "<?php\n");
            file_put_contents(
                $skillDirectory . "/references/guide.md",
                "# Guide\n",
            );
            file_put_contents($skillDirectory . "/assets/logo.txt", "logo\n");

            $plugin = new AgentSkills(
                [
                    $directory,
                    new Skill(
                        "inline",
                        "Inline skill.",
                        "Use inline instructions.",
                    ),
                    [
                        "name" => "array-skill",
                        "description" => "Array-backed skill.",
                        "instructions" => "Use array instructions.",
                    ],
                ],
                maxResourceFiles: 2,
                strict: true,
            );

            self::assertSame(
                ["math", "inline", "array-skill"],
                array_map(
                    static fn(Skill $skill): string => $skill->name,
                    $plugin->getAvailableSkills(),
                ),
            );
            self::assertSame(2, $plugin->getMaxResourceFiles());
            self::assertTrue($plugin->isStrict());

            $agent = new Agent(
                new AgentConfig(
                    model: new ScriptedModel([]),
                    plugins: [$plugin],
                ),
            );
            $tool = $agent->toolRegistry()->get("skills");
            self::assertNotNull($tool);

            $generator = $tool->stream(
                new ToolContext(
                    new ToolUseBlock("skills", "skill-1", [
                        "skill_name" => "math",
                    ]),
                    $agent,
                    new StateStore(),
                ),
            );
            iterator_to_array($generator, false);
            $result = $generator->getReturn();

            self::assertInstanceOf(ToolResultBlock::class, $result);
            self::assertInstanceOf(
                TextBlock::class,
                $result->content[0] ?? null,
            );
            $text = $result->content[0]->text;
            self::assertStringContainsString("Show your work.", $text);
            self::assertStringContainsString(
                "Allowed tools: shell, editor",
                $text,
            );
            self::assertStringContainsString("Compatibility: php>=8.5", $text);
            self::assertStringContainsString(
                "Location: " .
                    realpath($skillDirectory) .
                    DIRECTORY_SEPARATOR .
                    "SKILL.md",
                $text,
            );
            self::assertStringContainsString("Available resources:", $text);
            self::assertStringContainsString("scripts/run.php", $text);
            self::assertStringContainsString("references/guide.md", $text);
            self::assertStringContainsString(
                "... (truncated at 2 files)",
                $text,
            );
            self::assertStringNotContainsString("assets/logo.txt", $text);
            self::assertSame(["math"], $plugin->getActivatedSkills($agent));

            $plugin->setAvailableSkills(
                new Skill("single", "One skill.", "Only one."),
            );
            $plugin->setMaxResourceFiles(1);
            $plugin->setStrict(false);

            self::assertSame(
                ["single"],
                array_map(
                    static fn(Skill $skill): string => $skill->name,
                    $plugin->all(),
                ),
            );
            self::assertSame(1, $plugin->maxResourceFiles());
            self::assertFalse($plugin->strict());
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testFileOffloadedContentStorePersistsContentType(): void
    {
        $directory = $this->temporaryDirectory();
        try {
            $store = new FileOffloadedContentStore(
                $directory,
                referenceGenerator: static fn(): string => "reference-1",
            );

            $reference = $store->put(
                "success",
                [["text" => "hello"]],
                "text/plain",
            );

            self::assertSame("reference-1", $reference);
            self::assertFileExists($directory . "/reference-1.json");

            $metadata = Json::decodeObject(
                (string) file_get_contents($directory . "/.metadata.json"),
            );
            self::assertSame(
                "text/plain",
                $metadata["reference-1"]["contentType"] ?? null,
            );

            $fromDisk = new FileOffloadedContentStore($directory);
            $offloaded = $fromDisk->get($reference);
            self::assertNotNull($offloaded);
            self::assertSame("text/plain", $offloaded->contentType);
            self::assertSame("success", $offloaded->status);
            self::assertSame([["text" => "hello"]], $offloaded->content);
            self::assertInstanceOf(
                TextBlock::class,
                $offloaded->blocks()[0] ?? null,
            );
            self::assertSame("hello", $offloaded->blocks()[0]->text);

            $fromDisk->remove($reference);
            self::assertNull($fromDisk->get($reference));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testS3OffloadedContentStoreSignsRequestsAndPreservesContentType(): void
    {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $reference = "s3://artifact-bucket/offloads/reference-1.json";
        $payload = Json::encode([
            "reference" => $reference,
            "status" => "success",
            "content" => [["text" => "hello"]],
            "contentType" => "text/plain",
            "content_type" => "text/plain",
        ]);
        $mock = new MockHandler([
            new Response(200),
            new Response(200, ["content-type" => "text/plain"], $payload),
            new Response(204),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client([
            "handler" => $stack,
            "base_uri" => "https://example.test",
        ]);
        $store = new S3OffloadedContentStore(
            bucket: "artifact-bucket",
            prefix: "offloads",
            region: "us-west-2",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            sessionToken: "token",
            client: $client,
            endpoint: "https://example.test",
            referenceGenerator: static fn(): string => "reference-1",
            clock: static fn(): \DateTimeImmutable => new \DateTimeImmutable(
                "2024-01-02T03:04:05Z",
            ),
        );

        $storedReference = $store->put(
            "success",
            [["text" => "hello"]],
            "text/plain",
        );
        $offloaded = $store->get($storedReference);
        $store->remove($storedReference);

        self::assertSame($reference, $storedReference);
        self::assertNotNull($offloaded);
        self::assertSame("text/plain", $offloaded->contentType);
        self::assertSame([["text" => "hello"]], $offloaded->content);
        self::assertCount(3, $history);
        self::assertSame("PUT", $history[0]["request"]->getMethod());
        self::assertSame(
            "/artifact-bucket/offloads/reference-1.json",
            $history[0]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "text/plain",
            $history[0]["request"]->getHeaderLine("content-type"),
        );
        self::assertSame(
            "text/plain",
            $history[0]["request"]->getHeaderLine(
                "x-amz-meta-strands-content-type",
            ),
        );
        self::assertSame(
            "20240102T030405Z",
            $history[0]["request"]->getHeaderLine("x-amz-date"),
        );
        self::assertSame(
            "token",
            $history[0]["request"]->getHeaderLine("x-amz-security-token"),
        );
        self::assertStringContainsString(
            "Credential=AKIAEXAMPLE/20240102/us-west-2/s3/aws4_request",
            $history[0]["request"]->getHeaderLine("authorization"),
        );
        self::assertSame($payload, (string) $history[0]["request"]->getBody());
        self::assertSame("GET", $history[1]["request"]->getMethod());
        self::assertSame("DELETE", $history[2]["request"]->getMethod());
    }

    public function testAgentConfigLoaderCreatesDefaultBedrockAgent(): void
    {
        $previousAccessKey = getenv("AWS_ACCESS_KEY_ID");
        $previousSecretKey = getenv("AWS_SECRET_ACCESS_KEY");
        try {
            putenv("AWS_ACCESS_KEY_ID=AKIAEXAMPLE");
            putenv("AWS_SECRET_ACCESS_KEY=secret");

            $agent = new AgentConfigLoader()->createAgent([
                "model" => "anthropic.test-model",
            ]);

            self::assertInstanceOf(BedrockModel::class, $agent->model());
            self::assertSame(
                "anthropic.test-model",
                $agent->model()->modelId(),
            );
        } finally {
            $this->restoreEnv("AWS_ACCESS_KEY_ID", $previousAccessKey);
            $this->restoreEnv("AWS_SECRET_ACCESS_KEY", $previousSecretKey);
        }
    }

    public function testAgentConfigLoaderResolvesStringToolsWithToolLoader(): void
    {
        $directory = $this->temporaryDirectory();
        try {
            $toolPath = $directory . "/loaded_tool.php";
            file_put_contents(
                $toolPath,
                <<<'PHP'
                <?php

                declare(strict_types=1);

                use Strands\Tools\FunctionTool;

                return new FunctionTool(
                    "loaded_tool",
                    "Loaded from a PHP file.",
                    ["type" => "object"],
                    static fn(): string => "loaded",
                );
                PHP
                ,
            );
            $seenModelId = null;
            $model = new ScriptedModel([
                Events::toolUse("loaded_tool", "tool-1", "{}"),
                Events::text("done"),
            ]);

            $agent = new AgentConfigLoader()->createAgent(
                [
                    "name" => "Configured",
                    "model" => "unit-model",
                    "prompt" => "Stay concise.",
                    "tools" => [$toolPath],
                ],
                model: static function (?string $modelId) use (
                    &$seenModelId,
                    $model,
                ): Model {
                    $seenModelId = $modelId;

                    return $model;
                },
            );

            self::assertSame("unit-model", $seenModelId);
            self::assertSame("Configured", $agent->name());
            self::assertSame("Stay concise.", $agent->systemPrompt());
            self::assertNotNull($agent->toolRegistry()->get("loaded_tool"));

            $result = $agent->invoke("use the tool");

            self::assertSame("done", $result->text());
            $toolResult = $agent->messages()[2]->content[0] ?? null;
            self::assertInstanceOf(ToolResultBlock::class, $toolResult);
            self::assertInstanceOf(
                TextBlock::class,
                $toolResult->content[0] ?? null,
            );
            self::assertSame("loaded", $toolResult->content[0]->text);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    private function temporaryDirectory(): string
    {
        $directory =
            sys_get_temp_dir() . "/strands-parity-" . bin2hex(random_bytes(4));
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

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                $directory,
                \FilesystemIterator::SKIP_DOTS,
            ),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo instanceof \SplFileInfo) {
                continue;
            }

            if ($fileInfo->isDir()) {
                rmdir($fileInfo->getPathname());
                continue;
            }

            unlink($fileInfo->getPathname());
        }

        rmdir($directory);
    }

    private function restoreEnv(string $name, string|false $value): void
    {
        if ($value === false) {
            putenv($name);
            return;
        }

        putenv($name . "=" . $value);
    }
}
