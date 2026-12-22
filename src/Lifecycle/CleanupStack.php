<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Lifecycle;

use Closure;
use GouveaTech\Testing\Exception\CleanupFailedException;
use Throwable;

/**
 * Deterministic per-test cleanup. Callbacks run in reverse registration order (last acquired, first released),
 * every callback runs even when an earlier one fails, and the stack is empty afterwards, so it can never leak into
 * the next test. A callback registered while the stack is running runs in the same pass.
 */
final class CleanupStack
{
    /** @var list<array{Closure(): mixed, string}> */
    private array $callbacks = [];

    private bool $running = false;

    /** @param callable(): mixed $callback */
    public function defer(callable $callback, string $label = ''): void
    {
        $this->callbacks[] = [Closure::fromCallable($callback), $label];
    }

    public function count(): int
    {
        return count($this->callbacks);
    }

    public function isEmpty(): bool
    {
        return $this->callbacks === [];
    }

    /**
     * Run every pending callback. Throws one CleanupFailedException listing every failure; `$testFailure`
     * (the test's own exception, if any) is chained so a cleanup failure never hides why the test failed.
     */
    public function run(?Throwable $testFailure = null): void
    {
        if ($this->running) {
            return;
        }

        $this->running = true;
        $failures = [];
        try {
            while ($this->callbacks !== []) {
                [$callback, $label] = array_pop($this->callbacks);
                try {
                    $callback();
                } catch (Throwable $failure) {
                    $failures[] = $label === ''
                        ? $failure
                        : new \RuntimeException(sprintf('Cleanup "%s" failed: %s', $label, $failure->getMessage()), 0, $failure);
                }
            }
        } finally {
            $this->running = false;
        }

        if ($failures !== []) {
            throw new CleanupFailedException($failures, $testFailure);
        }
    }

    /**
     * Run `$operation` and then the cleanup, in every exit path. When both fail, the cleanup exception carries the
     * operation's exception as its previous one.
     *
     * @template TResult
     * @param callable(self): TResult $operation
     * @return TResult
     */
    public function guard(callable $operation): mixed
    {
        try {
            $result = $operation($this);
        } catch (Throwable $failure) {
            $this->run($failure);

            throw $failure;
        }
        $this->run();

        return $result;
    }
}
