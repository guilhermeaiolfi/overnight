<?php

declare(strict_types=1);

namespace ON\DB\Migration;

interface ReversibleMigrationInterface extends MigrationInterface
{
	public function down(MigrationContext $ctx): void;
}
