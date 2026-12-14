<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\DataIntegration\OperationContext;
use Psr\Container\ContainerInterface;

final readonly class PolicyResolver
{
	public function __construct(private ContainerInterface $container)
	{
	}

	public function forCollection(CollectionInterface $collection): ?CollectionPolicyInterface
	{
		$class = $collection->metadata('overnight.policy');

		return $class === null ? null : $this->container->get($class);
	}

	public function resourcePolicy(): ?ResourcePolicyInterface
	{
		return $this->container->has(ResourcePolicyInterface::class)
			? $this->container->get(ResourcePolicyInterface::class)
			: null;
	}

	/** @return list<string> */
	public function readableFields(OperationContext $operation): array
	{
		$allowed = $this->forCollection($operation->collection)?->readableFields($operation) ?? [];
		$visible = $operation->collection->getVisibleFields();
		foreach ($operation->collection->getRelations() as $relation) {
			$visible[] = $relation->getName();
		}

		return in_array('*', $allowed, true) ? $visible : array_values(array_intersect($visible, $allowed));
	}
}
