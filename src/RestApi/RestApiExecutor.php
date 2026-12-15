<?php

declare(strict_types=1);

namespace ON\RestApi;

use ON\Application;
use ON\Container\Executor\ExecutorInterface;
use ON\RestApi\Action\RestActionInterface;
use ON\RestApi\Event\RestApiActivatedEvent;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

final class RestApiExecutor implements RestApiExecutorInterface
{
	private bool $activating = false;
	private bool $initEmitted = false;
	private bool $dispatched = false;
	private ?RestApiActivatedEvent $activationEvent = null;

	public function __construct(
		private readonly ContainerInterface $container,
		private readonly RestApiConfig $config,
		private readonly EventDispatcherInterface $dispatcher,
		private readonly ?Application $app = null,
	) {
	}

	public function execute(string|RestActionInterface $action, array $params = [], mixed $payload = null, ?array $options = null): mixed
	{
		$this->ensureActivated();

		if (is_string($action)) {
			[$actionClass, $registeredOptions] = $this->resolveAction($action);
			if ($registeredOptions !== []) {
				$options = ($options ?? []) + $registeredOptions;
			}
			$action = $this->container->get($actionClass);
		}

		return $this->container->get(ExecutorInterface::class)->execute($action, [
			'params' => $params,
			'payload' => $payload,
			'options' => $options,
		]);
	}

	public function ensureActivated(): void
	{
		if ($this->activating) {
			throw new RuntimeException('REST API cannot execute actions while activation is in progress.');
		}

		if ($this->dispatched) {
			return;
		}

		$this->activating = true;

		try {
			$event = $this->activationEvent ??= new RestApiActivatedEvent(
				$this->container,
				$this->config,
				(string) $this->config->get('endpointUri', '/items'),
			);
			if (! $this->initEmitted) {
				$this->app?->init()->emit($event);
				$this->initEmitted = true;
			}

			$this->dispatcher->dispatch($event);
			$this->dispatched = true;
		} finally {
			$this->activating = false;
		}
	}

	/**
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function resolveAction(string $action): array
	{
		if (class_exists($action)) {
			return [$action, []];
		}

		foreach ($this->config->get('actions', []) as $registeredAction) {
			if (($registeredAction['name'] ?? null) === $action) {
				$registeredOptions = is_array($registeredAction['options'] ?? null) ? $registeredAction['options'] : [];

				return [$registeredAction['action'], $registeredOptions];
			}
		}

		return [$action, []];
	}
}
