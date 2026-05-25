<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Hooks\HookOrder;
use Strands\Hooks\HookRegistry;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Tests\Fixtures\Hooks\AfterRegistryEvent;
use Strands\Tests\Fixtures\Hooks\RegistryBeforeEvent;
use Strands\Tests\Fixtures\Hooks\RegistryReverseEvent;
use Strands\Tests\Fixtures\Hooks\RegistryTestHookProvider;

final class HookRegistryTest extends TestCase
{
    public function testDispatchUsesOrderAndRegistrationSequenceForBeforeEvents(): void
    {
        $registry = new HookRegistry();
        $calls = [];

        $registry->add(RegistryBeforeEvent::class, static function () use (
            &$calls,
        ): void {
            $calls[] = "default-1";
        });
        $remove = $registry->add(
            RegistryBeforeEvent::class,
            static function () use (&$calls): void {
                $calls[] = "removed";
            },
        );
        $registry->add(
            RegistryBeforeEvent::class,
            static function () use (&$calls): void {
                $calls[] = "last";
            },
            HookOrder::SDK_LAST,
        );
        $registry->addCallback(
            RegistryBeforeEvent::class,
            static function () use (&$calls): void {
                $calls[] = "first";
            },
            HookOrder::SDK_FIRST,
        );
        $registry->addProvider(new RegistryTestHookProvider($calls));
        $registry->add(RegistryBeforeEvent::class, static function () use (
            &$calls,
        ): void {
            $calls[] = "default-2";
        });
        $remove();

        self::assertSame([], $registry->dispatch(new RegistryBeforeEvent()));
        self::assertSame(
            ["first", "default-1", "provider", "default-2", "last"],
            $calls,
        );
    }

    public function testAfterNamedEventsReverseCallbacksWithinOrderGroups(): void
    {
        $registry = new HookRegistry();
        $calls = [];

        $registry->add(AfterRegistryEvent::class, static function () use (
            &$calls,
        ): void {
            $calls[] = "default-1";
        });
        $registry->add(
            AfterRegistryEvent::class,
            static function () use (&$calls): void {
                $calls[] = "first-1";
            },
            HookOrder::SDK_FIRST,
        );
        $registry->add(AfterRegistryEvent::class, static function () use (
            &$calls,
        ): void {
            $calls[] = "default-2";
        });
        $registry->add(
            AfterRegistryEvent::class,
            static function () use (&$calls): void {
                $calls[] = "first-2";
            },
            HookOrder::SDK_FIRST,
        );
        $registry->add(
            AfterRegistryEvent::class,
            static function () use (&$calls): void {
                $calls[] = "last";
            },
            HookOrder::SDK_LAST,
        );

        $registry->dispatch(new AfterRegistryEvent());

        self::assertSame(
            ["first-2", "first-1", "default-2", "default-1", "last"],
            $calls,
        );
    }

    public function testHookEventCanRequestReverseCallbacksWithoutAfterName(): void
    {
        $registry = new HookRegistry();
        $calls = [];

        $registry->add(RegistryReverseEvent::class, static function () use (
            &$calls,
        ): void {
            $calls[] = "one";
        });
        $registry->add(RegistryReverseEvent::class, static function () use (
            &$calls,
        ): void {
            $calls[] = "two";
        });

        $registry->dispatch(new RegistryReverseEvent());

        self::assertSame(["two", "one"], $calls);
    }

    public function testDispatchAggregatesUniqueInterrupts(): void
    {
        $registry = new HookRegistry();
        $registry->add(RegistryBeforeEvent::class, static function (): void {
            throw new InterruptException(
                new Interrupt("id-1", "approval", ["step" => 1]),
            );
        });
        $registry->add(RegistryBeforeEvent::class, static function (): void {
            throw new InterruptException(new Interrupt("id-2", "confirmation"));
        });

        $interrupts = $registry->dispatch(new RegistryBeforeEvent());

        self::assertCount(2, $interrupts);
        self::assertSame("approval", $interrupts[0]->name);
        self::assertSame(["step" => 1], $interrupts[0]->reason);
        self::assertSame("confirmation", $interrupts[1]->name);
    }

    public function testDispatchRejectsDuplicateInterruptNames(): void
    {
        $registry = new HookRegistry();
        $registry->add(RegistryBeforeEvent::class, static function (): void {
            throw new InterruptException(new Interrupt("id-1", "approval"));
        });
        $registry->add(RegistryBeforeEvent::class, static function (): void {
            throw new InterruptException(new Interrupt("id-2", "approval"));
        });

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(
            'Interrupt name "approval" was raised more than once.',
        );

        $registry->dispatch(new RegistryBeforeEvent());
    }
}
