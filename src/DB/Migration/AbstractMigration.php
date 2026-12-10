<?php

declare(strict_types=1);

namespace ON\DB\Migration;

abstract class AbstractMigration implements MigrationInterface
{
	public function description(): string
	{
		return '';
	}

	public function transactional(): bool
	{
		return true;
	}

	public function requiresForeignKeysDisabled(): bool
	{
		return false;
	}

	abstract public function up(MigrationContext $ctx): void;

	abstract public function down(MigrationContext $ctx): void;
}
