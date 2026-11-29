<?php

declare(strict_types=1);

namespace Strands\Harness;

use Strands\Harness\Internal\ConfigValidator;
use Strands\Harness\Internal\PhpModuleResolver;

/**
 * Immutable portable harness definition at Defaults::UPSTREAM_REVISION.
 *
 * Input uses the upstream camelCase JSON keys. Non-empty associative PHP arrays are accepted as
 * objects; use stdClass for {} and lists for []. Unknown top-level keys warn and are dropped;
 * unknown nested configuration options remain errors.
 * Python's JSON contextManager object and TypeScript's read.media configuration are both accepted.
 * Executable references remain data here; no PHP module-reference extension is invented.
 */
final readonly class Config implements \JsonSerializable
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    private string $json;

    private function __construct(\stdClass $normalized)
    {
        try {
            $this->json = json_encode($normalized, self::JSON_FLAGS);
        } catch (\JsonException $error) {
            throw new ConfigValidationException(['agent config ' . $error->getMessage()], $error);
        }
    }

    /** @param array<string, mixed>|\stdClass $config A partial portable definition. */
    public static function define(array|\stdClass $config = new \stdClass()): self
    {
        return self::normalize($config);
    }

    public static function normalize(mixed $config): self
    {
        return new self(new ConfigValidator()->normalize($config));
    }

    public static function fromJson(string $json): self
    {
        try {
            $value = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new ConfigValidationException(['agent config must be valid JSON: ' . $error->getMessage()], $error);
        }

        return self::normalize($value);
    }

    public function toJson(bool $pretty = false): string
    {
        return $pretty ? json_encode($this->jsonSerialize(), self::JSON_FLAGS | JSON_PRETTY_PRINT) : $this->json;
    }

    /** Fresh deep copy, retaining every nested JSON object/list distinction. */
    public function jsonSerialize(): \stdClass
    {
        $value = json_decode($this->json, false, 512, JSON_THROW_ON_ERROR);
        if (!$value instanceof \stdClass) {
            throw new \LogicException('A validated harness configuration must be a JSON object.');
        }

        return $value;
    }

    /** @return array<string, mixed> Nested objects remain stdClass, not associative arrays. */
    public function toArray(): array
    {
        return get_object_vars($this->jsonSerialize());
    }

    /**
     * Pure selection normalization, not model capability detection. Only false disables a tool;
     * an empty config enables it. A list pins; a mapping edits the default set in canonical order.
     */
    public function resolvedBuiltinTools(): \stdClass
    {
        $selection = $this->jsonSerialize()->builtinTools;
        $result = new \stdClass();
        foreach (Defaults::BUILTIN_TOOL_NAMES as $name) {
            $result->{$name} = is_array($selection) ? in_array($name, $selection, true)
                : (property_exists($selection, $name) ? $selection->{$name} : ($selection->{'*'} ?? true));
        }

        return $result;
    }

    /**
     * Convert declarations to factory-shaped options without constructing an agent or model.
     * File-backed MCP paths are forwarded (not opened). Executable module references are refused.
     *
     * @param array<string, string>|null $environment Null reads process env; [] supplies no variables.
     */
    public function toOptions(?string $baseDir = null, ?array $environment = null): Options
    {
        return Options::fromConfig($this, $baseDir, $environment);
    }

    /**
     * Resolve executable references from a trusted configuration.
     *
     * Native .php files return a default value or an array of named exports. Supply a
     * resolver to map other module references to SDK objects available to the process.
     *
     * @param (callable(\stdClass, string): mixed)|null $moduleResolver Receives a reference and the absolute project directory.
     * @param array<string, string>|null $environment
     */
    public function toRuntimeOptions(?string $baseDir = null, ?callable $moduleResolver = null, ?array $environment = null): Options
    {
        return Options::fromConfig($this, $baseDir, $environment, $moduleResolver ?? new PhpModuleResolver());
    }
}
