<?php

declare(strict_types=1);

namespace ON\DB\Migration;

final readonly class MigrationStatus
{
	/**
	 * @param list<MigrationRecord> $executed
	 * @param list<MigrationFile> $pending
	 * @param list<MigrationRecord> $missingFiles
	 */
	public function __construct(
		public bool $tableExists,
		public array $executed,
		public array $pending,
		public array $missingFiles,
	) {
	}
}
