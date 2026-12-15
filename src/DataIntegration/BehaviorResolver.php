<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Data\Definition\Collection\CollectionInterface;
use Psr\Container\ContainerInterface;

final readonly class BehaviorResolver
{
	public function __construct(private ContainerInterface $container)
	{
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
