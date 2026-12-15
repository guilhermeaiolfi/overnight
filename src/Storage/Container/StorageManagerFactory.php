<?php

declare(strict_types=1);

namespace ON\Storage\Container;

use ON\Application;
use ON\Config\ConfigExtension;
use ON\FS\PathRegistry;
use ON\Storage\StorageConfig;
use ON\Storage\StorageManager;
use Psr\Container\ContainerInterface;

final class StorageManagerFactory
{
	public function __invoke(ContainerInterface $container): StorageManager
	{
		$config = null;
		if ($container->has(StorageConfig::class)) {
			$config = $container->get(StorageConfig::class);
		} elseif ($container->has(ConfigExtension::class)) {
			$config = $container->get(ConfigExtension::class)->get(StorageConfig::class);
		} elseif ($container->has(Application::class)) {
			$app = $container->get(Application::class);
			if ($app->hasExtension(ConfigExtension::class)) {
				$config = $app->ext(ConfigExtension::class)->get(StorageConfig::class);
			}
		}

		if (! $config instanceof StorageConfig) {
			$config = (new StorageConfig())->addLocalDisk('local', path: 'var', subpath: 'storage');
		} elseif (! $config->hasAnyDisk()) {
			$config->addLocalDisk('local', path: 'var', subpath: 'storage');
		}

		$paths = $container->has(PathRegistry::class)
			? $container->get(PathRegistry::class)
			: ($container->has(Application::class) ? $container->get(Application::class)->paths : new PathRegistry([]));

		return new StorageManager($config, $paths, $container);
	}
}
