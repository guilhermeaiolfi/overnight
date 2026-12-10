<?php

declare(strict_types=1);

namespace ON\DB\Migration;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\Blueprint\SchemaBuilder;
use PDO;
use RuntimeException;

final class MigrationContext
{
	private ?SchemaBuilder $schema = null;

	public function __construct(
		private readonly ConnectionInterface $connection,
	) {
	}

	public function schema(): SchemaBuilder
	{
		return $this->schema ??= new SchemaBuilder($this->connection);
	}

	/**
	 * @param list<mixed> $params
	 */
	public function sql(string $sql, array $params = []): int
	{
		return $this->connection->execute($sql, $params);
	}

	/**
	 * @param list<mixed> $params
	 * @return list<array<string, mixed>>
	 */
	public function fetchAll(string $sql, array $params = []): array
	{
		return $this->connection->fetchAll($sql, $params);
	}

	/**
	 * @param list<mixed> $params
	 * @return array<string, mixed>|null
	 */
	public function fetchOne(string $sql, array $params = []): ?array
	{
		return $this->connection->fetchOne($sql, $params);
	}

	public function connection(): ConnectionInterface
	{
		return $this->connection;
	}

	public function pdo(): PDO
	{
		$driver = $this->connection->nativeDriver();
		if ($driver instanceof PDO) {
			return $driver;
		}

		throw new RuntimeException('Native PDO handle is not available on this connection.');
	}

	public function family(): DatabaseFamily
	{
		return $this->connection->family();
	}

	public function tablePrefix(): string
	{
		return $this->connection->tablePrefix();
	}
}
