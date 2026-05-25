<?php

declare(strict_types=1);

namespace Strands\Retry;

use Strands\Exceptions\MaxTokensException;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\HookOrder;
use Strands\Hooks\HookProvider;
use Strands\Hooks\HookRegistry;
use Strands\Models\ModelStreamEvent;

class ModelRetryStrategy implements HookProvider
{
    /** @var \Closure(int): void */
    private \Closure $sleep;

    /** @var \Closure(\Throwable, int): bool */
    private \Closure $retryWhen;

    /**
     * @param callable(int): void|null $sleep
     * @param callable(\Throwable, int): bool|null $retryWhen
     */
    public function __construct(
        public readonly ExponentialBackoffConfig $config = new ExponentialBackoffConfig(),
        ?callable $sleep = null,
        ?callable $retryWhen = null,
    ) {
        $this->sleep = \Closure::fromCallable(
            $sleep ??
                static function (int $delayMs): void {
                    if ($delayMs > 0) {
                        usleep($delayMs * 1_000);
                    }
                },
        );
        $this->retryWhen = \Closure::fromCallable(
            $retryWhen ??
                static fn(\Throwable $exception): bool => !$exception instanceof
                    MaxTokensException,
        );
    }

    public function registerHooks(HookRegistry $registry): void
    {
        $registry->add(
            AfterModelCallEvent::class,
            function (object $event): void {
                if ($event instanceof AfterModelCallEvent) {
                    $this->handleAfterModelCall($event);
                }
            },
            HookOrder::SDK_LAST,
        );
    }

    public function handleAfterModelCall(AfterModelCallEvent $event): void
    {
        if ($event->retry || $event->error === null) {
            return;
        }

        if (!$this->shouldRetry($event->error, $event->attemptCount)) {
            return;
        }

        $this->waitBeforeRetry($event->attemptCount);
        $event->retry = true;
    }

    public function shouldRetry(\Throwable $exception, int $attempt): bool
    {
        if ($attempt >= $this->config->maxAttempts) {
            return false;
        }

        $retryWhen = $this->retryWhen;

        return $retryWhen($exception, $attempt);
    }

    public function delayMs(int $attempt): int
    {
        return $this->config->delayForAttempt($attempt);
    }

    public function waitBeforeRetry(int $attempt): void
    {
        $sleep = $this->sleep;
        $sleep($this->delayMs($attempt));
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function execute(callable $operation): mixed
    {
        $attempt = 1;

        while (true) {
            try {
                return $operation();
            } catch (\Throwable $exception) {
                if (!$this->shouldRetry($exception, $attempt)) {
                    throw $exception;
                }

                $this->waitBeforeRetry($attempt);
                $attempt++;
            }
        }
    }

    /**
     * Retries a model stream by buffering each attempt and yielding only the
     * successful attempt, avoiding duplicate partial events after a retry.
     *
     * @param callable(): iterable<ModelStreamEvent> $streamFactory
     * @return iterable<ModelStreamEvent>
     */
    public function stream(callable $streamFactory): iterable
    {
        $attempt = 1;

        while (true) {
            $buffer = [];

            try {
                foreach ($streamFactory() as $event) {
                    $buffer[] = $event;
                }

                yield from $buffer;

                return;
            } catch (\Throwable $exception) {
                if (!$this->shouldRetry($exception, $attempt)) {
                    throw $exception;
                }

                $this->waitBeforeRetry($attempt);
                $attempt++;
            }
        }
    }
}
