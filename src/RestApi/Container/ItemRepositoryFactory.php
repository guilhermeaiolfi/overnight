<?php

declare(strict_types=1);

namespace ON\RestApi\Container;

use ON\Data\DataRuntime;
use ON\Data\Definition\Registry;
use ON\DB\DatabaseManager;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\Repository\ItemRepository;
use ON\RestApi\RestApiConfig;
use Psr\Container\ContainerInterface;
use Throwable;

class ItemRepositoryFactory
{
	public function __invoke(ContainerInterface $container): ItemRepository
	{
		$config = $container->get(RestApiConfig::class);
		$registry = $container->get(Registry::class);

		if (! $container->has(DatabaseManager::class)) {
			throw RestApiError::serviceUnavailable();
		}

		$manager = $container->get(DatabaseManager::class);
		$databaseName = $config->get('database');
		if (! is_string($databaseName) || $databaseName === '') {
			$databaseName = null;
		}

		try {
			$manager->getDatabase($databaseName);
		} catch (Throwable) {
			throw RestApiError::serviceUnavailable();
		}

		return new ItemRepository(
			$registry,
			$container->get(DataRuntime::class),
		);
	}
}
