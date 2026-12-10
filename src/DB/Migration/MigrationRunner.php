<?php

declare(strict_types=1);

namespace ON\DB\Migration;

use InvalidArgumentException;
use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use PDO;
use RuntimeException;
use Throwable;

final class MigrationRunner
{
	private readonly MigrationRepository $repository;

	public function __construct(
		private readonly ConnectionInterface $connection,
		private readonly MigrationConfig $config,
		?MigrationRepository $repository = null,
	) {
		$this->repository = $repository ?? new MigrationRepository($connection, $config);
	}

	public function getRepository(): MigrationRepository
	{
		return $this->repository;
	}

	public function getConfig(): MigrationConfig
	{
		return $this->config;
	}

	public function status(): MigrationStatus
	{
		$tableExists = $this->repository->tableExists();
		$executed = $tableExists ? $this->repository->getExecutedRecords() : [];
		$files = $this->repository->discoverFiles();

		$executedVersions = [];
		foreach ($executed as $record) {
			$executedVersions[$record->version] = true;
		}

		$fileVersions = [];
		$pending = [];
		foreach ($files as $file) {
			$fileVersions[$file->version] = true;
			if (! isset($executedVersions[$file->version])) {
				$pending[] = $file;
			}
		}

		$missingFiles = [];
		foreach ($executed as $record) {
			if (! isset($fileVersions[$record->version])) {
				$missingFiles[] = $record;
			}
		}

		return new MigrationStatus($tableExists, $executed, $pending, $missingFiles);
	}

	/**
	 * @return list<MigrationRecord>
	 */
	public function migrateUp(?int $step = null): array
	{
		if ($step !== null && $step < 1) {
			throw new InvalidArgumentException('Migration step count must be at least 1.');
		}

		$this->repository->ensureTable();
		$pending = $this->status()->pending;
		if ($step !== null) {
			$pending = array_slice($pending, 0, $step);
		}

		if ($pending === []) {
			return [];
		}

		$batch = $this->repository->getLastBatchNumber() + 1;
		$applied = [];

		foreach ($pending as $file) {
			$migration = $file->load();
			$start = hrtime(true);
			$this->executeMigration($migration, 'up');
			$elapsedMs = (int) max(0, intdiv(hrtime(true) - $start, 1_000_000));

			$record = new MigrationRecord(
				version: $file->version,
				description: $migration->description(),
				batch: $batch,
				executedAt: gmdate('Y-m-d H:i:s'),
				executionTimeMs: $elapsedMs,
			);
			$this->repository->recordExecuted($record);
			$applied[] = $record;
		}

		return $applied;
	}

	/**
	 * @return list<MigrationRecord>
	 */
	public function migrateDown(int $step = 1, bool $batch = false): array
	{
		if (! $batch && $step < 1) {
			throw new InvalidArgumentException('Migration rollback step count must be at least 1.');
		}

		if (! $this->repository->tableExists()) {
			return [];
		}

		$executed = $this->repository->getExecutedRecords();
		if ($executed === []) {
			return [];
		}

		$reversed = array_reverse($executed);
		if ($batch) {
			$targetBatch = $reversed[0]->batch;
			$targets = array_values(array_filter(
				$reversed,
				static fn (MigrationRecord $record): bool => $record->batch === $targetBatch,
			));
		} else {
			$targets = array_slice($reversed, 0, $step);
		}

		$filesByVersion = [];
		foreach ($this->repository->discoverFiles() as $file) {
			$filesByVersion[$file->version] = $file;
		}

		$rolledBack = [];
		foreach ($targets as $record) {
			$file = $filesByVersion[$record->version] ?? null;
			if ($file === null) {
				throw new RuntimeException(sprintf(
					'Cannot roll back migration "%s": migration file was not found in "%s".',
					$record->version,
					$this->config->getDirectory(),
				));
			}

			$migration = $file->load();
			$this->executeMigration($migration, 'down');
			$this->repository->deleteExecuted($record->version);
			$rolledBack[] = $record;
		}

		return $rolledBack;
	}

	private function executeMigration(MigrationInterface $migration, string $direction): void
	{
		$ctx = new MigrationContext($this->connection);
		$run = static function () use ($migration, $direction, $ctx): void {
			if ($direction === 'up') {
				$migration->up($ctx);

				return;
			}

			$migration->down($ctx);
		};

		$family = $this->connection->family();

		if ($family === DatabaseFamily::Sqlite && $migration->requiresForeignKeysDisabled()) {
			if ($this->connection->isInTransaction() === true) {
				throw new RuntimeException(
					'SQLite migrations requiring foreign keys disabled must run outside an active transaction.',
				);
			}

			$this->connection->execute('PRAGMA foreign_keys = OFF');

			try {
				$runAndVerify = function () use ($run): void {
					$run();
					$violations = $this->connection->fetchAll('PRAGMA foreign_key_check');
					if ($violations !== []) {
						$first = $violations[0];

						throw new RuntimeException(sprintf(
							'Foreign key integrity check failed after SQLite migration on table "%s" (rowid %s, referenced "%s").',
							(string) ($first['table'] ?? 'unknown'),
							(string) ($first['rowid'] ?? '?'),
							(string) ($first['parent'] ?? 'unknown'),
						));
					}
				};

				if ($migration->transactional()) {
					$this->connection->transaction($runAndVerify);
				} else {
					$runAndVerify();
				}
			} finally {
				$this->connection->execute('PRAGMA foreign_keys = ON');
			}

			return;
		}

		if ($family === DatabaseFamily::MySQL || $family === DatabaseFamily::MariaDB) {
			if (! $migration->transactional()) {
				$run();

				return;
			}

			$native = $this->connection->nativeDriver();
			if ($native instanceof PDO) {
				$started = false;
				if (! $native->inTransaction()) {
					$started = $native->beginTransaction();
				}

				try {
					$run();
					if ($started && $this->isPdoInTransaction($native)) {
						$native->commit();
					}
				} catch (Throwable $error) {
					if ($started && $this->isPdoInTransaction($native)) {
						$native->rollBack();
					}

					throw $error;
				}

				return;
			}

			$run();

			return;
		}

		if ($migration->transactional() && $this->connection->isInTransaction() !== true) {
			$this->connection->transaction($run);

			return;
		}

		$run();
	}

	private function isPdoInTransaction(PDO $pdo): bool
	{
		return $pdo->inTransaction();
	}
}
