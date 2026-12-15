<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL\Support;

use ON\DB\DatabaseInterface;
use PDO;
use PDOStatement;

class SqliteTestDatabase implements DatabaseInterface
{
	private PDO $pdo;

	/** @var list<string> */
	private array $queries = [];

	/**
	 * @param array<string, array{columns: array<string, string>, rows: list<array<string, mixed>>}> $tables
	 */
	public function __construct(array $tables = [])
	{
		$queries = &$this->queries;
		$this->pdo = new class ('sqlite::memory:', $queries) extends PDO {
			/** @var list<string> */
			private array $log;

			/**
			 * @param list<string> $log
			 */
			public function __construct(string $dsn, array &$log)
			{
				parent::__construct($dsn);
				$this->log = &$log;
			}

			public function prepare(string $query, array $options = []): PDOStatement|false
			{
				$this->log[] = $query;

				return parent::prepare($query, $options);
			}

			public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
			{
				$this->log[] = $query;

				return $fetchMode === null
					? parent::query($query)
					: parent::query($query, $fetchMode, ...$fetchModeArgs);
			}
		};
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

		foreach ($tables as $name => $definition) {
			$this->createTable($name, $definition['columns'], $definition['rows']);
		}
		$this->queries = [];
	}

	/**
	 * @return list<string>
	 */
	public function getExecutedQueries(): array
	{
		return $this->queries;
	}

	public function resetExecutedQueries(): void
	{
		$this->queries = [];
	}

	private function createTable(string $name, array $columns, array $rows): void
	{
		$columnDefs = [];
		foreach ($columns as $colName => $colType) {
			$columnDefs[] = "`{$colName}` {$colType}";
		}

		$sql = "CREATE TABLE `{$name}` (" . implode(', ', $columnDefs) . ")";
		$this->pdo->exec($sql);

		if (empty($rows)) {
			return;
		}

		$colNames = array_keys($columns);
		$placeholders = implode(', ', array_fill(0, count($colNames), '?'));
		$quotedCols = implode(', ', array_map(fn (string $c) => "`{$c}`", $colNames));

		$stmt = $this->pdo->prepare("INSERT INTO `{$name}` ({$quotedCols}) VALUES ({$placeholders})");

		foreach ($rows as $row) {
			$values = [];
			foreach ($colNames as $col) {
				$values[] = $row[$col] ?? null;
			}
			$stmt->execute($values);
		}
	}

	public function getConnection(): mixed
	{
		return $this->pdo;
	}

	public function getResource(): mixed
	{
		return $this->pdo;
	}

	public function setName(string $name): void
	{
	}

	public function getName(): string
	{
		return 'sqlite-test';
	}
}
