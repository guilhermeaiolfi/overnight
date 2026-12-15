<?php

declare(strict_types=1);

namespace ON\RestApi\Container;

use ON\Auth\AuthenticationServiceInterface;
use ON\RestApi\Support\RestIdentityResolver;
use Psr\Container\ContainerInterface;

final class RestIdentityResolverFactory
{
	public function __invoke(ContainerInterface $container): RestIdentityResolver
	{
		return new RestIdentityResolver(
			$container->has(AuthenticationServiceInterface::class)
				? $container->get(AuthenticationServiceInterface::class)
				: null,
		);
	}
}
