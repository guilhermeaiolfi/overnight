<?php

declare(strict_types=1);

namespace ON\Testing\Database;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\DataIntegration\Database\DatabaseManagerConnection;
use ON\DB\DatabaseConfig;
use PDO;

/**
 * Wraps DatabaseManagerConnection so ON\Data FlushExecutor sees an outermost transaction
 * boundary while TestApplication holds an outer rollback transaction on the underlying PDO.
 * Each inner transaction() still runs inside a real SQLite SAVEPOINT via PdoConnection::transaction().
 */
final class TestTransactionConnection implements ConnectionInterface
{
	private int $innerDepth = 0;

	public function __construct(
		private readonly DatabaseManagerConnection $inner,
		private readonly TestTransactionState $state,
		private readonly ?string $databaseName = null,
		private readonly ?DatabaseConfig $databaseConfig = null,
	) {
	}

	public function family(): DatabaseFamily
	{
		return $this->inner->family();
	}

	public function nativeDriver(): PDO
	{
		return $this->inner->nativeDriver();
	}

	public function isInTransaction(): bool
	{
		if ($this->innerDepth > 0) {
			return true;
		}

		$activeName = $this->databaseName
			?? ($this->databaseConfig?->hasDefault() ? (string) $this->databaseConfig->getDefaultName() : 'default');

		if ($this->state->isActive($activeName) && $this->inner->isInTransaction() === true) {
			return false;
		}

		return $this->inner->isInTransaction();
	}

	public function tablePrefix(): string
	{
		return $this->inner->tablePrefix();
	}

	public function fetchAll(string $sql, array $params = []): array
	{
		return $this->inner->fetchAll($sql, $params);
	}

	public function fetchOne(string $sql, array $params = []): ?array
	{
		return $this->inner->fetchOne($sql, $params);
	}

	public function iterate(string $sql, array $params = []): iterable
	{
		return $this->inner->iterate($sql, $params);
	}

	public function execute(string $sql, array $params = []): int
	{
		return $this->inner->execute($sql, $params);
	}

	public function lastInsertId(?string $sequence = null): string|false
	{
		return $this->inner->lastInsertId($sequence);
	}

	public function transaction(callable $callback): mixed
	{
		$this->innerDepth++;

		try {
			return $this->inner->transaction($callback);
		} finally {
			$this->innerDepth--;
		}
	}
}
