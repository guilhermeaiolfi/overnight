<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Data\Definition\Collection\CollectionInterface;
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
}
