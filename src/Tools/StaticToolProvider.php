<?php

declare(strict_types=1);

namespace Strands\Tools;

final class StaticToolProvider implements ToolProviderLifecycle
{
    /** @var list<mixed> */
    private array $tools;

    /** @var array<string, mixed> */
    private array $consumers = [];

    /** @param iterable<mixed> $tools */
    public function __construct(iterable $tools)
    {
        $this->tools = is_array($tools)
            ? array_values($tools)
            : iterator_to_array($tools, false);
    }

    /** @return list<mixed> */
    public function tools(): array
    {
        return $this->tools;
    }

    /** @return list<mixed> */
    public function loadTools(): array
    {
        return $this->tools();
    }

    public function addConsumer(mixed $consumerId): void
    {
        $this->consumers[$this->consumerKey($consumerId)] = $consumerId;
    }

    public function removeConsumer(mixed $consumerId): void
    {
        unset($this->consumers[$this->consumerKey($consumerId)]);
    }

    /** @return list<mixed> */
    public function consumers(): array
    {
        return array_values($this->consumers);
    }

    public function hasConsumers(): bool
    {
        return $this->consumers !== [];
    }

    public function register(ToolRegistry $registry): ToolRegistry
    {
        foreach ($this->tools as $tool) {
            $registry->add($tool);
        }

        return $registry;
    }

    public function registry(?ToolRegistry $registry = null): ToolRegistry
    {
        return $this->register($registry ?? new ToolRegistry());
    }

    private function consumerKey(mixed $consumerId): string
    {
        if (is_object($consumerId)) {
            return "object:" . spl_object_id($consumerId);
        }

        if (is_resource($consumerId)) {
            return "resource:" . get_resource_id($consumerId);
        }

        if (is_scalar($consumerId) || $consumerId === null) {
            return get_debug_type($consumerId) . ":" . (string) $consumerId;
        }

        return get_debug_type($consumerId) .
            ":" .
            md5(
                (string) json_encode($consumerId, JSON_PARTIAL_OUTPUT_ON_ERROR),
            );
    }
}
