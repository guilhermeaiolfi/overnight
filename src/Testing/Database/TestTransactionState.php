<?php

declare(strict_types=1);

namespace ON\Testing\Database;

/**
 * Tracks databases that currently hold an outer rollback transaction managed by TestApplication.
 */
final class TestTransactionState
{
	/** @var array<string, true> */
	private array $active = [];

	public function enter(string $databaseName): void
	{
		$this->active[$databaseName] = true;
	}

	public function leave(string $databaseName): void
	{
		unset($this->active[$databaseName]);
	}

	public function isActive(string $databaseName): bool
	{
		return isset($this->active[$databaseName]);
	}

	public function clear(): void
	{
		$this->active = [];
	}
}
