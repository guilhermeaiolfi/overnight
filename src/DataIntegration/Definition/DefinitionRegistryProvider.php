<?php

declare(strict_types=1);

namespace ON\DataIntegration\Definition;

use ON\Application;
use ON\Data\Definition\Registry;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use Psr\Container\ContainerInterface;

final class DefinitionRegistryProvider
{
	public function __invoke(ContainerInterface $container): Registry
	{
		$app = $container->get(Application::class);
		$cache = $container->get(DefinitionCache::class);

		if (! $app->isDebug() && $cache->exists()) {
			return new Registry($cache->load());
		}

		return $this->build($container, $app->isDebug() ? null : $cache);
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
		$registry = new Registry();
		$event = new DataDefinitionConfigureEvent($registry);
		$container->get(Application::class)->init()->emit($event);
		$event->hooks->compile($registry, $container);

		$definitions = $registry->all();
		$cache?->write($definitions);

		return new Registry($definitions);
	}
}
