<?php

declare(strict_types=1);

namespace Strands\ContextManager;

/**
 * A tool-name filter used as an offload target, mirroring the upstream
 * "tool::name" / "!tool::name" list syntax. Entries prefixed with "!" are
 * excluded; the remaining entries are included. Exclusions narrow any
 * explicit inclusions, or match every other tool when used on their own.
 */
final readonly class OffloadToolFilter
{
    /** @var list<string>|null */
    public ?array $include;

    /** @var list<string>|null */
    public ?array $exclude;

    /**
     * @param list<string>|null $include
     * @param list<string>|null $exclude
     */
    public function __construct(
        ?array $include,
        ?array $exclude,
    ) {
        $this->include = $include === null ? null : array_values(array_diff($include, $exclude ?? []));
        if ($this->include === []) {
            throw new \InvalidArgumentException('The tool target excludes every tool it includes.');
        }
        $this->exclude = $include === null ? $exclude : null;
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

        return new self($includes !== [] ? $includes : null, $excludes !== [] ? $excludes : null);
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
