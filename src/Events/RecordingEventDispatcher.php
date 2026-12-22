<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Events;

use PHPUnit\Framework\Assert;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * A PSR-14 dispatcher that records every event and, when given, forwards it to the real dispatcher (for example
 * the official GouveaTech EventDispatcher), so listeners still run. Without a delegate, events are only recorded:
 * a convenient way to keep listeners that talk to the outside world from running in a test.
 */
final class RecordingEventDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    private array $events = [];

    public function __construct(private readonly ?EventDispatcherInterface $delegate = null)
    {
    }

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $this->delegate?->dispatch($event) ?? $event;
    }

    /**
     * @template TEvent of object
     * @param class-string<TEvent> $class
     * @param (callable(TEvent): bool)|null $filter
     * @return list<TEvent>
     */
    public function dispatched(string $class, ?callable $filter = null): array
    {
        $matching = [];
        foreach ($this->events as $event) {
            if ($event instanceof $class && ($filter === null || $filter($event))) {
                $matching[] = $event;
            }
        }

        return $matching;
    }

    /** @return list<object> */
    public function all(): array
    {
        return $this->events;
    }

    /**
     * @template TEvent of object
     * @param class-string<TEvent> $class
     * @param (callable(TEvent): bool)|null $filter
     */
    public function assertDispatched(string $class, ?callable $filter = null, ?int $times = null): void
    {
        $count = count($this->dispatched($class, $filter));
        if ($times === null) {
            Assert::assertGreaterThan(0, $count, sprintf('No %s event was dispatched.', $class));

            return;
        }
        Assert::assertSame($times, $count, sprintf('%s was dispatched %d time(s), expected %d.', $class, $count, $times));
    }

    /** @param class-string $class */
    public function assertNotDispatched(string $class): void
    {
        Assert::assertSame(0, count($this->dispatched($class)), sprintf('%s was dispatched.', $class));
    }

    public function assertNothingDispatched(): void
    {
        Assert::assertSame([], array_map(static fn (object $event): string => $event::class, $this->events), 'Events were dispatched.');
    }
}
