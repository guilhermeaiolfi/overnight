<?php

declare(strict_types=1);

namespace ON\Testing\Database;

use ON\DB\ClosableDatabaseInterface;
use ON\DB\DatabaseInterface;
use ON\DB\DatabaseStoreInterface;
use Throwable;

/**
 * Keeps database instances alive across scoped HTTP pipeline requests in tests
 * so in-memory SQLite databases and active test transactions persist across requests.
 */
final class PersistentDatabaseStore implements DatabaseStoreInterface
{
	/** @var array<string, DatabaseInterface> */
	private array $instances = [];

	public function get(string $name): ?DatabaseInterface
	{
		return $this->instances[$name] ?? null;
	}

	public function set(string $name, DatabaseInterface $database): void
	{
		$this->instances[$name] = $database;
	}

	public function scoped(callable $callback): mixed
	{
		return $callback();
	}

	public function close(): void
	{
		$instances = $this->instances;
		$this->instances = [];

		$firstError = null;
		foreach ($instances as $database) {
			if (! $database instanceof ClosableDatabaseInterface) {
				continue;
			}

			try {
				$database->close();
			} catch (Throwable $error) {
				$firstError ??= $error;
			}
		}

		if ($firstError !== null) {
			throw $firstError;
		}
	}
}
