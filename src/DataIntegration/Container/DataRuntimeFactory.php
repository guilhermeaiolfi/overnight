<?php

declare(strict_types=1);

namespace ON\DataIntegration\Container;

use Closure;
use Cycle\Database\DatabaseInterface as CycleDatabaseInterface;
use Cycle\Database\DatabaseManager as CycleDatabaseManager;
use Cycle\Database\Driver\Driver;
use Cycle\ORM\ORM;
use ON\Application;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Sql\Dialect\DialectFactory;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Support\ServiceResolverInterface;
use ON\DataIntegration\Database\DatabaseManagerConnection;
use ON\DataIntegration\DataExtension;
use ON\DB\Cycle\CycleDatabase;
use ON\DB\DatabaseInterface;
use ON\DB\DatabaseManager;
use ON\DB\PdoDatabase;
use PDO;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Builds the shared ON\Data SQL query runtime from Overnight's configured
 * database connection and ConversionGateway.
 */
final class DataRuntimeFactory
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

		$connection = new DatabaseManagerConnection(
			$container->get(DatabaseManager::class),
			$databaseName,
			$cycleDatabaseName,
		);
		$initial = $connection->currentConnection();
		$insertReturning = $initial->insertReturningOverride();
		if ($insertReturning === null && in_array($initial->family(), [DatabaseFamily::Sqlite, DatabaseFamily::MariaDB], true)) {
			$insertReturning = DialectFactory::forConnection($initial)->supportsInsertReturning();
		}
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

	/**
	 * Adapts an Overnight DatabaseInterface (PdoDatabase by default, or optional
	 * CycleDatabase) into an ON\Data PdoConnection.
	 */
	public static function connectionFromDatabase(
		DatabaseInterface $database,
		string $cycleDatabaseName = 'default',
	): PdoConnection {
		if ($database instanceof PdoDatabase) {
			$pdo = $database->getConnection();
			if (! $pdo instanceof PDO) {
				$pdo = $database->getRawConnection();
			}
			if (! $pdo instanceof PDO) {
				throw new RuntimeException(sprintf(
					'DataRuntime requires an active PDO instance from PdoDatabase "%s", got "%s".',
					$database->getName(),
					get_debug_type($pdo),
				));
			}

			return new PdoConnection($pdo, $database->getPrefix(), $database->getInsertReturning());
		}

		if (class_exists(CycleDatabaseManager::class) && class_exists(ORM::class) && $database instanceof CycleDatabase) {
			return self::connectionFromCycleDatabase($database->getConnection()->database($cycleDatabaseName));
		}

		$connection = $database->getConnection();
		if ($connection instanceof PDO) {
			return new PdoConnection($connection);
		}

		throw new RuntimeException(sprintf(
			'DataRuntime requires a PdoDatabase or CycleDatabase instance, got "%s".',
			$database::class,
		));
	}

	/**
	 * Adapts a Cycle DBAL database into an ON\Data PdoConnection that reuses
	 * Cycle's underlying PDO handle and preserves its table prefix.
	 */
	public static function connectionFromCycleDatabase(CycleDatabaseInterface $database): PdoConnection
	{
		$driver = $database->getDriver(CycleDatabaseInterface::WRITE);
		if (! $driver instanceof Driver) {
			throw new RuntimeException(sprintf(
				'DataRuntime requires a Cycle PDO driver, got "%s".',
				$driver::class,
			));
		}

		$pdo = Closure::bind(
			static fn (Driver $cycleDriver): mixed => $cycleDriver->getPDO(),
			null,
			Driver::class,
		)($driver);

		if (! $pdo instanceof PDO) {
			throw new RuntimeException(sprintf(
				'DataRuntime requires a native PDO connection from Cycle driver "%s", got "%s".',
				$driver::class,
				get_debug_type($pdo),
			));
		}

		return new PdoConnection($pdo, $database->getPrefix());
	}
}
