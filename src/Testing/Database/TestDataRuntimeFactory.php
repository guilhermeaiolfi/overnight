<?php

declare(strict_types=1);

namespace ON\Testing\Database;

use function in_array;
use ON\Application;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Sql\Dialect\DialectFactory;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Support\ServiceResolverInterface;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\Database\DatabaseManagerConnection;
use ON\DataIntegration\DataExtension;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseManager;
use Psr\Container\ContainerInterface;
use RuntimeException;

final class TestDataRuntimeFactory
{
	public function __invoke(ContainerInterface $container): DataRuntime
	{
		if (! $container->has(DatabaseManager::class)) {
			throw new RuntimeException('DataRuntime requires DatabaseManager.');
		}

		$app = $container->get(Application::class);
		$data = $app->hasExtension('data') ? $app->ext('data') : null;
		$databaseName = $data instanceof DataExtension
			? $data->getDatabaseName()
			: null;
		$cycleDatabaseName = $data instanceof DataExtension
			? $data->getCycleDatabaseName()
			: 'default';

		$inner = new DatabaseManagerConnection(
			$container->get(DatabaseManager::class),
			$databaseName,
			$cycleDatabaseName,
		);
		$initial = $inner->currentConnection();
		$insertReturning = $initial->insertReturningOverride();
		if ($insertReturning === null && in_array($initial->family(), [DatabaseFamily::Sqlite, DatabaseFamily::MariaDB], true)) {
			$insertReturning = DialectFactory::forConnection($initial)->supportsInsertReturning();
		}

		$state = $container->has(TestTransactionState::class)
			? $container->get(TestTransactionState::class)
			: new TestTransactionState();
		$dbConfig = $container->has(DatabaseConfig::class)
			? $container->get(DatabaseConfig::class)
			: null;

		$connection = new TestTransactionConnection(
			$inner,
			$state,
			$databaseName,
			$dbConfig instanceof DatabaseConfig ? $dbConfig : null,
		);
		$gateway = $container->get(ConversionGateway::class);
		$services = $container->has(ServiceResolverInterface::class)
			? $container->get(ServiceResolverInterface::class)
			: new ContainerServiceResolver($container);
		$behaviors = $container->has(BehaviorResolver::class)
			? $container->get(BehaviorResolver::class)
			: new BehaviorResolver($services);

		return (new SqlRuntimeFactory($insertReturning))
			->create($connection, $gateway)
			->withServices($services)
			->withBehaviors($behaviors);
	}
}
