<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Lifecycle;

use GouveaTech\Testing\Exception\CleanupFailedException;
use GouveaTech\Testing\Lifecycle\CleanupStack;
use GouveaTech\Testing\Tests\Support\Throws;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CleanupStackTest extends TestCase
{
    public function testRunsInReverseOrderAndEmpties(): void
    {
        $stack = new CleanupStack();
        $order = [];
        $stack->defer(static function () use (&$order): void { $order[] = 'first'; });
        $stack->defer(static function () use (&$order): void { $order[] = 'second'; });
        self::assertSame(2, $stack->count());
        self::assertFalse($stack->isEmpty());

        $stack->run();
        self::assertSame(['second', 'first'], $order);
        self::assertTrue($stack->isEmpty());
        $stack->run();
        self::assertSame(['second', 'first'], $order, 'Callbacks run once.');
    }

    public function testEveryCallbackRunsAndAllFailuresAreReported(): void
    {
        $stack = new CleanupStack();
        $ran = [];
        $stack->defer(static function () use (&$ran): void { $ran[] = 'a'; throw new RuntimeException('a failed'); }, 'close a');
        $stack->defer(static function () use (&$ran): void { $ran[] = 'b'; });
        $stack->defer(static function () use (&$ran): void { $ran[] = 'c'; throw new LogicException('c failed'); });

        try {
            $stack->run();
            self::fail('Expected a cleanup failure.');
        } catch (CleanupFailedException $failure) {
            self::assertSame(['c', 'b', 'a'], $ran);
            self::assertCount(2, $failure->failures());
            self::assertSame('c failed', $failure->failures()[0]->getMessage());
            self::assertSame('Cleanup "close a" failed: a failed', $failure->failures()[1]->getMessage());
            self::assertStringContainsString('c failed', $failure->getMessage());
            self::assertSame($failure->failures()[0], $failure->getPrevious(), 'Without a test failure, the first cleanup failure is chained.');
        }
        self::assertTrue($stack->isEmpty());
    }

    public function testTheTestFailureIsChainedSoItIsNeverHidden(): void
    {
        $stack = new CleanupStack();
        $stack->defer(static fn () => throw new RuntimeException('cleanup broke'));
        $testFailure = new LogicException('assertion broke');

        try {
            $stack->run($testFailure);
            self::fail('Expected a cleanup failure.');
        } catch (CleanupFailedException $failure) {
            self::assertSame($testFailure, $failure->getPrevious());
        }
    }

    public function testCallbacksDeferredDuringCleanupStillRunAndReentryIsIgnored(): void
    {
        $stack = new CleanupStack();
        $order = [];
        $stack->defer(static function () use (&$order, $stack): void {
            $order[] = 'outer';
            $stack->run();
            $stack->defer(static function () use (&$order): void { $order[] = 'late'; });
        });
        $stack->run();
        self::assertSame(['outer', 'late'], $order);
        self::assertTrue($stack->isEmpty());
    }

    public function testGuardRunsCleanupOnSuccessAndOnFailure(): void
    {
        $stack = new CleanupStack();
        $cleaned = 0;
        $result = $stack->guard(static function (CleanupStack $s) use (&$cleaned): string {
            $s->defer(static function () use (&$cleaned): void { $cleaned++; });

            return 'ok';
        });
        self::assertSame('ok', $result);
        self::assertSame(1, $cleaned);

        try {
            $stack->guard(static function (CleanupStack $s) use (&$cleaned): void {
                $s->defer(static function () use (&$cleaned): void { $cleaned++; });
                Throws::now(new RuntimeException('operation failed'));
            });
            self::fail('Expected the operation failure.');
        } catch (RuntimeException $failure) {
            self::assertSame('operation failed', $failure->getMessage());
        }
        self::assertSame(2, $cleaned);
    }

    public function testGuardChainsTheOperationFailureWhenCleanupAlsoFails(): void
    {
        $stack = new CleanupStack();
        try {
            $stack->guard(static function (CleanupStack $s): void {
                $s->defer(static fn () => throw new RuntimeException('cleanup failed'));
                Throws::now(new LogicException('operation failed'));
            });
            self::fail('Expected a cleanup failure.');
        } catch (CleanupFailedException $failure) {
            self::assertInstanceOf(LogicException::class, $failure->getPrevious());
            self::assertSame('operation failed', $failure->getPrevious()->getMessage());
        }
    }
}
