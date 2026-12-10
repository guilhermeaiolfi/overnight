<?php

declare(strict_types=1);

namespace ON\DB\Migration;

interface MigrationInterface
{
	public function description(): string;

	public function transactional(): bool;

	public function requiresForeignKeysDisabled(): bool;

	public function up(MigrationContext $ctx): void;

	public function down(MigrationContext $ctx): void;
}
