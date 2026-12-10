<?php

declare(strict_types=1);

namespace ON\Testing\Event;

use function array_map;
use function class_exists;
use function count;
use function implode;
use function interface_exists;
use League\Event\HasEventName;
use ON\Event\EventDispatcher;
use ON\Event\WildcardListenerRegistry;
use PHPUnit\Framework\Assert;
use RuntimeException;
use function sprintf;
use function str_contains;

final class EventRecorder
{
	/** @var list<object> */
	private array $events = [];

	private ?TestingEventDispatcher $dispatcher = null;

	public function wrap(EventDispatcher $dispatcher): TestingEventDispatcher
	{
		$wrapped = $dispatcher instanceof TestingEventDispatcher
			? $dispatcher
			: new TestingEventDispatcher($dispatcher, $this);

		return $this->dispatcher = $wrapped;
	}

	public function record(object $event): void
	{
		$this->events[] = $event;
	}

	/**
	 * @return list<object>
	 */
	public function all(): array
	{
		return $this->events;
	}

	/**
	 * @param ?callable(object): bool $filter
	 * @return list<object>
	 */
	public function dispatched(string $event, ?callable $filter = null): array
	{
		$matched = [];
		$isWildcard = str_contains($event, '*');
		$isType = ! $isWildcard && (class_exists($event) || interface_exists($event));

		foreach ($this->events as $dispatched) {
			$eventName = $dispatched instanceof HasEventName ? $dispatched->eventName() : null;
			$eventClass = $dispatched::class;

			if ($isWildcard) {
				$matchesEvent = ($eventName !== null && WildcardListenerRegistry::matchesPattern($event, $eventName))
					|| WildcardListenerRegistry::matchesPattern($event, $eventClass);
			} else {
				$matchesEvent = $eventClass === $event
					|| ($eventName !== null && $eventName === $event)
					|| ($isType && $dispatched instanceof $event);
			}

			if (! $matchesEvent) {
				continue;
			}

			if ($filter !== null && $filter($dispatched) !== true) {
				continue;
			}

			$matched[] = $dispatched;
		}

		return $matched;
	}

	public function clear(): void
	{
		$this->events = [];
	}

	/**
	 * Suppress listeners on the decorated EventDispatcher while still recording dispatched events.
	 *
	 * @param list<string> $events Empty list suppresses all listeners; non-empty suppresses matching events or wildcard patterns.
	 */
	public function fake(array $events = []): self
	{
		if ($this->dispatcher === null) {
			throw new RuntimeException('EventRecorder has not wrapped an EventDispatcher.');
		}

		$this->dispatcher->suppress($events);

		return $this;
	}

	public function restore(): self
	{
		$this->dispatcher?->suppress(null);

		return $this;
	}

	/**
	 * @param ?callable(object): bool $filter
	 */
	public function assertDispatched(string $event, ?callable $filter = null): self
	{
		$matched = $this->dispatched($event, $filter);
		Assert::assertNotEmpty(
			$matched,
			sprintf(
				"Expected event '%s' to be dispatched, but it was not. Dispatched events:\n%s",
				$event,
				$this->formatDispatchedEvents()
			)
		);

		return $this;
	}

	/**
	 * @param ?callable(object): bool $filter
	 */
	public function assertDispatchedTimes(string $event, int $times, ?callable $filter = null): self
	{
		$actual = count($this->dispatched($event, $filter));
		Assert::assertSame(
			$times,
			$actual,
			sprintf(
				"Expected event '%s' to be dispatched %d time(s), but was dispatched %d time(s). Dispatched events:\n%s",
				$event,
				$times,
				$actual,
				$this->formatDispatchedEvents()
			)
		);

		return $this;
	}

	/**
	 * @param ?callable(object): bool $filter
	 */
	public function assertNotDispatched(string $event, ?callable $filter = null): self
	{
		$matched = $this->dispatched($event, $filter);
		Assert::assertSame(
			[],
			$matched,
			sprintf("Expected event '%s' not to be dispatched, but it was dispatched %d time(s).", $event, count($matched))
		);

		return $this;
	}

	public function assertNothingDispatched(): self
	{
		Assert::assertSame(
			[],
			$this->events,
			sprintf(
				"Expected no events to be dispatched, but %d event(s) were dispatched:\n%s",
				count($this->events),
				$this->formatDispatchedEvents()
			)
		);

		return $this;
	}

	private function formatDispatchedEvents(): string
	{
		if ($this->events === []) {
			return '  (none)';
		}

		return implode("\n", array_map(
			static fn (object $event): string => $event instanceof HasEventName
				? sprintf('  - %s (%s)', $event->eventName(), $event::class)
				: sprintf('  - %s', $event::class),
			$this->events
		));
	}
}
