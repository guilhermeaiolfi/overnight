<?php

declare(strict_types=1);

namespace Tests\ON\RestApi\Support;

use ON\Data\Database\Pdo\PdoConnection;
use PDO;

final class PdoSqliteTestDatabase
{
	private PDO $pdo;

	private PdoConnection $connection;

	/**
	 * @param array<string, array{columns: array<string, string>, rows: list<array<string, mixed>>}> $tables
	 */
	public function __construct(array $tables = [])
	{
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		$this->connection = new PdoConnection($this->pdo);

		foreach ($tables as $name => $definition) {
			$this->createTable($name, $definition['columns'], $definition['rows']);
		}
	}

	public function pdo(): PDO
	{
		return $this->pdo;
	}

	public function connection(): PdoConnection
	{
		return $this->connection;
	}

	public function database(): self
	{
		return $this;
	}

	/**
	 * @param list<mixed> $params
	 */
	public function execute(string $sql, array $params = []): int
	{
		if ($params === []) {
			$affected = $this->pdo->exec($sql);

			return $affected === false ? 0 : $affected;
		}

		$statement = $this->pdo->prepare($sql);
		$statement->execute($params);
		$rows = $statement->rowCount();
		$statement->closeCursor();

		return $rows;
	}

	/**
	 * @param list<mixed> $params
	 */
	public function query(string $sql, array $params = []): PdoTestStatement
	{
		$statement = $this->pdo->prepare($sql);
		$statement->execute($params);

		return new PdoTestStatement($statement);
	}

	/**
	 * @param array<string, string> $columns
	 * @param list<array<string, mixed>> $rows
	 */
	private function createTable(string $name, array $columns, array $rows): void
	{
		$columnDefs = [];
		foreach ($columns as $colName => $colType) {
			$columnDefs[] = "`{$colName}` {$colType}";
		}

		$this->execute("CREATE TABLE `{$name}` (" . implode(', ', $columnDefs) . ')');

		if ($rows === []) {
			return;
		}

		$colNames = array_keys($columns);
		$placeholders = implode(', ', array_fill(0, count($colNames), '?'));
		$quotedCols = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $colNames));
		$sql = "INSERT INTO `{$name}` ({$quotedCols}) VALUES ({$placeholders})";

		foreach ($rows as $row) {
			$values = [];
			foreach ($colNames as $col) {
				$values[] = $row[$col] ?? null;
			}
			$this->execute($sql, $values);
		}
	}
}
