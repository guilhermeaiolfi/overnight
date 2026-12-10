<?php

declare(strict_types=1);

namespace Tests\ON\Event;

use ON\Event\EventDispatcher;
use ON\Event\NamedEvent;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\StoppableEventInterface;

final class SampleStoppableEvent implements StoppableEventInterface
{
	private bool $stopped = false;

	public function stopPropagation(): void
	{
		$this->stopped = true;
	}

	public function isPropagationStopped(): bool
	{
		return $this->stopped;
	}
}

final class WildcardListenerRegistryTest extends TestCase
{
	public function testSupportsCatchAllPrefixSuffixAndNamespaceWildcards(): void
	{
		$dispatcher = new EventDispatcher();
		$calls = [];

		$dispatcher->on('*', static function (object $event) use (&$calls): void {
			$calls[] = 'all:' . ($event instanceof NamedEvent ? $event->eventName() : $event::class);
		});
		$dispatcher->on('order.*', static function (NamedEvent $event) use (&$calls): void {
			$calls[] = 'prefix:' . $event->eventName();
		});
		$dispatcher->on('*.created', static function (NamedEvent $event) use (&$calls): void {
			$calls[] = 'suffix:' . $event->eventName();
		});
		$dispatcher->on('Tests\\ON\\Event\\*', static function (object $event) use (&$calls): void {
			$calls[] = 'ns:' . $event::class;
		});

		$dispatcher->dispatch(new NamedEvent('order.created'));
		$dispatcher->dispatch(new NamedEvent('invoice.created'));
		$dispatcher->dispatch(new SampleStoppableEvent());

		$this->assertSame([
			'all:order.created',
			'prefix:order.created',
			'suffix:order.created',
			'all:invoice.created',
			'suffix:invoice.created',
			'all:' . SampleStoppableEvent::class,
			'ns:' . SampleStoppableEvent::class,
		], $calls);
	}

	public function testMergesAndSortsPrioritiesAcrossExactAndWildcardListeners(): void
	{
		$dispatcher = new EventDispatcher();
		$order = [];

		$dispatcher->on('order.*', static function () use (&$order): void {
			$order[] = 'wildcard-low';
		}, priority: -50);

		$dispatcher->on('order.placed', static function () use (&$order): void {
			$order[] = 'exact-normal-1';
		}, priority: 0);

		$dispatcher->on('*', static function () use (&$order): void {
			$order[] = 'wildcard-normal-2';
		}, priority: 0);

		$dispatcher->on('order.placed', static function () use (&$order): void {
			$order[] = 'exact-normal-3';
		}, priority: 0);

		$dispatcher->on('*', static function () use (&$order): void {
			$order[] = 'wildcard-high';
		}, priority: 100);

		$dispatcher->on('order.placed', static function () use (&$order): void {
			$order[] = 'exact-highest';
		}, priority: 200);

		$dispatcher->dispatch(new NamedEvent('order.placed'));

		$this->assertSame([
			'exact-highest',
			'wildcard-high',
			'exact-normal-1',
			'wildcard-normal-2',
			'exact-normal-3',
			'wildcard-low',
		], $order);
	}

	public function testNumericEventNamesAreMatchedAsStrings(): void
	{
		$dispatcher = new EventDispatcher();
		$calls = [];
		$dispatcher->on('42', static function (NamedEvent $event) use (&$calls): void {
			$calls[] = $event->eventName();
		});

		$dispatcher->dispatch(new NamedEvent('other'));
		$dispatcher->dispatch(new NamedEvent('42'));

		$this->assertSame(['42'], $calls);
	}

	public function testOnceFiresOnlyOnceAndIsNotConsumedWhenPropagationStopsEarly(): void
	{
		$dispatcher = new EventDispatcher();
		$calls = [];
		$shouldStop = true;

		$dispatcher->on(SampleStoppableEvent::class, static function (SampleStoppableEvent $event) use (&$shouldStop, &$calls): void {
			$calls[] = 'stopper';
			if ($shouldStop) {
				$event->stopPropagation();
			}
		}, priority: 10);

		$dispatcher->once(SampleStoppableEvent::class, static function () use (&$calls): void {
			$calls[] = 'once-exact';
		}, priority: 0);

		$dispatcher->once('*', static function () use (&$calls): void {
			$calls[] = 'once-wildcard';
		}, priority: -5);

		// First dispatch stops early; neither once listener should fire or be discarded
		$dispatcher->dispatch(new SampleStoppableEvent());
		$this->assertSame(['stopper'], $calls);

		// Second dispatch allows propagation; both once listeners run
		$shouldStop = false;
		$dispatcher->dispatch(new SampleStoppableEvent());
		$this->assertSame(['stopper', 'stopper', 'once-exact', 'once-wildcard'], $calls);

		// Third dispatch sees both once listeners removed
		$dispatcher->dispatch(new SampleStoppableEvent());
		$this->assertSame(['stopper', 'stopper', 'once-exact', 'once-wildcard', 'stopper'], $calls);
	}

	public function testOffRemovesSpecificOrAllListenersIncludingOnce(): void
	{
		$dispatcher = new EventDispatcher();
		$calls = [];

		$kept = static function () use (&$calls): void {
			$calls[] = 'kept';
		};
		$removed = static function () use (&$calls): void {
			$calls[] = 'removed';
		};
		$removedOnce = static function () use (&$calls): void {
			$calls[] = 'removed-once';
		};

		$dispatcher->on('task.*', $kept);
		$dispatcher->on('task.*', $removed);
		$dispatcher->once('task.run', $removedOnce);

		$dispatcher->off('task.*', $removed);
		$dispatcher->off('task.run', $removedOnce);
		$dispatcher->dispatch(new NamedEvent('task.run'));

		$this->assertSame(['kept'], $calls);

		$dispatcher->off('task.*');
		$dispatcher->dispatch(new NamedEvent('task.run'));

		$this->assertSame(['kept'], $calls);
	}

	public function testOffDuringDispatchRemovesOnceListenerFromSubsequentDispatches(): void
	{
		$dispatcher = new EventDispatcher();
		$calls = 0;
		$dispatcher->on('task.run', static function () use ($dispatcher): void {
			$dispatcher->off('task.*');
		}, priority: 10);
		$dispatcher->once('task.*', static function () use (&$calls): void {
			++$calls;
		});

		$dispatcher->dispatch(new NamedEvent('task.run'));
		$dispatcher->dispatch(new NamedEvent('task.run'));

		$this->assertSame(1, $calls);
	}
}
