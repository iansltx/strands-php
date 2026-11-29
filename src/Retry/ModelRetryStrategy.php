<?php

declare(strict_types=1);

namespace Strands\Retry;

use Amp\CancelledException;
use Strands\Agent\CancellationSignal;
use Strands\Exceptions\MaxTokensException;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\HookOrder;
use Strands\Hooks\HookProvider;
use Strands\Hooks\HookRegistry;
use Strands\Models\ModelStreamEvent;
use Strands\Runtime\CancellationBridge;

use function Amp\delay;

class ModelRetryStrategy implements HookProvider
{
    /** @var (\Closure(int): void)|null */
    private readonly ?\Closure $sleep;

    private readonly bool $usesBuiltInWait;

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
        $this->sleep = $sleep === null ? null : \Closure::fromCallable($sleep);
        $this->usesBuiltInWait = $sleep === null
            && (new \ReflectionMethod($this, 'waitBeforeRetry'))->getDeclaringClass()->getName() === self::class;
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

        $signal = $event->agent->currentCancellationSignal();
        if (!$signal?->isCancelled()) {
            if ($this->usesBuiltInWait && $signal !== null) {
                $this->waitForDelay($event->attemptCount, $signal);
            } else {
                $this->waitBeforeRetry($event->attemptCount);
            }
        }
        // The agent checks cancellation before starting the next model attempt.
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
        if ($sleep !== null) {
            $sleep($this->delayMs($attempt));
        } else {
            $this->waitForDelay($attempt);
        }
    }

    private function waitForDelay(int $attempt, ?CancellationSignal $signal = null): void
    {
        $delay = $this->delayMs($attempt);
        if ($delay <= 0) {
            return;
        }
        $bridge = $signal === null ? null : new CancellationBridge($signal);
        try {
            delay($delay / 1_000, cancellation: $bridge?->cancellation());
        } catch (CancelledException $exception) {
            if (!$signal?->isCancelled()) {
                throw $exception;
            }
        } finally {
            $bridge?->close();
        }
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
