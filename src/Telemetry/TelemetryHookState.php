<?php

declare(strict_types=1);

namespace Strands\Telemetry;

/** One invocation's spans and execution-local activation handles. */
final class TelemetryHookState
{
    /** @var array<string, Span> */
    public array $spans = [];

    /** @var array<string, TelemetryScope> */
    private array $scopes = [];

    public function __construct(public readonly ?self $parent = null)
    {
    }

    public function start(string $key, ContextualSpan $span): void
    {
        $this->finish($key);
        $this->spans[$key] = $span;
        $this->scopes[$key] = $span->activate();
    }

    public function finish(string $key): void
    {
        try {
            ($this->spans[$key] ?? null)?->end();
        } finally {
            ($this->scopes[$key] ?? null)?->detach();
            unset($this->spans[$key], $this->scopes[$key]);
        }
    }

    public function detach(): void
    {
        foreach ($this->scopes as $scope) {
            $scope->detach();
        }
        $this->scopes = [];
        CurrentContext::current();
    }
}
