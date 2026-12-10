<?php

declare(strict_types=1);

namespace ON\DB\Migration;

use DateTimeImmutable;
use DateTimeZone;
use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Data\Database\Schema\Ddl\DdlPlan;
use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Sql\Dialect\DialectFactory;
use RuntimeException;

final class MigrationGenerator
{
	public function generateVersion(?string $name = null, ?DateTimeImmutable $now = null): string
	{
		$timestamp = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
			->setTimezone(new DateTimeZone('UTC'))
			->format('Ymd_His');

		$slug = $name !== null ? strtolower(trim($name)) : 'migration';
		$slug = preg_replace('/[^a-z0-9]+/', '_', $slug) ?? 'migration';
		$slug = trim($slug, '_');
		if ($slug === '') {
			$slug = 'migration';
		}
		if (strlen($slug) > 64) {
			$slug = rtrim(substr($slug, 0, 64), '_');
			if ($slug === '') {
				$slug = 'migration';
			}
		}

		return $timestamp . '_' . $slug;
	}

	public function renderFromDiff(
		SchemaDiff $diff,
		ConnectionInterface $connection,
		string $description = '',
	): string {
		$dialect = DialectFactory::forConnection($connection);
		$compiler = DdlCompilerFactory::forConnection($connection);
		$upPlan = $compiler->compile($diff);
		$downPlan = $compiler->compile($diff->reverse($dialect));

		$needsForeignKeysDisabled = $upPlan->requiresForeignKeysDisabled || $downPlan->requiresForeignKeysDisabled;

		$upBody = $this->renderPlanBody(
			plan: $upPlan,
			extraWarnings: $diff->warnings,
			emptyComment: '// No schema changes.',
			isDown: false,
			hasDestructiveUp: false,
		);
		$downBody = $this->renderPlanBody(
			plan: $downPlan,
			extraWarnings: [],
			emptyComment: '// No automatic rollback statements generated.',
			isDown: true,
			hasDestructiveUp: $diff->hasDestructiveOperations(),
		);

		$fkMethod = '';
		if ($needsForeignKeysDisabled) {
			$fkMethod = <<<'PHP'

	public function requiresForeignKeysDisabled(): bool
	{
		return true;
	}

PHP;
		}

		$exportedDescription = var_export($description, true);

		return <<<PHP
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function description(): string
	{
		return {$exportedDescription};
	}
{$fkMethod}
	public function up(MigrationContext \$ctx): void
	{
{$upBody}
	}

	public function down(MigrationContext \$ctx): void
	{
{$downBody}
	}
};

PHP;
	}

	public function renderEmpty(string $description = ''): string
	{
		$exportedDescription = var_export($description, true);

		return <<<PHP
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function description(): string
	{
		return {$exportedDescription};
	}

	public function up(MigrationContext \$ctx): void
	{
		// Add forward migration statements here.
	}

	public function down(MigrationContext \$ctx): void
	{
		// Add rollback statements here.
	}
};

PHP;
	}

	public function write(string $directory, string $version, string $content): string
	{
		if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
			throw new RuntimeException(sprintf('Unable to create migration directory "%s".', $directory));
		}

		$baseDir = rtrim($directory, '/\\');
		$candidateVersion = $version;
		$suffix = 1;
		while (file_exists($baseDir . DIRECTORY_SEPARATOR . $candidateVersion . '.php')) {
			$candidateVersion = $version . '_' . $suffix;
			$suffix++;
		}

		$path = $baseDir . DIRECTORY_SEPARATOR . $candidateVersion . '.php';
		$content = str_replace("\r\n", "\n", $content);
		if (file_put_contents($path, $content) !== strlen($content)) {
			throw new RuntimeException(sprintf('Unable to write migration file "%s".', $path));
		}

		return $path;
	}

	/**
	 * @param list<string> $extraWarnings
	 */
	private function renderPlanBody(
		DdlPlan $plan,
		array $extraWarnings,
		string $emptyComment,
		bool $isDown,
		bool $hasDestructiveUp,
	): string {
		$lines = [];
		$seenWarnings = [];

		if ($isDown && $hasDestructiveUp) {
			$lines[] = "\t\t// WARNING: original up() contained destructive changes; dropped data cannot be restored automatically.";
		}

		foreach (array_merge($extraWarnings, $plan->warnings) as $warning) {
			$clean = $this->sanitizeComment($warning);
			if ($clean !== '' && ! isset($seenWarnings[$clean])) {
				$seenWarnings[$clean] = true;
				$lines[] = "\t\t// WARNING: {$clean}";
			}
		}

		if ($plan->statements === []) {
			$lines[] = "\t\t{$emptyComment}";

			return implode("\n", $lines);
		}

		foreach ($plan->statements as $statement) {
			if ($statement->irreversible) {
				$lines[] = "\t\t// WARNING: irreversible operation";
			}
			if ($statement->comment !== null && trim($statement->comment) !== '') {
				$lines[] = "\t\t// " . $this->sanitizeComment($statement->comment);
			}
			if ($statement->destructive) {
				$lines[] = "\t\t// DESTRUCTIVE";
			}
			$sql = var_export($statement->sql, true);
			$lines[] = "\t\t\$ctx->sql({$sql});";
		}

		return implode("\n", $lines);
	}

	private function sanitizeComment(string $comment): string
	{
		return trim(str_replace(["\r", "\n"], ' ', $comment));
	}
}
