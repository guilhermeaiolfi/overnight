<?php

declare(strict_types=1);

namespace ON\Testing\Query;

use ON\DB\DebugPDO\DebugStatement;
use function preg_match;
use function preg_replace;
use Throwable;
use function trim;

final readonly class QueryEntry
{
	/**
	 * @param array<int|string, mixed> $parameters
	 */
	public function __construct(
		public string $sql,
		public array $parameters = [],
		public float $duration = 0.0,
		public int $rowCount = 0,
		public ?Throwable $exception = null,
	) {
	}

	public static function fromDebugStatement(DebugStatement $statement): self
	{
		return new self(
			sql: $statement->getSql(),
			parameters: $statement->getRawParameters(),
			duration: $statement->getDuration(),
			rowCount: $statement->getRowCount(),
			exception: $statement->isSuccess() ? null : $statement->getException(),
		);
	}

	public function isTransactionControl(): bool
	{
		return preg_match('/^\s*(?:BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|PRAGMA)\b/i', $this->sql) === 1;
	}

	public function normalizedSql(): string
	{
		$sql = preg_replace('/\s+/', ' ', trim($this->sql)) ?? trim($this->sql);
		$sql = preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/", '?', $sql) ?? $sql;
		$sql = preg_replace('/(?<![a-zA-Z0-9_])\d+(?:\.\d+)?(?![a-zA-Z0-9_])/', '?', $sql) ?? $sql;

		return preg_replace('/\bIN\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/i', 'IN (?)', $sql) ?? $sql;
	}
}
