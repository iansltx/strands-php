<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

final readonly class Skill implements \JsonSerializable
{
    private const SKILL_FILE_NAMES = ["SKILL.md", "skill.md"];
    private const NAME_PATTERN = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/';
    private const MAX_NAME_LENGTH = 64;

    public string $content;
    public string $instructions;
    public ?string $path;

    /** @var list<string>|null */
    public ?array $allowedTools;

    /** @var list<string>|null */
    public ?array $allowed_tools;

    /** @var array<string, mixed> */
    public array $metadata;

    public ?string $license;
    public ?string $compatibility;

    /**
     * @param list<string>|null $allowedTools
     * @param list<string>|null $allowed_tools
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $name,
        public string $description,
        ?string $content = null,
        ?string $instructions = null,
        ?string $path = null,
        ?array $allowedTools = null,
        ?array $allowed_tools = null,
        array $metadata = [],
        ?string $license = null,
        ?string $compatibility = null,
    ) {
        $body = $instructions ?? ($content ?? "");
        $this->content = $body;
        $this->instructions = $body;
        $this->path = $path;
        $allowedTools ??= $allowed_tools;
        $normalizedAllowedTools =
            $allowedTools === null
                ? null
                : array_values(
                    array_map(
                        static fn(string $tool): string => $tool,
                        $allowedTools,
                    ),
                );
        $this->allowedTools = $normalizedAllowedTools;
        $this->allowed_tools = $normalizedAllowedTools;
        $this->metadata = $metadata;
        $this->license = $license;
        $this->compatibility = $compatibility;
    }

    public static function fromFile(
        string $skillPath,
        bool $strict = false,
    ): self {
        $resolvedPath = realpath($skillPath);
        if ($resolvedPath === false) {
            throw new \RuntimeException(
                sprintf("path=<%s> | skill path does not exist", $skillPath),
            );
        }

        if (
            is_file($resolvedPath) &&
            strtolower(basename($resolvedPath)) === "skill.md"
        ) {
            $skillFile = $resolvedPath;
            $skillDirectory = dirname($resolvedPath);
        } elseif (is_dir($resolvedPath)) {
            $skillDirectory = $resolvedPath;
            $skillFile = self::findSkillMarkdownFile($skillDirectory);
        } else {
            throw new \RuntimeException(
                sprintf(
                    "path=<%s> | skill path is not a SKILL.md file or skill directory",
                    $skillPath,
                ),
            );
        }

        $content = file_get_contents($skillFile);
        if ($content === false) {
            throw new \RuntimeException(
                sprintf("path=<%s> | unable to read skill file", $skillFile),
            );
        }

        $skill = self::fromContent($content, $strict);
        self::validateSkillName($skill->name, $skillDirectory, $strict);

        return $skill->copyWith(path: $skillDirectory);
    }

    /** @return list<self> */
    public static function fromDirectory(
        string $skillsDirectory,
        bool $strict = false,
    ): array {
        $resolvedDirectory = realpath($skillsDirectory);
        if ($resolvedDirectory === false || !is_dir($resolvedDirectory)) {
            throw new \RuntimeException(
                sprintf(
                    "path=<%s> | skills directory does not exist",
                    $skillsDirectory,
                ),
            );
        }

        $entries = scandir($resolvedDirectory);
        if ($entries === false) {
            throw new \RuntimeException(
                sprintf(
                    "path=<%s> | unable to read skills directory",
                    $skillsDirectory,
                ),
            );
        }

        $skills = [];
        foreach ($entries as $entry) {
            if ($entry === "." || $entry === "..") {
                continue;
            }

            $child = $resolvedDirectory . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($child) || !self::containsSkillMarkdownFile($child)) {
                continue;
            }

            try {
                $skills[] = self::fromFile($child, $strict);
            } catch (\InvalidArgumentException | \RuntimeException) {
                continue;
            }
        }

        return $skills;
    }

    public static function fromContent(
        string $content,
        bool $strict = false,
    ): self {
        [$frontmatter, $body] = self::parseFrontmatter($content);

        $name = $frontmatter["name"] ?? null;
        if (!is_string($name) || $name === "") {
            throw new \InvalidArgumentException(
                "SKILL.md content must have a 'name' field in frontmatter",
            );
        }

        $description = $frontmatter["description"] ?? null;
        if (!is_string($description) || $description === "") {
            throw new \InvalidArgumentException(
                "SKILL.md content must have a 'description' field in frontmatter",
            );
        }

        self::validateSkillName($name, null, $strict);

        return self::fromFrontmatter($frontmatter, $body);
    }

    public static function fromUrl(
        string $url,
        bool $strict = false,
        ?ClientInterface $client = null,
    ): self {
        if (trim($url) === "") {
            throw new \InvalidArgumentException("Skill URL must not be empty.");
        }

        if ($client instanceof ClientInterface) {
            try {
                $response = $client->request("GET", $url, [
                    "headers" => ["User-Agent" => "strands-php"],
                    "http_errors" => false,
                ]);
            } catch (GuzzleException $exception) {
                throw new \RuntimeException(
                    sprintf(
                        "url=<%s> | failed to fetch skill: %s",
                        $url,
                        $exception->getMessage(),
                    ),
                    previous: $exception,
                );
            }

            $statusCode = $response->getStatusCode();
            if ($statusCode < 200 || $statusCode >= 300) {
                throw new \RuntimeException(
                    sprintf("url=<%s> | HTTP %d", $url, $statusCode),
                );
            }

            return self::fromContent((string) $response->getBody(), $strict);
        }

        $content = @file_get_contents($url);
        if ($content === false) {
            throw new \RuntimeException(
                sprintf("url=<%s> | failed to fetch skill content", $url),
            );
        }

        return self::fromContent($content, $strict);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            "name" => $this->name,
            "description" => $this->description,
            "content" => $this->content,
            "instructions" => $this->instructions,
            "metadata" => $this->metadata,
        ];

        if ($this->path !== null) {
            $data["path"] = $this->path;
        }

        if ($this->allowedTools !== null) {
            $data["allowedTools"] = $this->allowedTools;
            $data["allowed_tools"] = $this->allowedTools;
        }

        if ($this->license !== null) {
            $data["license"] = $this->license;
        }

        if ($this->compatibility !== null) {
            $data["compatibility"] = $this->compatibility;
        }

        return $data;
    }

    /** @return array{name: string, description: string, content: string} */
    public function jsonSerialize(): array
    {
        return [
            "name" => $this->name,
            "description" => $this->description,
            "content" => $this->content,
        ];
    }

    private static function findSkillMarkdownFile(
        string $skillDirectory,
    ): string {
        foreach (self::SKILL_FILE_NAMES as $fileName) {
            $candidate = $skillDirectory . DIRECTORY_SEPARATOR . $fileName;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        throw new \RuntimeException(
            sprintf(
                "path=<%s> | no SKILL.md found in skill directory",
                $skillDirectory,
            ),
        );
    }

    private static function containsSkillMarkdownFile(
        string $skillDirectory,
    ): bool {
        foreach (self::SKILL_FILE_NAMES as $fileName) {
            if (is_file($skillDirectory . DIRECTORY_SEPARATOR . $fileName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: array<string, mixed>, 1: string}
     */
    private static function parseFrontmatter(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', "", $content) ?? $content;
        $content = trim($content);
        $lines = preg_split("/\R/u", $content);
        if ($lines === false || $lines === [] || trim($lines[0]) !== "---") {
            throw new \InvalidArgumentException(
                "SKILL.md must start with --- frontmatter delimiter",
            );
        }

        $closingLine = null;
        $lineCount = count($lines);
        for ($index = 1; $index < $lineCount; $index++) {
            if (trim($lines[$index]) === "---") {
                $closingLine = $index;
                break;
            }
        }

        if ($closingLine === null) {
            throw new \InvalidArgumentException(
                "SKILL.md frontmatter missing closing --- delimiter",
            );
        }

        $frontmatterLines = array_slice($lines, 1, $closingLine - 1);
        $bodyLines = array_slice($lines, $closingLine + 1);

        return [
            self::parseYamlMapping($frontmatterLines),
            trim(implode("\n", $bodyLines)),
        ];
    }

    /**
     * @param list<string> $lines
     * @return array<string, mixed>
     */
    private static function parseYamlMapping(array $lines): array
    {
        $result = [];
        $lineCount = count($lines);
        $index = 0;

        while ($index < $lineCount) {
            $line = $lines[$index];
            $trimmed = trim($line);
            if ($trimmed === "" || str_starts_with($trimmed, "#")) {
                $index++;
                continue;
            }

            if (
                preg_match(
                    '/^([A-Za-z0-9_-]+):(?:\s*(.*))?$/',
                    $line,
                    $matches,
                ) !== 1
            ) {
                throw new \InvalidArgumentException(
                    sprintf("Invalid SKILL.md frontmatter line: %s", $line),
                );
            }

            $key = $matches[1];
            $value = $matches[2] ?? "";
            if ($value !== "") {
                $result[$key] = self::parseYamlScalar($value);
                $index++;
                continue;
            }

            $index++;
            $blockLines = [];
            while ($index < $lineCount) {
                $candidate = $lines[$index];
                if (trim($candidate) === "") {
                    $blockLines[] = $candidate;
                    $index++;
                    continue;
                }

                if (preg_match("/^\s+/", $candidate) !== 1) {
                    break;
                }

                $blockLines[] = $candidate;
                $index++;
            }

            $result[$key] = self::parseYamlBlock($blockLines);
        }

        return $result;
    }

    /**
     * @param list<string> $lines
     * @return list<mixed>|array<string, mixed>
     */
    private static function parseYamlBlock(array $lines): array
    {
        $list = [];
        $map = [];
        $sawList = false;
        $sawMap = false;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === "" || str_starts_with($trimmed, "#")) {
                continue;
            }

            if (str_starts_with($trimmed, "- ")) {
                $sawList = true;
                $list[] = self::parseYamlScalar(substr($trimmed, 2));
                continue;
            }

            if (
                preg_match(
                    '/^([A-Za-z0-9_-]+):(?:\s*(.*))?$/',
                    $trimmed,
                    $matches,
                ) === 1
            ) {
                $sawMap = true;
                $map[$matches[1]] = self::parseYamlScalar($matches[2] ?? "");
            }
        }

        return $sawList ? $list : ($sawMap ? $map : []);
    }

    private static function parseYamlScalar(string $value): mixed
    {
        $value = trim($value);
        if ($value === "") {
            return "";
        }

        $first = $value[0];
        $last = $value[strlen($value) - 1];
        if (
            ($first === '"' && $last === '"') ||
            ($first === "'" && $last === "'")
        ) {
            return substr($value, 1, -1);
        }

        if (str_starts_with($value, "[") && str_ends_with($value, "]")) {
            $inside = trim(substr($value, 1, -1));
            if ($inside === "") {
                return [];
            }

            return array_map(
                static fn(string $item): mixed => self::parseYamlScalar($item),
                array_map("trim", explode(",", $inside)),
            );
        }

        return match (strtolower($value)) {
            "null", "~" => null,
            "true" => true,
            "false" => false,
            default => is_numeric($value)
                ? (str_contains($value, ".")
                    ? (float) $value
                    : (int) $value)
                : $value,
        };
    }

    /**
     * @param array<string, mixed> $frontmatter
     */
    private static function fromFrontmatter(
        array $frontmatter,
        string $body,
    ): self {
        $allowedTools = self::parseAllowedTools(
            $frontmatter["allowed-tools"] ??
                ($frontmatter["allowed_tools"] ?? null),
        );

        $metadata = [];
        if (
            isset($frontmatter["metadata"]) &&
            is_array($frontmatter["metadata"])
        ) {
            foreach ($frontmatter["metadata"] as $key => $value) {
                $metadata[(string) $key] = $value;
            }
        }

        $license = $frontmatter["license"] ?? null;
        $compatibility = $frontmatter["compatibility"] ?? null;

        return new self(
            name: (string) $frontmatter["name"],
            description: (string) $frontmatter["description"],
            instructions: $body,
            allowedTools: $allowedTools,
            metadata: $metadata,
            license: is_scalar($license) ? (string) $license : null,
            compatibility: is_scalar($compatibility)
                ? (string) $compatibility
                : null,
        );
    }

    /** @return list<string>|null */
    private static function parseAllowedTools(mixed $allowedTools): ?array
    {
        if (is_string($allowedTools)) {
            $allowedTools = trim($allowedTools);
            if ($allowedTools === "") {
                return null;
            }

            return preg_split("/\s+/", $allowedTools) ?: null;
        }

        if (!is_array($allowedTools)) {
            return null;
        }

        $tools = [];
        foreach ($allowedTools as $tool) {
            if ($tool === null || $tool === "") {
                continue;
            }

            if (is_scalar($tool)) {
                $tools[] = (string) $tool;
            }
        }

        return $tools === [] ? null : $tools;
    }

    private static function validateSkillName(
        string $name,
        ?string $directory = null,
        bool $strict = false,
    ): void {
        if ($name === "") {
            throw new \InvalidArgumentException("Skill name cannot be empty");
        }

        $violations = [];
        if (strlen($name) > self::MAX_NAME_LENGTH) {
            $violations[] = sprintf(
                "name=<%s> | skill name exceeds %d character limit",
                $name,
                self::MAX_NAME_LENGTH,
            );
        }

        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            $violations[] = sprintf(
                "name=<%s> | skill name should be lowercase alphanumeric characters or hyphens and should not start/end with hyphen",
                $name,
            );
        }

        if (str_contains($name, "--")) {
            $violations[] = sprintf(
                "name=<%s> | skill name contains consecutive hyphens",
                $name,
            );
        }

        if ($directory !== null && basename($directory) !== $name) {
            $violations[] = sprintf(
                "name=<%s>, directory=<%s> | skill name does not match parent directory name",
                $name,
                basename($directory),
            );
        }

        if ($strict && $violations !== []) {
            throw new \InvalidArgumentException($violations[0]);
        }
    }

    /**
     * @param array<string, mixed>|null $metadata
     * @param list<string>|null $allowedTools
     */
    private function copyWith(
        ?string $path = null,
        ?array $allowedTools = null,
        ?array $metadata = null,
    ): self {
        return new self(
            name: $this->name,
            description: $this->description,
            instructions: $this->instructions,
            path: $path ?? $this->path,
            allowedTools: $allowedTools ?? $this->allowedTools,
            metadata: $metadata ?? $this->metadata,
            license: $this->license,
            compatibility: $this->compatibility,
        );
    }
}
