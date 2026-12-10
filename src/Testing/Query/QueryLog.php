<?php

declare(strict_types=1);

namespace ON\Testing\Query;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use Countable;
use function implode;
use ON\DB\DebugPDO\DebugStatement;
use ON\DB\DebugPDO\QueryRecorderInterface;
use PHPUnit\Framework\Assert;
use function sprintf;
use function str_contains;

final class QueryLog implements QueryRecorderInterface, Countable
{
	/** @var list<QueryEntry> */
	private array $entries = [];

	/**
	 * @param list<QueryEntry> $entries
	 */
	public function __construct(array $entries = [])
	{
		$this->entries = $entries;
	}

	public function record(DebugStatement $statement): void
	{
		$this->entries[] = QueryEntry::fromDebugStatement($statement);
	}

	public function add(QueryEntry $entry): void
	{
		$this->entries[] = $entry;
	}

	/**
	 * @return list<QueryEntry>
	 */
	public function all(): array
	{
		return $this->entries;
	}

	/**
	 * @return list<QueryEntry>
	 */
	public function queries(bool $includeTransactionControl = false): array
	{
		if ($includeTransactionControl) {
			return $this->entries;
		}

		return array_values(array_filter(
			$this->entries,
			static fn (QueryEntry $entry): bool => ! $entry->isTransactionControl()
		));
	}

	public function count(bool $includeTransactionControl = false): int
	{
		return count($this->queries($includeTransactionControl));
	}

	public function totalDuration(bool $includeTransactionControl = false): float
	{
		$total = 0.0;
		foreach ($this->queries($includeTransactionControl) as $entry) {
			$total += $entry->duration;
		}

		return $total;
	}

	/**
	 * @return list<string>
	 */
	public function sqls(bool $includeTransactionControl = false): array
	{
		return array_map(
			static fn (QueryEntry $entry): string => $entry->sql,
			$this->queries($includeTransactionControl)
		);
	}

	public function slice(int $offset, ?int $length = null): self
	{
		return new self(array_slice($this->entries, $offset, $length));
	}

	public function clear(): void
	{
		$this->entries = [];
	}

	/**
	 * @return array<string, list<QueryEntry>>
	 */
	public function duplicates(bool $includeTransactionControl = false): array
	{
		$grouped = [];
		foreach ($this->queries($includeTransactionControl) as $entry) {
			$grouped[$entry->normalizedSql()][] = $entry;
		}

		return array_filter(
			$grouped,
			static fn (array $entries): bool => count($entries) > 1
		);
	}

	public function assertCount(int $expected, bool $includeTransactionControl = false): self
	{
		$actual = $this->count($includeTransactionControl);
		Assert::assertSame(
			$expected,
			$actual,
			sprintf(
				"Expected %d SQL quer%s, but %d %s executed:\n%s",
				$expected,
				$expected === 1 ? 'y' : 'ies',
				$actual,
				$actual === 1 ? 'was' : 'were',
				$this->formatQueries($includeTransactionControl)
			)
		);

		return $this;
	}

	public function assertCountLessThan(int $maxExclusive, bool $includeTransactionControl = false): self
	{
		$actual = $this->count($includeTransactionControl);
		Assert::assertLessThan(
			$maxExclusive,
			$actual,
			sprintf(
				"Expected fewer than %d SQL queries, but %d were executed:\n%s",
				$maxExclusive,
				$actual,
				$this->formatQueries($includeTransactionControl)
			)
		);

		return $this;
	}

	public function assertCountAtMost(int $maxInclusive, bool $includeTransactionControl = false): self
	{
		$actual = $this->count($includeTransactionControl);
		Assert::assertLessThanOrEqual(
			$maxInclusive,
			$actual,
			sprintf(
				"Expected at most %d SQL queries, but %d were executed:\n%s",
				$maxInclusive,
				$actual,
				$this->formatQueries($includeTransactionControl)
			)
		);

		return $this;
	}

	public function assertNoDuplicateQueries(bool $includeTransactionControl = false): self
	{
		$duplicates = $this->duplicates($includeTransactionControl);
		if ($duplicates === []) {
			Assert::assertSame([], $duplicates);

			return $this;
		}

		$lines = [];
		foreach ($duplicates as $normalized => $entries) {
			$lines[] = sprintf('  - (%dx) %s', count($entries), $normalized);
		}

		Assert::fail(
			"Detected potential N+1 / duplicate SQL queries:\n" . implode("\n", $lines)
		);
	}

	public function assertExecuted(string $sqlFragment, bool $includeTransactionControl = false): self
	{
		$matched = false;
		foreach ($this->queries($includeTransactionControl) as $entry) {
			if (str_contains($entry->sql, $sqlFragment)) {
				$matched = true;

				break;
			}
		}

		Assert::assertTrue(
			$matched,
			sprintf(
				"Expected a SQL query containing '%s', but executed queries were:\n%s",
				$sqlFragment,
				$this->formatQueries($includeTransactionControl)
			)
		);

		return $this;
	}

	private function formatQueries(bool $includeTransactionControl): string
	{
		$queries = $this->queries($includeTransactionControl);
		if ($queries === []) {
			return '  (none)';
		}

		$lines = [];
		foreach ($queries as $index => $entry) {
			$lines[] = sprintf('  %d. %s', $index + 1, $entry->sql);
		}

		return implode("\n", $lines);
	}
}
