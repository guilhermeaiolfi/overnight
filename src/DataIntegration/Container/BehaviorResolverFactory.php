<?php

declare(strict_types=1);

namespace ON\DataIntegration\Container;

use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Support\ServiceResolverInterface;
use Psr\Container\ContainerInterface;

/**
 * Builds the shared {@see BehaviorResolver} backed by the same {@see ServiceResolverInterface}
 * used during definition compilation and runtime execution.
 */
final class BehaviorResolverFactory
{
	public function __invoke(ContainerInterface $container): BehaviorResolver
	{
		return new BehaviorResolver($container->get(ServiceResolverInterface::class));
	}
}
