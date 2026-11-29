<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Generator;
use Strands\Exceptions\ToolException;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

use function Amp\delay;

final readonly class SleepTool implements Tool
{
    private FunctionTool $inner;

    /** @param callable(float, ToolContext): void|null $sleep */
    public function __construct(
        float $maxDuration = 60.0,
        string $name = 'sleep',
        ?string $description = null,
        ?callable $sleep = null,
    ) {
        if (!is_finite($maxDuration) || $maxDuration <= 0) {
            throw new \InvalidArgumentException('Maximum sleep duration must be positive and finite.');
        }
        $wait = \Closure::fromCallable($sleep ?? static function (float $seconds, ToolContext $context): void {
            $deadline = hrtime(true) / 1_000_000_000 + $seconds;
            while (true) {
                if ($context->cancellationSignal?->isCancelled() ?? $context->agent->isCancelled()) {
                    throw new ToolException('Sleep cancelled.');
                }
                $remaining = $deadline - hrtime(true) / 1_000_000_000;
                if ($remaining <= 0) {
                    return;
                }
                delay(min($remaining, 0.05));
            }
        });
        $this->inner = new FunctionTool(
            $name,
            $description ?? sprintf('Pause execution for a specified duration in seconds (maximum %s).', $maxDuration),
            ['type' => 'object', 'required' => ['duration'], 'properties' => ['duration' => ['type' => 'number']]],
            static function (array $input, ToolContext $context) use ($wait, $maxDuration): string {
                $duration = $input['duration'] ?? null;
                if ((!is_int($duration) && !is_float($duration)) || !is_finite((float) $duration)) {
                    throw new ToolException('Duration must be a finite number.');
                }
                if ($duration < 0 || $duration > $maxDuration) {
                    throw new ToolException(sprintf('Duration must be between 0 and %s seconds.', $maxDuration));
                }
                $wait((float) $duration, $context);

                return sprintf('Slept for %s seconds', $duration);
            },
        );
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function description(): string
    {
        return $this->inner->description();
    }

    public function spec(): ToolSpec
    {
        return $this->inner->spec();
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        return yield from $this->inner->stream($context);
    }
}
