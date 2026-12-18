<?php

declare(strict_types=1);

namespace ON\DataIntegration\Container;

use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use Psr\Container\ContainerInterface;

final class PolicyGateFactory
{
	public function __invoke(ContainerInterface $container): PolicyGate
	{
		return new PolicyGate($container->get(PolicyResolver::class));
	}
}
