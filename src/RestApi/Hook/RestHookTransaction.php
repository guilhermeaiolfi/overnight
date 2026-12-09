<?php

declare(strict_types=1);

namespace ON\RestApi\Hook;

use Closure;

final class RestHookTransaction
{
	/** @var list<RestHook> */
	private array $scheduled = [];

	public function __construct(
		private RestHookDispatcher $dispatcher,
	) {
	}

	/**
	 * @param object|Closure(): ?object $payload
	 */
	public function schedule(string $slot, object $payload, bool $assertAuthorization = false): RestHook
	{
		$hook = new RestHook($slot, $payload, $assertAuthorization);
		$this->scheduled[] = $hook;

		return $hook;
	}

	public function flush(): void
	{
		foreach ($this->scheduled as $hook) {
			$payload = $hook->payload;
			if (is_callable($payload)) {
				$payload = $payload();
			}
			if ($payload === null) {
				continue;
			}

			$this->dispatcher->dispatch($payload->getCollection(), $hook->slot, $payload, $hook->assertAuthorization);
		}

		$this->scheduled = [];
	}

	public function rollback(): void
	{
		$this->scheduled = [];
	}
}
