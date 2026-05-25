<?php

declare(strict_types=1);

namespace Strands\Experimental\Steering\ContextProviders;

use Strands\Experimental\Steering\Core\SteeringContext;

final class LedgerProvider
{
    /** @var list<array{entry: string, metadata: array<string, mixed>}> */
    private array $entries = [];

    /** @param array<string, mixed> $metadata */
    public function record(string $entry, array $metadata = []): void
    {
        if ($entry === '') {
            throw new \InvalidArgumentException('Ledger entries cannot be empty.');
        }

        $this->entries[] = ['entry' => $entry, 'metadata' => $metadata];
    }

    /** @return list<array{entry: string, metadata: array<string, mixed>}> */
    public function entries(): array
    {
        return $this->entries;
    }

    public function provide(SteeringContext $context, string $key = 'ledger'): SteeringContext
    {
        $context->set($key, $this->entries);

        return $context;
    }
}
