<?php

declare(strict_types=1);

namespace ON\DB\Migration;

use RuntimeException;

final readonly class MigrationFile
{
	public function __construct(
		public string $version,
		public string $path,
	) {
	}

	public function load(): MigrationInterface
	{
		if (! is_file($this->path)) {
			throw new RuntimeException(sprintf('Migration file "%s" does not exist.', $this->path));
		}

		$migration = require $this->path;
		if (! $migration instanceof MigrationInterface) {
			throw new RuntimeException(sprintf(
				'Migration file "%s" must return an instance of %s.',
				$this->path,
				MigrationInterface::class,
			));
		}

		return $migration;
	}
}
