<?php

declare(strict_types=1);

namespace ON\DB\Migration;

use InvalidArgumentException;

final class MigrationConfig
{
	public function __construct(
		private string $directory = 'migrations',
		private string $table = 'migrations',
	) {
		$this->assertValidTableName($this->table);
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public static function fromArray(array $options): self
	{
		$directory = isset($options['directory']) && is_string($options['directory']) && $options['directory'] !== ''
			? $options['directory']
			: 'migrations';
		$table = isset($options['table']) && is_string($options['table']) && $options['table'] !== ''
			? $options['table']
			: 'migrations';

		return new self($directory, $table);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function __set_state(array $data): self
	{
		$directory = $data['directory'] ?? $data["\0" . self::class . "\0directory"] ?? 'migrations';
		$table = $data['table'] ?? $data["\0" . self::class . "\0table"] ?? 'migrations';

		return new self(
			is_string($directory) && $directory !== '' ? $directory : 'migrations',
			is_string($table) && $table !== '' ? $table : 'migrations',
		);
	}

	public function getDirectory(): string
	{
		return $this->directory;
	}

	public function getTable(): string
	{
		return $this->table;
	}

	public function withDirectory(string $directory): self
	{
		return new self($directory, $this->table);
	}

	public function withTable(string $table): self
	{
		return new self($this->directory, $table);
	}

	/**
	 * @return array{directory: string, table: string}
	 */
	public function toArray(): array
	{
		return [
			'directory' => $this->directory,
			'table' => $this->table,
		];
	}

	private function assertValidTableName(string $table): void
	{
		if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table) !== 1) {
			throw new InvalidArgumentException(sprintf('Invalid migration table name "%s".', $table));
		}
	}
}
