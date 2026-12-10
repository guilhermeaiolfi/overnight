<?php

declare(strict_types=1);

namespace ON\DataIntegration\Database;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Pdo\PdoConnection;
use ON\DataIntegration\Container\DataRuntimeFactory;
use ON\DB\DatabaseInterface;
use ON\DB\DatabaseManager;
use ON\DB\PdoDatabase;
use PDO;
use WeakMap;

/**
 * Lazily resolves the active DatabaseInterface from Overnight's DatabaseManager
 * so long-lived singletons (such as DataRuntime) follow per-request Swoole scopes.
 */
final class DatabaseManagerConnection implements ConnectionInterface
{
	/** @var WeakMap<DatabaseInterface, PdoConnection> */
	private WeakMap $connections;

	public function __construct(
		private readonly DatabaseManager $databaseManager,
		private readonly ?string $databaseName = null,
		private readonly string $cycleDatabaseName = 'default',
	) {
		$this->connections = new WeakMap();
	}

	public function currentConnection(): PdoConnection
	{
		$database = $this->databaseManager->getDatabase($this->databaseName);
		$cached = $this->connections[$database] ?? null;

		if ($cached !== null) {
			if (! $database instanceof PdoDatabase) {
				return $cached;
			}

			$pdo = $database->getConnection();
			$pdo = $pdo instanceof PDO ? $pdo : $database->getRawConnection();
			if ($pdo === $cached->nativeDriver()) {
				return $cached;
			}
		}

		$connection = DataRuntimeFactory::connectionFromDatabase($database, $this->cycleDatabaseName);
		$this->connections[$database] = $connection;

		return $connection;
	}

	public function family(): DatabaseFamily
	{
		return $this->currentConnection()->family();
	}

	public function nativeDriver(): PDO
	{
		return $this->currentConnection()->nativeDriver();
	}

	public function isInTransaction(): bool
	{
		return $this->currentConnection()->isInTransaction();
	}

	public function tablePrefix(): string
	{
		return $this->currentConnection()->tablePrefix();
	}

	public function fetchAll(string $sql, array $params = []): array
	{
		return $this->currentConnection()->fetchAll($sql, $params);
	}

	public function fetchOne(string $sql, array $params = []): ?array
	{
		return $this->currentConnection()->fetchOne($sql, $params);
	}

	public function iterate(string $sql, array $params = []): iterable
	{
		return $this->currentConnection()->iterate($sql, $params);
	}

	public function execute(string $sql, array $params = []): int
	{
		return $this->currentConnection()->execute($sql, $params);
	}

	public function lastInsertId(?string $sequence = null): string|false
	{
		return $this->currentConnection()->lastInsertId($sequence);
	}

	public function transaction(callable $callback): mixed
	{
		return $this->currentConnection()->transaction($callback);
	}
}
