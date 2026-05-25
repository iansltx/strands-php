<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Interrupt\Interrupt;
use Strands\Retry\ExponentialBackoffConfig;

final class RetryInterruptCoverageTest extends TestCase
{
    public function testExponentialBackoffCalculatesDelaysAndCapsAtMaximum(): void
    {
        $config = new ExponentialBackoffConfig(
            maxAttempts: 4,
            initialDelayMs: 10,
            maxDelayMs: 25,
            multiplier: 2.0,
        );

        self::assertSame(10, $config->delayForAttempt(1));
        self::assertSame(20, $config->delayForAttempt(2));
        self::assertSame(25, $config->delayForAttempt(3));
        self::assertSame(25, $config->delayForAttempt(4));
        self::assertSame(
            0,
            (new ExponentialBackoffConfig(initialDelayMs: 0))->delayForAttempt(2),
        );
    }

    public function testExponentialBackoffRejectsInvalidConfigurationAndAttempts(): void
    {
        try {
            new ExponentialBackoffConfig(maxAttempts: 0);
            self::fail("Expected invalid maxAttempts to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "maxAttempts must be at least 1.",
                $exception->getMessage(),
            );
        }

        try {
            new ExponentialBackoffConfig(initialDelayMs: -1);
            self::fail("Expected invalid initialDelayMs to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "initialDelayMs cannot be negative.",
                $exception->getMessage(),
            );
        }

        try {
            new ExponentialBackoffConfig(initialDelayMs: 10, maxDelayMs: 9);
            self::fail("Expected invalid maxDelayMs to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "maxDelayMs must be greater than or equal to initialDelayMs.",
                $exception->getMessage(),
            );
        }

        try {
            new ExponentialBackoffConfig(multiplier: 0.5);
            self::fail("Expected invalid multiplier to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "multiplier must be greater than or equal to 1.0.",
                $exception->getMessage(),
            );
        }

        $config = new ExponentialBackoffConfig();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("attempt must be at least 1.");
        $config->delayForAttempt(0);
    }

    public function testInterruptRoundTripsArraysAndDefaults(): void
    {
        $interrupt = new Interrupt(
            id: "interrupt-1",
            name: "approval",
            reason: ["step" => 1],
            response: ["approved" => true],
        );

        self::assertSame(
            [
                "id" => "interrupt-1",
                "name" => "approval",
                "reason" => ["step" => 1],
                "response" => ["approved" => true],
            ],
            $interrupt->toArray(),
        );
        self::assertSame($interrupt->toArray(), $interrupt->jsonSerialize());

        $hydrated = Interrupt::fromArray([
            "id" => "interrupt-2",
            "name" => "confirm",
            "reason" => "because",
            "response" => null,
        ]);
        self::assertSame("interrupt-2", $hydrated->id);
        self::assertSame("confirm", $hydrated->name);
        self::assertSame("because", $hydrated->reason);
        self::assertNull($hydrated->response);

        $defaulted = Interrupt::fromArray([]);
        self::assertSame("", $defaulted->id);
        self::assertSame("", $defaulted->name);
        self::assertNull($defaulted->reason);
        self::assertNull($defaulted->response);
    }
}
