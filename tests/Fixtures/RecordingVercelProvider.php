<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Agent\CancellationSignal;
use Strands\Models\VercelLanguageModel;

final class RecordingVercelProvider implements VercelLanguageModel
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /** @var (\Closure(): iterable<array<string, mixed>>)|null */
    public ?\Closure $onStream = null;

    /** @param list<list<array<string, mixed>>> $responses */
    public function __construct(private readonly string $name = 'example.chat', private array $responses = [])
    {
    }

    public function modelId(): string
    {
        return 'wrapped';
    }

    public function provider(): string
    {
        return $this->name;
    }

    public function doStream(array $options, ?CancellationSignal $cancellation = null): iterable
    {
        $this->calls[] = $options;

        return $this->onStream === null ? (array_shift($this->responses) ?? []) : ($this->onStream)();
    }
}
