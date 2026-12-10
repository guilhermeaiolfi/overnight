<?php

declare(strict_types=1);

namespace ON\DB\Migration;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\Exception\UnsupportedDialectException;
use ON\Data\Database\Schema\SchemaNaming;
use ON\Data\Database\Sql\Dialect\DialectFactory;
use RuntimeException;

final class MigrationRepository
{
	private const FILENAME_PATTERN = '/^(\d{8}_\d{6}(?:_[a-zA-Z0-9_-]+)?)\.php$/';

	public function __construct(
		private readonly ConnectionInterface $connection,
		private readonly MigrationConfig $config,
	) {
	}

	public function tableName(): string
	{
		return SchemaNaming::qualifyTable($this->config->getTable(), $this->connection->tablePrefix());
	}

	public function quotedTableName(): string
	{
		return DialectFactory::forConnection($this->connection)->quoteIdentifier($this->tableName());
	}

	public function snapshotPath(): string
	{
		return self::snapshotPathFor($this->config->getDirectory());
	}

	public function hasSnapshot(): bool
	{
		return is_file($this->snapshotPath());
	}

	public function loadSnapshot(): ?DatabaseSchema
	{
		return self::readSnapshot($this->config->getDirectory());
	}

	public function saveSnapshot(DatabaseSchema $schema): void
	{
		self::writeSnapshot($this->config->getDirectory(), $schema);
	}

	public static function readSnapshot(string $directory): ?DatabaseSchema
	{
		$path = self::snapshotPathFor($directory);
		if (! is_file($path)) {
			return null;
		}

		$contents = @file_get_contents($path);
		if ($contents === false) {
			throw new RuntimeException(sprintf('Unable to read schema snapshot "%s".', $path));
		}

		$decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
		if (! is_array($decoded)) {
			throw new RuntimeException(sprintf('Invalid schema snapshot format in "%s".', $path));
		}

		return DatabaseSchema::fromArray($decoded);
	}

	public static function writeSnapshot(string $directory, DatabaseSchema $schema): string
	{
		if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
			throw new RuntimeException(sprintf('Unable to create migration directory "%s".', $directory));
		}

		$json = json_encode($schema->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
		$json = str_replace("\r\n", "\n", $json);
		$path = self::snapshotPathFor($directory);

		if (file_put_contents($path, $json) !== strlen($json)) {
			throw new RuntimeException(sprintf('Unable to write schema snapshot "%s".', $path));
		}

		return $path;
	}

	private static function snapshotPathFor(string $directory): string
	{
		return rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . '.snapshot.json';
	}

	public function tableExists(): bool
	{
		$table = $this->tableName();
		$family = $this->connection->family();

		return match ($family) {
			DatabaseFamily::Sqlite => $this->connection->fetchOne(
				"SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
				[$table],
			) !== null,
			DatabaseFamily::MySQL, DatabaseFamily::MariaDB => $this->connection->fetchOne(
				'SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
				[$table],
			) !== null,
			DatabaseFamily::PostgreSQL => $this->connection->fetchOne(
				'SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?',
				[$table],
			) !== null,
			default => throw UnsupportedDialectException::forFamily($family),
		};
	}

	public function ensureTable(): void
	{
		$family = $this->connection->family();
		if (! in_array($family, [
			DatabaseFamily::Sqlite,
			DatabaseFamily::MySQL,
			DatabaseFamily::MariaDB,
			DatabaseFamily::PostgreSQL,
		], true)) {
			throw UnsupportedDialectException::forFamily($family);
		}

		$table = $this->quotedTableName();
		$this->connection->execute(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (version VARCHAR(255) NOT NULL PRIMARY KEY, description VARCHAR(255) NOT NULL DEFAULT '', batch INTEGER NOT NULL, executed_at VARCHAR(32) NOT NULL, execution_time_ms INTEGER NOT NULL DEFAULT 0, checksum VARCHAR(64) NOT NULL DEFAULT '')",
			$table,
		));
	}

	/**
	 * @return list<MigrationFile>
	 */
	public function discoverFiles(): array
	{
		$directory = $this->config->getDirectory();
		if (! is_dir($directory)) {
			return [];
		}

		$entries = scandir($directory);
		if ($entries === false) {
			return [];
		}

		$files = [];
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}

			$fullPath = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $entry;
			if (! is_file($fullPath)) {
				continue;
			}

			if (preg_match(self::FILENAME_PATTERN, $entry, $matches) !== 1) {
				continue;
			}

			$files[] = new MigrationFile($matches[1], $fullPath);
		}

		usort(
			$files,
			static fn (MigrationFile $left, MigrationFile $right): int => strcmp($left->version, $right->version),
		);

		return $files;
	}

	/**
	 * @return list<MigrationRecord>
	 */
	public function getExecutedRecords(): array
	{
		if (! $this->tableExists()) {
			return [];
		}

		$rows = $this->connection->fetchAll(sprintf(
			'SELECT version, description, batch, executed_at, execution_time_ms, checksum FROM %s ORDER BY batch ASC, version ASC',
			$this->quotedTableName(),
		));

		$records = [];
		foreach ($rows as $row) {
			$folded = array_change_key_case($row, CASE_LOWER);
			$records[] = new MigrationRecord(
				version: (string) ($folded['version'] ?? ''),
				description: (string) ($folded['description'] ?? ''),
				batch: (int) ($folded['batch'] ?? 0),
				executedAt: (string) ($folded['executed_at'] ?? ''),
				executionTimeMs: (int) ($folded['execution_time_ms'] ?? 0),
				checksum: (string) ($folded['checksum'] ?? ''),
			);
		}

		return $records;
	}

	public function getLastBatchNumber(): int
	{
		if (! $this->tableExists()) {
			return 0;
		}

		$row = $this->connection->fetchOne(sprintf(
			'SELECT MAX(batch) AS max_batch FROM %s',
			$this->quotedTableName(),
		));
		if ($row === null) {
			return 0;
		}

		$folded = array_change_key_case($row, CASE_LOWER);

		return isset($folded['max_batch']) ? (int) $folded['max_batch'] : 0;
	}

	public function recordExecuted(MigrationRecord $record): void
	{
		$description = function_exists('mb_substr')
			? mb_substr($record->description, 0, 255)
			: substr($record->description, 0, 255);

		$this->connection->execute(
			sprintf(
				'INSERT INTO %s (version, description, batch, executed_at, execution_time_ms, checksum) VALUES (?, ?, ?, ?, ?, ?)',
				$this->quotedTableName(),
			),
			[
				$record->version,
				$description,
				$record->batch,
				$record->executedAt,
				$record->executionTimeMs,
				$record->checksum,
			],
		);
	}

	public function updateChecksum(string $version, string $checksum): void
	{
		$this->connection->execute(
			sprintf('UPDATE %s SET checksum = ? WHERE version = ?', $this->quotedTableName()),
			[$checksum, $version],
		);
	}

	public function deleteExecuted(string $version): void
	{
		$this->connection->execute(
			sprintf('DELETE FROM %s WHERE version = ?', $this->quotedTableName()),
			[$version],
		);
	}
}
