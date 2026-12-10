<?php

declare(strict_types=1);

namespace Tests\ON\RestApi\Support;

use PDO;
use PDOStatement;

final class PdoTestStatement
{
	public function __construct(
		private PDOStatement $statement,
	) {
	}

	/**
	 * @return array<string, mixed>|false
	 */
	public function fetch(): array|false
	{
		return $this->statement->fetch(PDO::FETCH_ASSOC);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function fetchAll(): array
	{
		return $this->statement->fetchAll(PDO::FETCH_ASSOC);
	}

	public function fetchColumn(int $column = 0): mixed
	{
		return $this->statement->fetchColumn($column);
	}

	public function close(): void
	{
		$this->statement->closeCursor();
	}
}
