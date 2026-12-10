<?php

declare(strict_types=1);

namespace ON\DB\Migration;

final readonly class MigrationRecord
{
	public function __construct(
		public string $version,
		public string $description,
		public int $batch,
		public string $executedAt,
		public int $executionTimeMs,
		public string $checksum = '',
	) {
	}
}
