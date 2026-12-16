<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Support;

use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Records every dispatched event and, when a listener is registered for its class, hands the
 * event to that listener first so a test can mutate it (set an admission response, allow an argument,
 * add a cache-key part) exactly the way a real listener would.
 */
final class RecordingEventDispatcher implements EventDispatcherInterface
{
    /**
     * @var list<object>
     */
    private array $events = [];

    /**
     * @var array<class-string, list<callable>>
     */
    private array $listeners = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        foreach ($this->listeners[$event::class] ?? [] as $listener) {
            $listener($event);
        }

        return $event;
    }

    /**
     * @param class-string $eventClass
     */
    public function listen(string $eventClass, callable $listener): void
    {
        $this->listeners[$eventClass][] = $listener;
    }

    /**
     * @return list<object>
     */
    public function events(): array
    {
        return $this->events;
    }

    /**
     * @param class-string $eventClass
     * @return list<object>
     */
    public function eventsOf(string $eventClass): array
    {
        return array_values(array_filter($this->events, static fn (object $event): bool => $event instanceof $eventClass));
    }

    /**
     * @param class-string $eventClass
     */
    public function wasDispatched(string $eventClass): bool
    {
        return $this->eventsOf($eventClass) !== [];
    }
}
