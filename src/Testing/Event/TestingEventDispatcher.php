<?php

declare(strict_types=1);

namespace ON\Testing\Event;

use function class_exists;
use function interface_exists;
use League\Event\HasEventName;
use League\Event\ListenerPriority;
use League\Event\ListenerSubscriber;
use ON\Event\EventDispatcher;
use ON\Event\WildcardListenerRegistry;
use function str_contains;

/**
 * Decorates the application's EventDispatcher during tests to record every
 * dispatched event and optionally suppress real listeners (including wildcards).
 */
final class TestingEventDispatcher extends EventDispatcher
{
	/** @var list<string>|null */
	private ?array $suppressedEvents = null;

	public function __construct(
		private readonly EventDispatcher $inner,
		private readonly EventRecorder $recorder,
	) {
		parent::__construct();
	}

	public function inner(): EventDispatcher
	{
		return $this->inner;
	}

	/**
	 * @param list<string>|null $events null restores normal execution, [] suppresses all events,
	 *                                  non-empty suppresses matching names, classes, interfaces, or wildcard patterns.
	 */
	public function suppress(?array $events): void
	{
		$this->suppressedEvents = $events;
	}

	public function dispatch(object $event): object
	{
		$this->recorder->record($event);

		if ($this->isSuppressed($event)) {
			return $event;
		}

		return $this->inner->dispatch($event);
	}

	public function on(string $event, callable $listener, int $priority = ListenerPriority::NORMAL): void
	{
		$this->inner->on($event, $listener, $priority);
	}

	public function once(string $event, callable $listener, int $priority = ListenerPriority::NORMAL): void
	{
		$this->inner->once($event, $listener, $priority);
	}

	public function off(string $event, ?callable $listener = null): void
	{
		$this->inner->off($event, $listener);
	}

	public function subscribeTo(string $event, callable $listener, int $priority = ListenerPriority::NORMAL): void
	{
		$this->inner->subscribeTo($event, $listener, $priority);
	}

	public function subscribeOnceTo(string $event, callable $listener, int $priority = ListenerPriority::NORMAL): void
	{
		$this->inner->subscribeOnceTo($event, $listener, $priority);
	}

	public function subscribeListenersFrom(ListenerSubscriber $subscriber): void
	{
		$this->inner->subscribeListenersFrom($subscriber);
	}

	private function isSuppressed(object $event): bool
	{
		if ($this->suppressedEvents === null) {
			return false;
		}

		if ($this->suppressedEvents === []) {
			return true;
		}

		$eventName = $event instanceof HasEventName ? $event->eventName() : null;
		$eventClass = $event::class;

		foreach ($this->suppressedEvents as $target) {
			if ($eventName !== null && $eventName === $target) {
				return true;
			}

			if ($eventClass === $target) {
				return true;
			}

			if (str_contains($target, '*')) {
				if (($eventName !== null && WildcardListenerRegistry::matchesPattern($target, $eventName))
					|| WildcardListenerRegistry::matchesPattern($target, $eventClass)) {
					return true;
				}

				continue;
			}

			if ((class_exists($target) || interface_exists($target)) && $event instanceof $target) {
				return true;
			}
		}

		return false;
	}
}
