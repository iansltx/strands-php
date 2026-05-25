<?php

declare(strict_types=1);

namespace Strands\Types;

use ArrayIterator;
use Traversable;

/**
 * @template T
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 */
final class PaginatedList implements
    \ArrayAccess,
    \Countable,
    \IteratorAggregate,
    \JsonSerializable
{
    /** @var list<T> */
    private array $items;

    public readonly ?string $paginationToken;
    public readonly ?string $pagination_token;

    /**
     * @param list<T> $items
     */
    public function __construct(
        array $items,
        ?string $paginationToken = null,
        ?string $pagination_token = null,
    ) {
        $token = $paginationToken ?? $pagination_token;
        $this->items = array_values($items);
        $this->paginationToken = $token;
        $this->pagination_token = $token;
    }

    /** @return list<T> */
    public function all(): array
    {
        return $this->items;
    }

    /** @return list<T> */
    public function toArray(): array
    {
        return $this->items;
    }

    public function token(): ?string
    {
        return $this->paginationToken;
    }

    public function paginationToken(): ?string
    {
        return $this->paginationToken;
    }

    public function count(): int
    {
        return count($this->items);
    }

    /** @return Traversable<int, T> */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && array_key_exists($offset, $this->items);
    }

    /** @return T */
    public function offsetGet(mixed $offset): mixed
    {
        if (!is_int($offset) || !array_key_exists($offset, $this->items)) {
            throw new \OutOfBoundsException(
                "PaginatedList offset does not exist.",
            );
        }

        return $this->items[$offset];
    }

    /** @param T $value */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->items[] = $value;
            return;
        }

        if (!is_int($offset)) {
            throw new \InvalidArgumentException(
                "PaginatedList offsets must be integers.",
            );
        }

        if ($offset < 0 || $offset > count($this->items)) {
            throw new \OutOfBoundsException(
                "PaginatedList offset does not exist.",
            );
        }

        $items = $this->items;
        $items[$offset] = $value;
        /** @var list<T> $normalizedItems */
        $normalizedItems = array_values($items);
        $this->items = $normalizedItems;
    }

    public function offsetUnset(mixed $offset): void
    {
        if (!is_int($offset) || !array_key_exists($offset, $this->items)) {
            return;
        }

        $items = $this->items;
        unset($items[$offset]);
        /** @var list<T> $normalizedItems */
        $normalizedItems = array_values($items);
        $this->items = $normalizedItems;
    }

    /** @return list<T> */
    public function jsonSerialize(): array
    {
        return $this->items;
    }
}
