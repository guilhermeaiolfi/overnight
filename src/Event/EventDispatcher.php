<?php

declare(strict_types=1);

namespace ON\Event;

use League\Event\EventDispatcher as LeagueEventDispatcher;
use League\Event\ListenerPriority;
use Psr\EventDispatcher\ListenerProviderInterface;

class EventDispatcher extends LeagueEventDispatcher
{
	public function __construct(?ListenerProviderInterface $listenerProvider = null)
	{
		parent::__construct($listenerProvider ?? new WildcardListenerRegistry());
	}

	public function once(string $event, callable $listener, int $priority = ListenerPriority::NORMAL): void
	{
		$this->subscribeOnceTo($event, $listener, $priority);
	}

	public function on(string $event, callable $listener, int $priority = ListenerPriority::NORMAL): void
	{
		$this->subscribeTo($event, $listener, $priority);
	}

	public function off(string $event, ?callable $listener = null): void
	{
		if ($this->listenerProvider instanceof WildcardListenerRegistry) {
			$this->listenerProvider->unsubscribe($event, $listener);
		}
	}
}
