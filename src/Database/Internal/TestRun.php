<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Internal;

use Closure;
use GouveaTech\DataLayer\Connection;
use LogicException;

/**
 * @internal Runs a test callback inside a transaction and keeps its result and whether the transaction was still
 * open when the callback returned.
 *
 * @template TResult
 */
final class TestRun
{
    /** @var Closure(Connection): TResult */
    private Closure $test;

    /** @var list<TResult> */
    private array $result = [];

    private bool $transactionEndedEarly = false;

    /** @param callable(Connection): TResult $test */
    public function __construct(callable $test)
    {
        $this->test = Closure::fromCallable($test);
    }

    public function execute(Connection $connection): void
    {
        $this->result = [($this->test)($connection)];
        $this->transactionEndedEarly = !$connection->inTransaction();
    }

    public function transactionEndedEarly(): bool
    {
        return $this->transactionEndedEarly;
    }

    /** @return TResult */
    public function result(): mixed
    {
        if (!array_key_exists(0, $this->result)) {
            throw new LogicException('The test callback did not complete.');
        }

        return $this->result[0];
    }
}
