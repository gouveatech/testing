<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Multitenant;

use Fiber;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Testing\Exception\StateLeakException;
use Throwable;

/**
 * Explicit tenant contexts for tests, over the official fiber-local TenantScope. Contexts only exist inside the
 * callbacks given to run(); the official scope restores the previous context in every exit path, and
 * assertNoActiveContext() (called by the toolkit's PHPUnit base class after each test) fails when a context
 * survived its test. Fibers the helper starts are tracked, and a Fiber still suspended at the end of the test is a
 * leak, because its tenant context would outlive the test.
 */
final class TenantTestScope
{
    /** @var list<Fiber<mixed, mixed, mixed, mixed>> */
    private array $fibers = [];

    public function __construct(private readonly TenantScope $scope = new TenantScope())
    {
    }

    public function scope(): TenantScope
    {
        return $this->scope;
    }

    public function current(): ?TenantContext
    {
        return $this->scope->current();
    }

    /**
     * @template TResult
     * @param callable(TenantContext): TResult $callback
     * @return TResult
     */
    public function run(TenantContext $context, callable $callback): mixed
    {
        return $this->scope->run($context, $callback);
    }

    /**
     * Start `$callback` in a new Fiber and return it (suspended or terminated). Its tenant contexts are isolated
     * from the caller's by the official TenantScope.
     *
     * @param callable(): mixed $callback
     * @return Fiber<mixed, mixed, mixed, mixed>
     */
    public function startFiber(callable $callback, mixed ...$arguments): Fiber
    {
        $fiber = new Fiber($callback);
        $this->fibers[] = $fiber;
        $fiber->start(...$arguments);

        return $fiber;
    }

    /** Fails when a tenant context is active in the main execution lane or a tracked Fiber is still suspended. */
    public function assertNoActiveContext(): void
    {
        if (Fiber::getCurrent() === null && $this->scope->current() !== null) {
            throw new StateLeakException('A tenant context is still active after the test.');
        }
        foreach ($this->fibers as $fiber) {
            if ($fiber->isStarted() && !$fiber->isTerminated()) {
                throw new StateLeakException('A Fiber started by the test is still suspended; its tenant context would leak.');
            }
        }
    }

    /**
     * Resume every tracked suspended Fiber with `$value` until it finishes, so its finally blocks restore context.
     * Failures from the Fibers are collected and the first one is rethrown after all of them ran.
     */
    public function drainFibers(mixed $value = null, int $maxResumes = 100): void
    {
        $first = null;
        foreach ($this->fibers as $fiber) {
            $resumes = 0;
            while ($fiber->isSuspended() && $resumes++ < $maxResumes) {
                try {
                    $fiber->resume($value);
                } catch (Throwable $failure) {
                    $first ??= $failure;
                    break;
                }
            }
        }
        if ($first !== null) {
            throw $first;
        }
    }
}
