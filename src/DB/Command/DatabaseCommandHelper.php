<?php

declare(strict_types=1);

namespace ON\DB\Command;

use ON\Application;
use ON\Data\Database\Pdo\PdoConnection;
use ON\DataIntegration\Container\DataRuntimeFactory;
use ON\DataIntegration\DataExtension;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseManager;
use ON\DB\Migration\MigrationConfig;
use RuntimeException;

/**
 * Shared resolution helpers for database schema and migration CLI commands.
 */
final class DatabaseCommandHelper
{
	public static function resolveTargetDatabaseName(DatabaseConfig $dbCfg, ?string $requested): string
	{
		if (is_string($requested) && trim($requested) !== '') {
			return trim($requested);
		}

		$default = $dbCfg->getDefaultName();
		if (! is_string($default) || $default === '') {
			throw new RuntimeException('No default database is configured in DatabaseConfig.');
		}

		return $default;
	}

	/**
	 * @return array{name: string, connection: PdoConnection}
	 */
	public static function resolveConnection(
		DatabaseManager $databaseManager,
		DatabaseConfig $dbCfg,
		?string $requested,
		?Application $app = null,
	): array {
		$name = self::resolveTargetDatabaseName($dbCfg, $requested);
		$cycleDatabaseName = 'default';

		if ($app !== null && $app->hasExtension('data')) {
			$dataExtension = $app->ext('data');
			if ($dataExtension instanceof DataExtension) {
				$cycleDatabaseName = $dataExtension->getCycleDatabaseName();
			}
		}

		$database = $databaseManager->getDatabase($name);
		if ($database === null) {
			throw new RuntimeException(sprintf('Database "%s" is not configured.', $name));
		}

		return [
			'name' => $name,
			'connection' => DataRuntimeFactory::connectionFromDatabase($database, $cycleDatabaseName),
		];
	}

	/**
	 * @return list<string>
	 */
	public static function resolveCollectionDatabases(DatabaseConfig $dbCfg, string $targetDbName): array
	{
		$defaultName = $dbCfg->getDefaultName();
		if (is_string($defaultName) && $defaultName !== '' && $targetDbName === $defaultName) {
			return array_values(array_unique(['default', $targetDbName]));
		}

		return [$targetDbName];
	}

	public static function resolveMigrationConfig(DatabaseConfig $dbCfg): MigrationConfig
	{
		return $dbCfg->getMigrationConfig();
	}
}
