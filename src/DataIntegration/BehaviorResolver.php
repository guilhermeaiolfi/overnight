<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use LogicException;
use ON\Auth\Action;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry as BaseRegistry;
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

	/** @param class-string<RegistryBehavior> $behavior */
	public static function hasOnRegistry(BaseRegistry $registry, string $behavior): bool
	{
		return isset($registry->metadata('overnight.registryBehaviors')[$behavior]);
	}

	public function operationFor(CollectionInterface $collection, UnitEnum $permission): ?Action
	{
		if ($permission instanceof Action) {
			return null;
		}

		$operation = null;
		foreach ($this->forRegistry($collection->getRegistry()) as [$handler, $options]) {
			$candidate = $handler->operationFor($collection, $permission, $options);
			if ($candidate === null) {
				continue;
			}
			if ($operation !== null) {
				throw new LogicException("Multiple behaviors claim '$permission->name' on '{$collection->getName()}'.");
			}
			$operation = $candidate;
		}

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
		foreach (array_reverse($this->forRegistry($context->collection->getRegistry())) as [$handler, $options]) {
			$next = static fn (): mixed => $handler->handle($context, $next, $options);
		}

		return $next();
	}

	/** @return list<array{RegistryBehavior, array<string, mixed>}> */
	public function forRegistry(BaseRegistry $registry): array
	{
		$handlers = [];
		foreach ($registry->metadata('overnight.registryBehaviors') ?? [] as $class => $options) {
			$handlers[] = [$this->container->get($class), $options];
		}

		return $handlers;
	}

	/** @return list<array{Behavior, array<string, mixed>}> */
	public function forCollection(CollectionInterface $collection): array
	{
		$handlers = [];
		foreach ($collection->metadata('overnight.behaviors') ?? [] as $class => $options) {
			$handlers[] = [$this->container->get($class), $options];
		}

		return $handlers;
	}
}
