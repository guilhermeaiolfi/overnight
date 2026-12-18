<?php

declare(strict_types=1);

namespace ON\DataIntegration\Container;

use ON\Data\Policy\PolicyResolver;
use ON\Data\Support\ServiceResolverInterface;
use Psr\Container\ContainerInterface;

final class PolicyResolverFactory
{
	public function __invoke(ContainerInterface $container): PolicyResolver
	{
		return new PolicyResolver($container->get(ServiceResolverInterface::class));
	}
}
