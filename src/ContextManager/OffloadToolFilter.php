<?php

declare(strict_types=1);

namespace Strands\ContextManager;

/**
 * A tool-name filter used as an offload target, mirroring the upstream
 * "tool::name" / "!tool::name" list syntax. Entries prefixed with "!" are
 * excluded; the remaining entries are included. When both are present the
 * includes win and the excludes are ignored, matching upstream behavior.
 */
final readonly class OffloadToolFilter
{
    /**
     * @param list<string>|null $include
     * @param list<string>|null $exclude
     */
    public function __construct(
        public ?array $include,
        public ?array $exclude,
    ) {
    }

    /**
     * @param list<string> $entries
     */
    public static function parse(array $entries): self
    {
        if ($entries === []) {
            throw new \InvalidArgumentException(
                'Empty array target matches nothing — provide at least one target',
            );
        }

        $includes = [];
        $excludes = [];
        foreach ($entries as $entry) {
            $entry = (string) $entry;
            if (str_starts_with($entry, '!')) {
                $excludes[] = self::stripToolPrefix(substr($entry, 1));
            } else {
                $includes[] = self::stripToolPrefix($entry);
            }
        }

        if ($excludes !== [] && $includes !== []) {
            return new self($includes, null);
        }

        if ($excludes !== []) {
            return new self(null, $excludes);
        }

        return new self($includes !== [] ? $includes : null, null);
    }

    public function matches(?string $toolName): bool
    {
        if ($toolName === null || $toolName === '') {
            return false;
        }

        if ($this->exclude !== null) {
            return !in_array($toolName, $this->exclude, true);
        }

        if ($this->include !== null) {
            return in_array($toolName, $this->include, true);
        }

        return false;
    }

    private static function stripToolPrefix(string $entry): string
    {
        return str_starts_with($entry, 'tool::') ? substr($entry, strlen('tool::')) : $entry;
    }
}
