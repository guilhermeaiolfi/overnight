<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use LogicException;
use ON\Auth\Action;
use ON\Data\Definition\Collection\CollectionInterface;
use Psr\Container\ContainerInterface;
use UnitEnum;

final readonly class BehaviorResolver
{
	public function __construct(private ContainerInterface $container)
	{
	}

	/** @param class-string<Behavior> $behavior */
	public static function has(CollectionInterface $collection, string $behavior): bool
	{
		return isset($collection->metadata('overnight.behaviors')[$behavior]);
	}

	public function operationFor(CollectionInterface $collection, UnitEnum $permission): ?Action
	{
		if ($permission instanceof Action) {
			return null;
		}

		$operation = null;
		foreach ($this->forCollection($collection) as [$handler, $options]) {
			$candidate = $handler->operationFor($permission, $options);
			if ($candidate === null) {
				continue;
			}
			if ($operation !== null) {
				throw new LogicException("Multiple behaviors claim '$permission->name' on '{$collection->getName()}'.");
			}
			$operation = $candidate;
		}

		return $operation;
	}

	/**
	 * Execute the ordered behavior handle() middleware pipeline for the context's collection.
	 *
	 * @template T
	 * @param Closure(): T $next
	 * @return T
	 */
	public function run(OperationContext $context, Closure $next): mixed
	{
		foreach (array_reverse($this->forCollection($context->collection)) as [$handler, $options]) {
			$next = static fn (): mixed => $handler->handle($context, $next, $options);
		}

		return $next();
	}

	/** @return list<array{Behavior, array}> */
	public function forCollection(CollectionInterface $collection): array
	{
		$handlers = [];
		foreach ($collection->metadata('overnight.behaviors') ?? [] as $class => $options) {
			$handlers[] = [$this->container->get($class), $options];
		}

		return $handlers;
	}
}
