<?php

declare(strict_types=1);

namespace ON\DB\Migration;

final readonly class MigrationValidationIssue
{
	public const REASON_MODIFIED = 'modified';

	public const REASON_MISSING_FILE = 'missing_file';

	public function __construct(
		public string $version,
		public string $reason,
		public string $expectedChecksum,
		public ?string $actualChecksum = null,
	) {
	}
}
