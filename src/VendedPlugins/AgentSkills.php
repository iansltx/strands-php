<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Agent\Agent;
use Strands\Agent\LocalAgent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Messages\ContentBlock;
use Strands\Messages\TextBlock;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolProvider;

final class AgentSkills implements Plugin, RuntimePlugin, ToolProvider
{
    private const DEFAULT_STATE_KEY = "agent_skills";
    private const DEFAULT_MAX_RESOURCE_FILES = 20;

    /** @var list<string> */
    private const RESOURCE_DIRS = ["scripts", "references", "assets"];

    /** @var list<Skill> */
    private array $skills = [];

    /**
     * @param Skill|string|array<mixed> $skills
     */
    public function __construct(
        Skill|string|array $skills = [],
        private readonly string $stateKey = self::DEFAULT_STATE_KEY,
        private int $maxResourceFiles = self::DEFAULT_MAX_RESOURCE_FILES,
        private bool $strict = false,
    ) {
        $this->assertMaxResourceFiles($this->maxResourceFiles);
        $this->setAvailableSkills($skills);
    }

    public function name(): string
    {
        return "agent_skills";
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    public function initialize(Agent $agent): void
    {
        foreach ($this->tools() as $tool) {
            $agent->toolRegistry()->add($tool);
        }

        $agent->addHook(BeforeInvocationEvent::class, function (
            object $event,
        ): void {
            if ($event instanceof BeforeInvocationEvent) {
                $this->injectAvailableSkillsPrompt($event->agent);
            }
        });
    }

    /** @return list<FunctionTool> */
    public function tools(): array
    {
        return [
            new FunctionTool(
                name: "skills",
                description: "Activate an available skill and return its full instructions.",
                inputSchema: [
                    "type" => "object",
                    "required" => ["skill_name"],
                    "properties" => [
                        "skill_name" => [
                            "type" => "string",
                        ],
                    ],
                ],
                handler: function (array $input, ToolContext $context): string {
                    $skillName = trim((string) ($input["skill_name"] ?? ""));
                    if ($skillName === "") {
                        return sprintf(
                            "Error: skill_name is required. Available skills: %s",
                            implode(", ", $this->skillNames()),
                        );
                    }

                    $skill = $this->find($skillName);
                    if (!$skill instanceof Skill) {
                        return sprintf(
                            "Skill '%s' not found. Available skills: %s",
                            $skillName,
                            implode(", ", $this->skillNames()),
                        );
                    }

                    $this->trackActivatedSkill($context->agent, $skill->name);

                    return $this->formatSkillResponse($skill);
                },
            ),
        ];
    }

    /** @param Skill|string|array<mixed> $source */
    public function add(Skill|string|array $source): void
    {
        foreach ($this->resolveSkills($source) as $skill) {
            $this->upsertSkill($skill);
        }
    }

    /** @return list<Skill> */
    public function all(): array
    {
        return $this->skills;
    }

    /** @return list<Skill> */
    public function getAvailableSkills(): array
    {
        return $this->all();
    }

    /** @param Skill|string|array<mixed> $skills */
    public function setAvailableSkills(Skill|string|array $skills): void
    {
        $this->skills = [];
        foreach ($this->resolveSkills($skills) as $skill) {
            $this->upsertSkill($skill);
        }
    }

    public function maxResourceFiles(): int
    {
        return $this->maxResourceFiles;
    }

    public function getMaxResourceFiles(): int
    {
        return $this->maxResourceFiles();
    }

    public function setMaxResourceFiles(int $maxResourceFiles): void
    {
        $this->assertMaxResourceFiles($maxResourceFiles);
        $this->maxResourceFiles = $maxResourceFiles;
    }

    public function strict(): bool
    {
        return $this->strict;
    }

    public function isStrict(): bool
    {
        return $this->strict();
    }

    public function setStrict(bool $strict): void
    {
        $this->strict = $strict;
    }

    public function stateKey(): string
    {
        return $this->stateKey;
    }

    /**
     * Legacy helper that renders full skill contents as a single string prompt.
     */
    public function systemPrompt(): string
    {
        return implode(
            "\n\n",
            array_map(
                static fn(Skill $skill): string => sprintf(
                    "# %s\n%s\n%s",
                    $skill->name,
                    $skill->description,
                    $skill->content,
                ),
                $this->skills,
            ),
        );
    }

    /** @return list<string> */
    public function activatedSkills(Agent $agent): array
    {
        $state = $this->pluginState($agent);
        $activated = $state["activated_skills"] ?? [];

        return is_array($activated)
            ? array_values(array_filter($activated, "is_string"))
            : [];
    }

    /** @return list<string> */
    public function getActivatedSkills(Agent $agent): array
    {
        return $this->activatedSkills($agent);
    }

    private function injectAvailableSkillsPrompt(Agent $agent): void
    {
        $skillsPrompt = $this->availableSkillsPrompt();
        $state = $this->pluginState($agent);
        $lastInjectedPrompt =
            isset($state["last_injected_prompt"]) &&
            is_string($state["last_injected_prompt"])
                ? $state["last_injected_prompt"]
                : null;
        $systemPrompt = $agent->systemPrompt();

        if (is_array($systemPrompt)) {
            $blocks = array_values(
                $this->withoutInjectedBlock($systemPrompt, $lastInjectedPrompt),
            );
            $blocks[] = new TextBlock($skillsPrompt);
            $agent->setSystemPrompt($blocks);
            $this->setPluginStateField(
                $agent,
                "last_injected_prompt",
                $skillsPrompt,
            );

            return;
        }

        $currentPrompt = is_string($systemPrompt) ? $systemPrompt : "";
        if ($lastInjectedPrompt !== null && $lastInjectedPrompt !== "") {
            $currentPrompt = str_replace(
                $lastInjectedPrompt,
                "",
                $currentPrompt,
            );
        }

        $injectedPrompt =
            $currentPrompt === "" ? $skillsPrompt : "\n\n" . $skillsPrompt;
        $agent->setSystemPrompt($currentPrompt . $injectedPrompt);
        $this->setPluginStateField(
            $agent,
            "last_injected_prompt",
            $injectedPrompt,
        );
    }

    private function availableSkillsPrompt(): string
    {
        if ($this->skills === []) {
            return "<available_skills>\nNo skills are currently available.\n</available_skills>";
        }

        $lines = ["<available_skills>"];
        foreach ($this->skills as $skill) {
            $lines[] = "<skill>";
            $lines[] = sprintf(
                "<name>%s</name>",
                $this->escapeXml($skill->name),
            );
            $lines[] = sprintf(
                "<description>%s</description>",
                $this->escapeXml($skill->description),
            );
            if ($skill->path !== null) {
                $lines[] = sprintf(
                    "<location>%s</location>",
                    $this->escapeXml($this->skillFileLocation($skill)),
                );
            }
            $lines[] = "</skill>";
        }
        $lines[] = "</available_skills>";

        return implode("\n", $lines);
    }

    private function formatSkillResponse(Skill $skill): string
    {
        if ($skill->instructions === "") {
            return sprintf(
                "Skill '%s' activated (no instructions available).",
                $skill->name,
            );
        }

        $parts = [$skill->instructions];
        $metadataLines = [];
        if ($skill->allowedTools !== null && $skill->allowedTools !== []) {
            $metadataLines[] = sprintf(
                "Allowed tools: %s",
                implode(", ", $skill->allowedTools),
            );
        }
        if ($skill->compatibility !== null) {
            $metadataLines[] = sprintf(
                "Compatibility: %s",
                $skill->compatibility,
            );
        }
        if ($skill->path !== null) {
            $metadataLines[] = sprintf(
                "Location: %s",
                $this->skillFileLocation($skill),
            );
        }

        if ($metadataLines !== []) {
            $parts[] = "\n---\n" . implode("\n", $metadataLines);
        }

        if ($skill->path !== null) {
            $resources = $this->listSkillResources($skill->path);
            if ($resources !== []) {
                $parts[] =
                    "\nAvailable resources:\n" .
                    implode(
                        "\n",
                        array_map(
                            static fn(string $resource): string => "  " .
                                $resource,
                            $resources,
                        ),
                    );
            }
        }

        return implode("\n", $parts);
    }

    /** @return list<string> */
    private function listSkillResources(string $skillPath): array
    {
        $files = [];
        $basePath = rtrim($skillPath, DIRECTORY_SEPARATOR);

        foreach (self::RESOURCE_DIRS as $directoryName) {
            $resourceDirectory =
                $basePath . DIRECTORY_SEPARATOR . $directoryName;
            if (!is_dir($resourceDirectory)) {
                continue;
            }

            $directoryFiles = [];
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $resourceDirectory,
                    \FilesystemIterator::SKIP_DOTS,
                ),
            );
            foreach ($iterator as $fileInfo) {
                if (
                    !$fileInfo instanceof \SplFileInfo ||
                    !$fileInfo->isFile()
                ) {
                    continue;
                }

                $directoryFiles[] = $this->relativeResourcePath(
                    $basePath,
                    $fileInfo->getPathname(),
                );
            }

            sort($directoryFiles, SORT_STRING);
            foreach ($directoryFiles as $resourceFile) {
                $files[] = $resourceFile;
                if (count($files) >= $this->maxResourceFiles) {
                    $files[] = sprintf(
                        "... (truncated at %d files)",
                        $this->maxResourceFiles,
                    );

                    return $files;
                }
            }
        }

        return $files;
    }

    private function relativeResourcePath(
        string $basePath,
        string $filePath,
    ): string {
        $prefix = rtrim($basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (str_starts_with($filePath, $prefix)) {
            $filePath = substr($filePath, strlen($prefix));
        }

        return str_replace(DIRECTORY_SEPARATOR, "/", $filePath);
    }

    private function skillFileLocation(Skill $skill): string
    {
        return rtrim((string) $skill->path, DIRECTORY_SEPARATOR) .
            DIRECTORY_SEPARATOR .
            "SKILL.md";
    }

    private function trackActivatedSkill(LocalAgent $agent, string $skillName): void
    {
        $state = $this->pluginState($agent);
        $activated = $state["activated_skills"] ?? [];
        if (!is_array($activated)) {
            $activated = [];
        }

        $activated = array_values(array_filter($activated, "is_string"));
        $index = array_search($skillName, $activated, true);
        if ($index !== false) {
            unset($activated[$index]);
        }
        $activated[] = $skillName;

        $this->setPluginStateField(
            $agent,
            "activated_skills",
            array_values($activated),
        );
    }

    /** @return array<string, mixed> */
    private function pluginState(LocalAgent $agent): array
    {
        $state = $agent->appState->get($this->stateKey, []);
        if ($state === null) {
            return [];
        }

        if (!is_array($state)) {
            throw new \TypeError(
                sprintf(
                    'Expected plugin state "%s" to be an array.',
                    $this->stateKey,
                ),
            );
        }

        return $state;
    }

    private function setPluginStateField(
        LocalAgent $agent,
        string $key,
        mixed $value,
    ): void {
        $state = $this->pluginState($agent);
        $state[$key] = $value;
        $agent->appState->set($this->stateKey, $state);
    }

    /**
     * @param list<ContentBlock> $blocks
     * @return list<ContentBlock>
     */
    private function withoutInjectedBlock(
        array $blocks,
        ?string $lastInjectedPrompt,
    ): array {
        if ($lastInjectedPrompt === null || $lastInjectedPrompt === "") {
            return $blocks;
        }

        $filtered = [];
        foreach ($blocks as $block) {
            if (
                $block instanceof TextBlock &&
                $block->text === $lastInjectedPrompt
            ) {
                continue;
            }
            $filtered[] = $block;
        }

        return $filtered;
    }

    private function find(string $skillName): ?Skill
    {
        foreach ($this->skills as $skill) {
            if ($skill->name === $skillName) {
                return $skill;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function skillNames(): array
    {
        return array_map(
            static fn(Skill $skill): string => $skill->name,
            $this->skills,
        );
    }

    /**
     * @param Skill|string|array<mixed> $source
     * @return list<Skill>
     */
    private function resolveSkills(Skill|string|array $source): array
    {
        if ($source instanceof Skill) {
            return [$source];
        }

        if (is_string($source)) {
            return $this->resolveStringSource($source);
        }

        if ($this->isSkillDefinition($source)) {
            return [$this->skillFromArray($source)];
        }

        if (isset($source["path"]) && is_string($source["path"])) {
            return $this->resolveStringSource($source["path"]);
        }

        if (isset($source["url"]) && is_string($source["url"])) {
            return $this->resolveStringSource($source["url"]);
        }

        $nestedSources = $source["skills"] ?? ($source["sources"] ?? $source);
        if (!is_array($nestedSources)) {
            return $this->invalidSource(
                "Skill source array must contain skills, sources, path, url, or name/description.",
            );
        }

        $skills = [];
        foreach ($nestedSources as $nestedSource) {
            if (
                !is_string($nestedSource) &&
                !$nestedSource instanceof Skill &&
                !is_array($nestedSource)
            ) {
                if ($this->strict) {
                    throw new \InvalidArgumentException(
                        "Skill sources must be Skill instances, strings, or arrays.",
                    );
                }

                continue;
            }

            foreach ($this->resolveSkills($nestedSource) as $skill) {
                $skills[] = $skill;
            }
        }

        return $skills;
    }

    /** @return list<Skill> */
    private function resolveStringSource(string $source): array
    {
        $source = trim($source);
        if ($source === "") {
            return $this->invalidSource("Skill source cannot be empty.");
        }

        if ($this->isUrl($source)) {
            return $this->loadOrSkip(
                fn(): array => [Skill::fromUrl($source, $this->strict)],
            );
        }

        $path = $this->expandPath($source);
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            return $this->invalidSource(
                sprintf("path=<%s> | skill source path does not exist", $path),
            );
        }

        if (
            is_file($resolvedPath) ||
            (is_dir($resolvedPath) &&
                $this->containsSkillMarkdownFile($resolvedPath))
        ) {
            return $this->loadOrSkip(
                fn(): array => [Skill::fromFile($resolvedPath, $this->strict)],
            );
        }

        if (is_dir($resolvedPath)) {
            return $this->loadOrSkip(
                fn(): array => Skill::fromDirectory(
                    $resolvedPath,
                    $this->strict,
                ),
            );
        }

        return $this->invalidSource(
            sprintf(
                "path=<%s> | skill source is not a SKILL.md file or directory",
                $path,
            ),
        );
    }

    /**
     * @param callable(): list<Skill> $loader
     * @return list<Skill>
     */
    private function loadOrSkip(callable $loader): array
    {
        try {
            return $loader();
        } catch (\InvalidArgumentException | \RuntimeException $exception) {
            if ($this->strict) {
                throw $exception;
            }

            return [];
        }
    }

    /** @return list<Skill> */
    private function invalidSource(string $message): array
    {
        if ($this->strict) {
            throw new \InvalidArgumentException($message);
        }

        return [];
    }

    /** @param array<mixed> $source */
    private function isSkillDefinition(array $source): bool
    {
        return array_key_exists("name", $source) &&
            array_key_exists("description", $source);
    }

    /** @param array<mixed> $source */
    private function skillFromArray(array $source): Skill
    {
        $name = $source["name"] ?? null;
        $description = $source["description"] ?? null;
        if (!is_string($name) || !is_string($description)) {
            throw new \InvalidArgumentException(
                "Array skill definitions require string name and description fields.",
            );
        }

        $instructions = $source["instructions"] ?? ($source["content"] ?? "");
        if (!is_scalar($instructions)) {
            throw new \InvalidArgumentException(
                "Array skill definition instructions must be scalar.",
            );
        }

        $path = $source["path"] ?? null;
        if ($path !== null && !is_string($path)) {
            throw new \InvalidArgumentException(
                "Array skill definition path must be a string or null.",
            );
        }

        return new Skill(
            name: $name,
            description: $description,
            instructions: (string) $instructions,
            path: $path,
            allowedTools: $this->stringListOrNull(
                $source["allowedTools"] ?? ($source["allowed_tools"] ?? null),
            ),
            metadata: $this->metadataArray($source["metadata"] ?? null),
            license: $this->nullableScalarString($source["license"] ?? null),
            compatibility: $this->nullableScalarString(
                $source["compatibility"] ?? null,
            ),
        );
    }

    /** @return list<string>|null */
    private function stringListOrNull(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);
            if ($value === "") {
                return null;
            }

            return preg_split("/\s+/", $value) ?: null;
        }

        if (!is_array($value)) {
            throw new \InvalidArgumentException(
                "Expected a string list or whitespace-delimited string.",
            );
        }

        $items = [];
        foreach ($value as $item) {
            if (is_scalar($item)) {
                $items[] = (string) $item;
            }
        }

        return $items === [] ? null : $items;
    }

    /** @return array<string, mixed> */
    private function metadataArray(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new \InvalidArgumentException(
                "Skill metadata must be an array.",
            );
        }

        $metadata = [];
        foreach ($value as $key => $metadataValue) {
            $metadata[(string) $key] = $metadataValue;
        }

        return $metadata;
    }

    private function nullableScalarString(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    private function upsertSkill(Skill $skill): void
    {
        foreach ($this->skills as $index => $existingSkill) {
            if ($existingSkill->name === $skill->name) {
                $this->skills[$index] = $skill;

                return;
            }
        }

        $this->skills[] = $skill;
    }

    private function isUrl(string $source): bool
    {
        $scheme = parse_url($source, PHP_URL_SCHEME);

        return $scheme === "http" || $scheme === "https";
    }

    private function expandPath(string $path): string
    {
        if ($path === "~" || str_starts_with($path, "~/")) {
            $home = getenv("HOME");
            if (is_string($home) && $home !== "") {
                return $home . substr($path, 1);
            }
        }

        return $path;
    }

    private function containsSkillMarkdownFile(string $directory): bool
    {
        foreach (["SKILL.md", "skill.md"] as $fileName) {
            if (is_file($directory . DIRECTORY_SEPARATOR . $fileName)) {
                return true;
            }
        }

        return false;
    }

    private function assertMaxResourceFiles(int $maxResourceFiles): void
    {
        if ($maxResourceFiles < 1) {
            throw new \InvalidArgumentException(
                "maxResourceFiles must be positive.",
            );
        }
    }

    private function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, "UTF-8");
    }
}
