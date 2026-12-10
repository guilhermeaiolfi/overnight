<?php

declare(strict_types=1);

namespace ON\DB\Migration;

use DateTimeImmutable;
use DateTimeZone;
use ON\Data\Database\Schema\Blueprint\TableAlterBlueprint;
use ON\Data\Database\Schema\Blueprint\TableBlueprint;
use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Data\Database\Schema\Ddl\DdlPlan;
use ON\Data\Database\Schema\Ddl\SqliteDdlCompiler;
use ON\Data\Database\Schema\Diff\AddColumn;
use ON\Data\Database\Schema\Diff\AddForeignKey;
use ON\Data\Database\Schema\Diff\AddIndex;
use ON\Data\Database\Schema\Diff\AlterColumn;
use ON\Data\Database\Schema\Diff\ChangePrimaryKey;
use ON\Data\Database\Schema\Diff\CreateTable;
use ON\Data\Database\Schema\Diff\DropColumn;
use ON\Data\Database\Schema\Diff\DropForeignKey;
use ON\Data\Database\Schema\Diff\DropIndex;
use ON\Data\Database\Schema\Diff\DropTable;
use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Schema\Diff\SchemaOperationInterface;
use ON\Data\Database\Schema\Diff\TableDependencyOrderer;
use ON\Data\Database\Schema\ForeignKeySchema;
use ON\Data\Database\Schema\IndexSchema;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Database\Sql\Dialect\DialectInterface;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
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

	public function renderPortableFromDiff(
		SchemaDiff $diff,
		string $description = '',
		bool $reversible = false,
	): string {
		$imports = [
			AbstractMigration::class => true,
			MigrationContext::class => true,
		];

		$downDiff = $reversible ? $diff->reverse() : null;
		$needsFkDisabled = SqliteDdlCompiler::operationsRequireTableRebuild($diff->operations)
			|| ($downDiff !== null && SqliteDdlCompiler::operationsRequireTableRebuild($downDiff->operations));

		$upBody = $this->renderPortableBody($diff, $imports, false, false);
		$downBody = $downDiff !== null
			? $this->renderPortableBody($downDiff, $imports, true, $diff->hasDestructiveOperations())
			: '';

		if ($reversible) {
			$imports[ReversibleMigrationInterface::class] = true;
		}

		return $this->assemblePhpFile($imports, $description, $needsFkDisabled, $upBody, $reversible ? $downBody : null);
	}

	public function renderSqlFromDiff(
		SchemaDiff $diff,
		DialectInterface $dialect,
		string $description = '',
		bool $reversible = false,
	): string {
		$compiler = DdlCompilerFactory::forDialect($dialect);
		$upPlan = $compiler->compile($diff);
		$downPlan = $reversible ? $compiler->compile($diff->reverse($dialect)) : null;

		$needsFkDisabled = $upPlan->requiresForeignKeysDisabled
			|| ($downPlan !== null && $downPlan->requiresForeignKeysDisabled);

		$upBody = $this->renderSqlPlanBody(
			plan: $upPlan,
			extraWarnings: $diff->warnings,
			emptyComment: '// No schema changes.',
			isDown: false,
			hasDestructiveUp: false,
		);
		$downBody = $downPlan !== null
			? $this->renderSqlPlanBody(
				plan: $downPlan,
				extraWarnings: [],
				emptyComment: '// No automatic rollback statements generated.',
				isDown: true,
				hasDestructiveUp: $diff->hasDestructiveOperations(),
			)
			: null;

		$imports = [
			AbstractMigration::class => true,
			MigrationContext::class => true,
		];
		if ($reversible) {
			$imports[ReversibleMigrationInterface::class] = true;
		}

		return $this->assemblePhpFile($imports, $description, $needsFkDisabled, $upBody, $downBody);
	}

	public function renderEmpty(string $description = '', bool $reversible = false): string
	{
		$imports = [
			AbstractMigration::class => true,
			MigrationContext::class => true,
		];
		if ($reversible) {
			$imports[ReversibleMigrationInterface::class] = true;
		}

		return $this->assemblePhpFile(
			$imports,
			$description,
			false,
			"\t\t// Add forward migration statements here.",
			$reversible ? "\t\t// Add rollback statements here." : null,
		);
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
	 * @param array<class-string, bool> $imports
	 */
	private function assemblePhpFile(
		array $imports,
		string $description,
		bool $needsForeignKeysDisabled,
		string $upBody,
		?string $downBody,
	): string {
		$importClasses = array_keys($imports);
		sort($importClasses, SORT_STRING);
		$useBlock = implode("\n", array_map(
			static fn (string $class): string => "use {$class};",
			$importClasses,
		));

		$implements = $downBody !== null ? ' implements ReversibleMigrationInterface' : '';
		$exportedDescription = var_export($description, true);
		$fkMethod = $needsForeignKeysDisabled
			? <<<'PHP'

	public function requiresForeignKeysDisabled(): bool
	{
		return true;
	}

PHP
			: '';

		$downMethod = $downBody !== null
			? <<<PHP

	public function down(MigrationContext \$ctx): void
	{
{$downBody}
	}
PHP
			: '';

		return <<<PHP
<?php

declare(strict_types=1);

{$useBlock}

return new class () extends AbstractMigration{$implements} {
	public function description(): string
	{
		return {$exportedDescription};
	}
{$fkMethod}
	public function up(MigrationContext \$ctx): void
	{
{$upBody}
	}
{$downMethod}
};

PHP;
	}

	/**
	 * @param array<class-string, bool> $imports
	 */
	private function renderPortableBody(
		SchemaDiff $diff,
		array &$imports,
		bool $isDown,
		bool $hasDestructiveUp,
	): string {
		$lines = [];
		$seenWarnings = [];

		if ($isDown && $hasDestructiveUp) {
			$lines[] = "\t\t// WARNING: original up() contained destructive changes; dropped data cannot be restored automatically.";
		}

		foreach ($diff->warnings as $warning) {
			$clean = $this->sanitizeComment($warning);
			if ($clean !== '' && ! isset($seenWarnings[$clean])) {
				$seenWarnings[$clean] = true;
				$lines[] = "\t\t// WARNING: {$clean}";
			}
		}

		if ($diff->isEmpty()) {
			$lines[] = $isDown ? "\t\t// No automatic rollback statements generated." : "\t\t// No schema changes.";

			return implode("\n", $lines);
		}

		$drops = [];
		$creates = [];
		$perTableAlters = [];

		foreach ($diff->operations as $op) {
			if ($op instanceof DropTable) {
				$drops[] = $op;
			} elseif ($op instanceof CreateTable) {
				$creates[] = $op;
			} else {
				$perTableAlters[$op->tableName()][] = $op;
			}
		}

		if ($drops !== []) {
			$dropTableNames = [];
			foreach ($drops as $drop) {
				$dropTableNames[$drop->table->name] = true;
			}

			foreach ($perTableAlters as $tableName => $ops) {
				$preDropFks = [];
				$remainingOps = [];
				foreach ($ops as $op) {
					if ($op instanceof DropForeignKey && isset($dropTableNames[$op->foreignKey->referencedTable])) {
						$preDropFks[] = $op;
					} else {
						$remainingOps[] = $op;
					}
				}

				if ($preDropFks !== []) {
					$this->appendAlterTableBlock($tableName, $preDropFks, $imports, $lines);
					if ($remainingOps === []) {
						unset($perTableAlters[$tableName]);
					} else {
						$perTableAlters[$tableName] = $remainingOps;
					}
				}
			}

			foreach (TableDependencyOrderer::orderDrops($drops) as $drop) {
				$lines[] = sprintf("\t\t\$ctx->schema()->dropTable(%s, ifExists: true);", var_export($drop->table->name, true));
			}
		}

		['ordered' => $orderedCreates, 'deferredForeignKeys' => $deferredFks] = TableDependencyOrderer::orderCreates($creates);
		$deferredByTable = [];
		foreach ($deferredFks as $entry) {
			$deferredByTable[$entry['table']][$entry['foreignKey']->signature()] = true;
		}

		foreach ($orderedCreates as $create) {
			$imports[TableBlueprint::class] = true;
			$table = $create->table;
			$lines[] = sprintf(
				"\t\t\$ctx->schema()->createTable(%s, static function (TableBlueprint \$table): void {",
				var_export($table->name, true),
			);
			foreach ($this->renderTableCreateStatements($table, $deferredByTable[$table->name] ?? [], $imports) as $stmtLine) {
				$lines[] = "\t\t\t" . $stmtLine;
			}
			$lines[] = "\t\t});";
		}

		foreach ($deferredFks as $entry) {
			$perTableAlters[$entry['table']][] = new AddForeignKey($entry['table'], $entry['foreignKey']);
		}

		foreach ($perTableAlters as $tableName => $ops) {
			$this->appendAlterTableBlock($tableName, $ops, $imports, $lines);
		}

		return implode("\n", $lines);
	}

	/**
	 * @param list<SchemaOperationInterface> $ops
	 * @param array<class-string, bool> $imports
	 * @param list<string> $lines
	 */
	private function appendAlterTableBlock(string $tableName, array $ops, array &$imports, array &$lines): void
	{
		$imports[TableAlterBlueprint::class] = true;
		$lines[] = sprintf(
			"\t\t\$ctx->schema()->alterTable(%s, static function (TableAlterBlueprint \$table): void {",
			var_export($tableName, true),
		);
		foreach ($this->renderTableAlterStatements($ops, $imports) as $stmtLine) {
			$lines[] = "\t\t\t" . $stmtLine;
		}
		$lines[] = "\t\t});";
	}

	/**
	 * @param array<string, bool> $skipFkSignatures
	 * @param array<class-string, bool> $imports
	 * @return list<string>
	 */
	private function renderTableCreateStatements(TableSchema $table, array $skipFkSignatures, array &$imports): array
	{
		$lines = [];
		$pkAlreadyDeclared = false;

		foreach ($table->columns as $column) {
			$isSingleAutoPk = $table->isSingleAutoIncrementPk($column->name);
			$kind = $column->storageType?->kind;
			if ($isSingleAutoPk && ($kind === StorageTypeKind::INT || $kind === StorageTypeKind::BIGINT)) {
				$pkAlreadyDeclared = true;
				$method = $kind === StorageTypeKind::BIGINT ? 'bigId' : 'id';
				$args = $column->name === 'id' ? '' : var_export($column->name, true);
				$call = "\$table->{$method}({$args})";
				if ($column->storageType->unsigned === true) {
					$call .= '->unsigned()';
				}
				if ($column->nullable) {
					$call .= '->nullable()';
				}
				$lines[] = $call . ';';

				continue;
			}

			$lines[] = $this->renderColumnBuilderCall($column, true, $imports);
		}

		if ($table->primaryKey !== [] && ! $pkAlreadyDeclared) {
			$lines[] = sprintf('$table->primaryKey(%s);', $this->exportStringArray($table->primaryKey));
		}

		foreach ($table->indexes as $index) {
			$lines[] = $this->renderIndexCall('create', $index);
		}

		foreach ($table->foreignKeys as $fk) {
			if (isset($skipFkSignatures[$fk->signature()])) {
				continue;
			}
			$lines[] = $this->renderForeignKeyCall('foreignKey', $fk, $imports);
		}

		return $lines;
	}

	/**
	 * @param list<SchemaOperationInterface> $ops
	 * @param array<class-string, bool> $imports
	 * @return list<string>
	 */
	private function renderTableAlterStatements(array $ops, array &$imports): array
	{
		$lines = [];

		foreach ($ops as $op) {
			if ($op instanceof DropForeignKey) {
				$lines[] = sprintf('$table->dropForeignKeyOn(%s);', $this->exportStringArray($op->foreignKey->columns));
			} elseif ($op instanceof DropIndex) {
				if ($op->index->autoNamed) {
					$uniqueArg = $op->index->unique ? ', unique: true' : '';
					$lines[] = sprintf('$table->dropIndexOn(%s%s);', $this->exportStringArray($op->index->columns), $uniqueArg);
				} else {
					$lines[] = sprintf('$table->dropIndex(%s);', var_export($op->index->name, true));
				}
			} elseif ($op instanceof DropColumn) {
				$lines[] = '// DESTRUCTIVE';
				$lines[] = sprintf('$table->dropColumn(%s);', var_export($op->column->name, true));
			} elseif ($op instanceof AlterColumn) {
				if ($op->destructive) {
					$lines[] = '// DESTRUCTIVE';
				}
				$lines[] = $this->renderColumnBuilderCall($op->to, false, $imports, 'alterColumn');
			} elseif ($op instanceof AddColumn) {
				$lines[] = $this->renderColumnBuilderCall($op->column, false, $imports, 'addColumn');
			} elseif ($op instanceof ChangePrimaryKey) {
				if ($op->isDestructive()) {
					$lines[] = '// DESTRUCTIVE';
				}
				$lines[] = sprintf('$table->changePrimaryKey(%s);', $this->exportStringArray($op->to));
			} elseif ($op instanceof AddIndex) {
				$lines[] = $this->renderIndexCall('alter', $op->index);
			} elseif ($op instanceof AddForeignKey) {
				$lines[] = $this->renderForeignKeyCall('addForeignKey', $op->foreignKey, $imports);
			}
		}

		return $lines;
	}

	/**
	 * @param array<class-string, bool> $imports
	 */
	private function renderColumnBuilderCall(
		ColumnSchema $column,
		bool $isCreateTable,
		array &$imports,
		string $alterMethod = 'addColumn',
	): string {
		$nameArg = var_export($column->name, true);
		$storageType = $column->storageType;
		$call = null;

		if ($isCreateTable && $storageType !== null) {
			$call = match ($storageType->kind) {
				StorageTypeKind::INT => "\$table->int({$nameArg})",
				StorageTypeKind::BIGINT => "\$table->bigint({$nameArg})",
				StorageTypeKind::FLOAT => "\$table->float({$nameArg})",
				StorageTypeKind::DECIMAL => sprintf(
					'$table->decimal(%s, %d, %d%s)',
					$nameArg,
					$storageType->precision ?? 10,
					$storageType->scale ?? 2,
					$storageType->unsigned ? ', true' : '',
				),
				StorageTypeKind::BOOL => "\$table->bool({$nameArg})",
				StorageTypeKind::STRING => $storageType->length === 255
					? "\$table->string({$nameArg})"
					: sprintf('$table->string(%s, %s)', $nameArg, $storageType->length === null ? 'null' : (string) $storageType->length),
				StorageTypeKind::TEXT => "\$table->text({$nameArg})",
				StorageTypeKind::BINARY => $storageType->length === null
					? "\$table->binary({$nameArg})"
					: sprintf('$table->binary(%s, %d)', $nameArg, $storageType->length),
				StorageTypeKind::DATE => "\$table->date({$nameArg})",
				StorageTypeKind::DATETIME => $storageType->precision === null
					? "\$table->datetime({$nameArg})"
					: sprintf('$table->datetime(%s, %d)', $nameArg, $storageType->precision),
				StorageTypeKind::TIME => $storageType->precision === null
					? "\$table->time({$nameArg})"
					: sprintf('$table->time(%s, %d)', $nameArg, $storageType->precision),
				StorageTypeKind::JSON => "\$table->json({$nameArg})",
				StorageTypeKind::UUID => "\$table->uuid({$nameArg})",
			};
			if ($storageType->kind !== StorageTypeKind::DECIMAL && $storageType->unsigned) {
				$call .= '->unsigned()';
			}
		} elseif ($storageType !== null) {
			$imports[StorageType::class] = true;
			$call = sprintf('$table->%s(%s, %s)', $alterMethod, $nameArg, $this->renderStorageTypeExpression($storageType));
		} else {
			$method = $isCreateTable ? 'column' : $alterMethod;
			$call = sprintf('$table->%s(%s, %s)', $method, $nameArg, var_export((string) $column->rawType, true));
		}

		if ($column->autoIncrement) {
			$call .= '->autoIncrement()';
		}

		if ($column->nullable) {
			$call .= '->nullable()';
		}

		if ($column->hasDefault) {
			$call .= '->default(' . $this->renderDefaultValue($column->default, $imports) . ')';
		}

		return $call . ';';
	}

	private function renderStorageTypeExpression(StorageType $type): string
	{
		return match ($type->kind) {
			StorageTypeKind::INT => $type->unsigned ? 'StorageType::int(true)' : 'StorageType::int()',
			StorageTypeKind::BIGINT => $type->unsigned ? 'StorageType::bigint(true)' : 'StorageType::bigint()',
			StorageTypeKind::FLOAT => $type->unsigned ? 'StorageType::float(true)' : 'StorageType::float()',
			StorageTypeKind::DECIMAL => sprintf(
				'StorageType::decimal(%s, %s%s)',
				$type->precision === null ? 'null' : (string) $type->precision,
				$type->scale === null ? 'null' : (string) $type->scale,
				$type->unsigned ? ', true' : '',
			),
			StorageTypeKind::BOOL => 'StorageType::bool()',
			StorageTypeKind::STRING => $type->length === null ? 'StorageType::string()' : sprintf('StorageType::string(%d)', $type->length),
			StorageTypeKind::TEXT => 'StorageType::text()',
			StorageTypeKind::BINARY => $type->length === null ? 'StorageType::binary()' : sprintf('StorageType::binary(%d)', $type->length),
			StorageTypeKind::DATE => 'StorageType::date()',
			StorageTypeKind::DATETIME => $type->precision === null ? 'StorageType::datetime()' : sprintf('StorageType::datetime(%d)', $type->precision),
			StorageTypeKind::TIME => $type->precision === null ? 'StorageType::time()' : sprintf('StorageType::time(%d)', $type->precision),
			StorageTypeKind::JSON => 'StorageType::json()',
			StorageTypeKind::UUID => 'StorageType::uuid()',
		};
	}

	/**
	 * @param array<class-string, bool> $imports
	 */
	private function renderDefaultValue(mixed $value, array &$imports): string
	{
		if ($value instanceof SqlDefault) {
			$imports[SqlDefault::class] = true;

			return match (strtoupper($value->expression)) {
				'CURRENT_TIMESTAMP' => 'SqlDefault::currentTimestamp()',
				'CURRENT_DATE' => 'SqlDefault::currentDate()',
				'CURRENT_TIME' => 'SqlDefault::currentTime()',
				default => sprintf('SqlDefault::raw(%s)', var_export($value->expression, true)),
			};
		}

		if (is_bool($value)) {
			return $value ? 'true' : 'false';
		}

		if ($value === null) {
			return 'null';
		}

		return var_export($value, true);
	}

	private function renderIndexCall(string $context, IndexSchema $index): string
	{
		$cols = $this->exportStringArray($index->columns);
		$nameArg = $index->autoNamed ? '' : ', ' . var_export($index->name, true);
		if ($context === 'create') {
			$method = $index->unique ? 'unique' : 'index';

			return sprintf('$table->%s(%s%s);', $method, $cols, $nameArg);
		}

		$method = $index->unique ? 'addUnique' : 'addIndex';

		return sprintf('$table->%s(%s%s);', $method, $cols, $nameArg);
	}

	/**
	 * @param array<class-string, bool> $imports
	 */
	private function renderForeignKeyCall(string $method, ForeignKeySchema $fk, array &$imports): string
	{
		$args = [
			$this->exportStringArray($fk->columns),
			var_export($fk->referencedTable, true),
			$this->exportStringArray($fk->referencedColumns),
		];

		$namedArgs = [];
		if ($fk->onDelete !== ForeignKeyAction::NO_ACTION) {
			$imports[ForeignKeyAction::class] = true;
			$namedArgs[] = 'onDelete: ForeignKeyAction::' . $fk->onDelete->name;
		}
		if ($fk->onUpdate !== ForeignKeyAction::NO_ACTION) {
			$imports[ForeignKeyAction::class] = true;
			$namedArgs[] = 'onUpdate: ForeignKeyAction::' . $fk->onUpdate->name;
		}

		return sprintf(
			'$table->%s(%s);',
			$method,
			implode(', ', array_merge($args, $namedArgs)),
		);
	}

	/**
	 * @param list<string> $values
	 */
	private function exportStringArray(array $values): string
	{
		if (count($values) === 1) {
			return var_export($values[0], true);
		}

		return '[' . implode(', ', array_map(static fn (string $v): string => var_export($v, true), $values)) . ']';
	}

	/**
	 * @param list<string> $extraWarnings
	 */
	private function renderSqlPlanBody(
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
