<?php

declare(strict_types=1);

namespace ON\DataIntegration\Definition;

use ON\Application;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Registry;
use ON\Data\Support\ServiceResolverInterface;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use Psr\Container\ContainerInterface;

final class DefinitionRegistryProvider
{
	public function __invoke(ContainerInterface $container): Registry
	{
		$app = $container->get(Application::class);
		$cache = $app->isDebug() ? null : $container->get(DefinitionCache::class);
		$cached = $cache?->load();
		if ($cached !== null) {
			try {
				return Registry::fromArray($cached);
			} catch (InvalidDefinitionDataException) {
				// A valid cache header can still contain invalid collection data.
			}
		}

		return $this->build($container, $cache);
	}

	public function warm(ContainerInterface $container): Registry
	{
		return $this->build(
			$container,
			$container->get(DefinitionCache::class),
		);
	}

	private function build(ContainerInterface $container, ?DefinitionCache $cache): Registry
	{
		$definitions = new Definitions();
		$event = new DataDefinitionConfigureEvent($definitions);
		$container->get(Application::class)->init()->emit($event);

		// build() already seals the definitions via Registry::fromArray().
		$registry = $definitions->build($container->get(ServiceResolverInterface::class));
		$cache?->write($registry->toArray());

		return $registry;
	}
}
