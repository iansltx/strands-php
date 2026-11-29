<?php

declare(strict_types=1);

namespace Strands\BackgroundTasks;

use Strands\Tools\Tool;
use Strands\Tools\ToolName;

final readonly class BackgroundTasksConfig
{
    /** @var array<string, 'agentic'|'always'|'never'> */
    private array $policy;

    /**
     * @param list<Tool|string>|null $agentic
     * @param list<Tool|string> $always
     * @param list<Tool|string> $never
     */
    public function __construct(
        public string $manageToolName = 'strands_manage_background_task',
        public bool $waitForCompletion = true,
        ?array $agentic = null,
        array $always = [],
        array $never = [],
        public int $maxConcurrency = 4,
        public ?float $timeoutSeconds = null,
    ) {
        ToolName::assertValid($manageToolName);
        if ($maxConcurrency < 1 || ($timeoutSeconds !== null && (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0))) {
            throw new \InvalidArgumentException('Background tasks need positive concurrency and a finite, positive timeout if supplied.');
        }
        $agentic ??= in_array('*', $always, true) || in_array('*', $never, true) ? [] : ['*'];
        $policy = [];
        foreach (['agentic' => $agentic, 'always' => $always, 'never' => $never] as $mode => $tools) {
            foreach ($tools as $tool) {
                $name = $tool instanceof Tool ? $tool->name() : $tool;
                if ($name !== '*') {
                    ToolName::assertValid($name);
                }
                if (isset($policy[$name]) && $policy[$name] !== $mode) {
                    throw new \InvalidArgumentException(sprintf('Background execution policies conflict for tool "%s".', $name));
                }
                $policy[$name] = $mode;
            }
        }
        $this->policy = $policy;
    }

    /** @return 'agentic'|'always'|'never'|null */
    public function mode(string $toolName): ?string
    {
        return $this->policy[$toolName] ?? ($this->policy['*'] ?? null);
    }

    public function explicitlyConfigured(string $name): bool
    {
        return isset($this->policy[$name]);
    }

    public function withAlways(Tool|string $tool): self
    {
        $name = $tool instanceof Tool ? $tool->name() : $tool;
        $policy = array_replace($this->policy, [$name => 'always']);

        return new self(
            $this->manageToolName,
            $this->waitForCompletion,
            array_keys($policy, 'agentic', true),
            array_keys($policy, 'always', true),
            array_keys($policy, 'never', true),
            $this->maxConcurrency,
            $this->timeoutSeconds,
        );
    }
}
