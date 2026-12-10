<?php

declare(strict_types=1);

namespace ON\Event;

use function class_exists;
use function interface_exists;
use League\Event\HasEventName;
use League\Event\ListenerPriority;
use League\Event\ListenerRegistry;
use League\Event\ListenerSubscriber;
use function preg_match;
use function preg_quote;
use Psr\EventDispatcher\ListenerProviderInterface;
use function str_contains;
use function str_replace;
use function usort;

final class WildcardListenerRegistry implements ListenerRegistry, ListenerProviderInterface
{
	private int $sequence = 0;

	/** @var array<array-key, array<int, array{listener: callable, original: callable, priority: int, order: int}>> */
	private array $listeners = [];

	/** @var array<string, array<int, array{listener: callable, original: callable, priority: int, order: int}>> */
	private array $wildcards = [];

	public function subscribeTo(string $event, callable $listener, int $priority = ListenerPriority::NORMAL): void
	{
		$id = ++$this->sequence;
		$entry = [
			'listener' => $listener,
			'original' => $listener,
			'priority' => $priority,
			'order' => $id,
		];

		if (str_contains($event, '*')) {
			$this->wildcards[$event][$id] = $entry;

			return;
		}

		$this->listeners[$event][$id] = $entry;
	}

	public function subscribeOnceTo(string $event, callable $listener, int $priority = ListenerPriority::NORMAL): void
	{
		$id = ++$this->sequence;
		$isWildcard = str_contains($event, '*');
		$invoked = false;

		$wrapper = function (object $payload) use ($event, $id, $isWildcard, $listener, &$invoked): void {
			if ($invoked) {
				return;
			}
			$invoked = true;

			if ($isWildcard) {
				unset($this->wildcards[$event][$id]);
				if (($this->wildcards[$event] ?? []) === []) {
					unset($this->wildcards[$event]);
				}
			} else {
				unset($this->listeners[$event][$id]);
				if (($this->listeners[$event] ?? []) === []) {
					unset($this->listeners[$event]);
				}
			}

			$listener($payload);
		};

		$entry = [
			'listener' => $wrapper,
			'original' => $listener,
			'priority' => $priority,
			'order' => $id,
		];

		if ($isWildcard) {
			$this->wildcards[$event][$id] = $entry;

			return;
		}

		$this->listeners[$event][$id] = $entry;
	}

	public function unsubscribe(string $event, ?callable $listener = null): void
	{
		if ($listener === null) {
			unset($this->listeners[$event], $this->wildcards[$event]);

			return;
		}

		if (isset($this->listeners[$event])) {
			foreach ($this->listeners[$event] as $id => $entry) {
				if ($entry['original'] === $listener || $entry['listener'] === $listener) {
					unset($this->listeners[$event][$id]);
				}
			}
			if ($this->listeners[$event] === []) {
				unset($this->listeners[$event]);
			}
		}

		if (isset($this->wildcards[$event])) {
			foreach ($this->wildcards[$event] as $id => $entry) {
				if ($entry['original'] === $listener || $entry['listener'] === $listener) {
					unset($this->wildcards[$event][$id]);
				}
			}
			if ($this->wildcards[$event] === []) {
				unset($this->wildcards[$event]);
			}
		}
	}

	public function subscribeListenersFrom(ListenerSubscriber $subscriber): void
	{
		$subscriber->subscribeListeners($this);
	}

	public function getListenersForEvent(object $event): iterable
	{
		$matched = [];
		$eventName = $event instanceof HasEventName ? $event->eventName() : null;
		$eventClass = $event::class;

		foreach ($this->listeners as $key => $entries) {
			$key = (string) $key;
			$isMatch = ($eventName !== null && $eventName === $key)
				|| $eventClass === $key
				|| ((class_exists($key, false) || interface_exists($key, false)) && $event instanceof $key);

			if (! $isMatch) {
				continue;
			}

			foreach ($entries as $entry) {
				$matched[] = $entry;
			}
		}

		if ($this->wildcards !== []) {
			foreach ($this->wildcards as $pattern => $entries) {
				$isMatch = $pattern === '*'
					|| ($eventName !== null && self::matchesPattern($pattern, $eventName))
					|| self::matchesPattern($pattern, $eventClass);

				if (! $isMatch) {
					continue;
				}

				foreach ($entries as $entry) {
					$matched[] = $entry;
				}
			}
		}

		if ($matched === []) {
			return [];
		}

		usort(
			$matched,
			static fn (array $left, array $right): int => [$right['priority'], $left['order']] <=> [$left['priority'], $right['order']]
		);

		$result = [];
		foreach ($matched as $entry) {
			$result[] = $entry['listener'];
		}

		return $result;
	}

	public static function matchesPattern(string $pattern, string $subject): bool
	{
		if ($pattern === '*') {
			return true;
		}

		$quoted = preg_quote($pattern, '/');
		$regex = '/^' . str_replace('\*', '.*', $quoted) . '$/';

		return preg_match($regex, $subject) === 1;
	}
}
