<?php

declare(strict_types=1);

namespace Tests\ON\DB\Migration;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\Diff\SchemaComparator;
use ON\Data\Database\Schema\RegistrySchemaBuilder;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Database\Sql\Dialect\PostgresDialect;
use ON\Data\Definition\Definitions;
use ON\DB\Migration\MigrationConfig;
use ON\DB\Migration\MigrationGenerator;
use ON\DB\Migration\MigrationInterface;
use ON\DB\Migration\MigrationRunner;
use ON\DB\Migration\ReversibleMigrationInterface;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[RequiresPhpExtension('pdo_sqlite')]
final class MigrationGeneratorTest extends TestCase
{
	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir() . '/overnight-mig-gen-' . bin2hex(random_bytes(8));
		mkdir($this->tempDir, 0777, true);
	}

	protected function tearDown(): void
	{
		if (! is_dir($this->tempDir)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $item) {
			$item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}
		@rmdir($this->tempDir);
	}

	public function testGenerateVersionSanitizesSlugAndUsesUtcTimestamp(): void
	{
		$generator = new MigrationGenerator();
		$now = new DateTimeImmutable('2026-04-05 14:30:05', new DateTimeZone('America/Sao_Paulo'));

		$this->assertSame('20260405_173005_add_users_table', $generator->generateVersion('Add Users Table!', $now));
		$this->assertSame('20260405_173005_migration', $generator->generateVersion('   ', $now));
		$this->assertSame('20260405_173005_migration', $generator->generateVersion(null, $now));
	}

	public function testRenderPortableFromDiffGeneratesForwardOnlyByDefaultAndReversibleRebuildWithPrefixPortability(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'), tablePrefix: 'app_');
		$schemaBuilder = new RegistrySchemaBuilder();
		$comparator = new SchemaComparator();
		$generator = new MigrationGenerator();

		// Initial canonical (unprefixed) schema diff -> forward-only default (no ReversibleMigrationInterface).
		$definitions = new Definitions();
		$definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->maxLength(100)->end()
			->field('legacy_note', 'string')->nullable(true)->end()
			->end();
		$registry = $definitions->build();

		$schema1 = $schemaBuilder->build($registry);
		$diffCreate = $comparator->compare(new DatabaseSchema([]), $schema1);
		$codeCreate = $generator->renderPortableFromDiff($diffCreate, 'Create posts');
		$this->assertStringContainsString('$ctx->schema()->createTable(', $codeCreate);
		$this->assertStringNotContainsString('ReversibleMigrationInterface', $codeCreate);
		$this->assertStringNotContainsString('public function down(', $codeCreate);

		$createPath = $generator->write($this->tempDir, '20260101_000001_create_posts', $codeCreate);

		$loadedCreate = require $createPath;
		$this->assertInstanceOf(MigrationInterface::class, $loadedCreate);
		$this->assertNotInstanceOf(ReversibleMigrationInterface::class, $loadedCreate);
		$this->assertSame('Create posts', $loadedCreate->description());

		$runner = new MigrationRunner($connection, new MigrationConfig($this->tempDir));
		$runner->migrateUp();
		$this->assertNotNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'app_post'"));

		// Drop a column and change title maxLength/nullability with reversible: true -> requiresForeignKeysDisabled + WARNING comment + prefix-portable apply!
		$definitions2 = new Definitions();
		$definitions2->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->maxLength(255)->nullable(true)->end()
			->end();
		$registry2 = $definitions2->build();

		$schema2 = $schemaBuilder->build($registry2);
		$diffAlter = $comparator->compare($schema1, $schema2);
		$codeAlter = $generator->renderPortableFromDiff($diffAlter, 'Alter post table', reversible: true);
		$this->assertStringContainsString('implements ReversibleMigrationInterface', $codeAlter);
		$this->assertStringContainsString('public function requiresForeignKeysDisabled(): bool', $codeAlter);
		$this->assertStringContainsString('$ctx->schema()->alterTable(', $codeAlter);
		$this->assertStringContainsString('WARNING:', $codeAlter);

		$alterPath = $generator->write($this->tempDir, '20260101_000002_alter_posts', $codeAlter);
		$loadedAlter = require $alterPath;
		$this->assertInstanceOf(ReversibleMigrationInterface::class, $loadedAlter);
		$this->assertTrue($loadedAlter->requiresForeignKeysDisabled());

		$runner->migrateUp();
		$cols = $connection->fetchAll('PRAGMA table_info(app_post)');
		$this->assertSame(['id', 'title'], array_column($cols, 'name'));
	}

	public function testRenderSqlFromDiffSupportsOfflinePostgresDialect(): void
	{
		$synchronizer = new SchemaSynchronizer();
		$generator = new MigrationGenerator();

		$definitions = new Definitions();
		$definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->maxLength(120)->end()
			->end();
		$registry = $definitions->build();

		$diff = (new SchemaComparator())->compare(new DatabaseSchema([]), $synchronizer->buildSchema($registry));
		$code = $generator->renderSqlFromDiff($diff, new PostgresDialect(), 'Create posts pg', reversible: true);

		$this->assertStringContainsString('implements ReversibleMigrationInterface', $code);
		$this->assertStringContainsString('CREATE TABLE "post"', $code);
		$this->assertStringContainsString('DROP TABLE "post"', $code);

		$path = $generator->write($this->tempDir, '20260101_000001_pg_create', $code);
		$migration = require $path;
		$this->assertInstanceOf(ReversibleMigrationInterface::class, $migration);
	}

	public function testRenderPortableFromDiffDropsReferencingForeignKeysBeforeDroppingTable(): void
	{
		$synchronizer = new SchemaSynchronizer();
		$comparator = new SchemaComparator();
		$generator = new MigrationGenerator();

		$v1Definitions = new Definitions();
		$v1Definitions->collection('author')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();
		$v1Definitions->collection('book')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('author_id', 'int')->nullable(true)->end()
			->belongsTo('author', 'author')->innerKey('author_id')->outerKey('id')->end()
			->end();
		$v1 = $v1Definitions->build();

		$v2Definitions = new Definitions();
		$v2Definitions->collection('book')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->end();
		$v2 = $v2Definitions->build();

		$schema1 = $synchronizer->buildSchema($v1);
		$schema2 = $synchronizer->buildSchema($v2);
		$diff = $comparator->compare($schema1, $schema2, dropUnmanagedTables: true);

		$code = $generator->renderPortableFromDiff($diff, 'Drop author table');

		$fkDropPos = strpos($code, '$table->dropForeignKeyOn(\'author_id\')');
		$tableDropPos = strpos($code, '$ctx->schema()->dropTable(\'author\', ifExists: true)');
		$this->assertNotFalse($fkDropPos);
		$this->assertNotFalse($tableDropPos);
		$this->assertLessThan($tableDropPos, $fkDropPos);
	}

	public function testWriteAvoidsOverwritingExistingFileAndRenderEmptyWorks(): void
	{
		$generator = new MigrationGenerator();
		$code = $generator->renderEmpty('Custom step');
		$reversibleCode = $generator->renderEmpty('Reversible step', reversible: true);

		$first = $generator->write($this->tempDir, '20260101_000000_custom', $code);
		$second = $generator->write($this->tempDir, '20260101_000000_custom', $code);
		$revPath = $generator->write($this->tempDir, '20260101_000001_rev', $reversibleCode);

		$this->assertNotSame($first, $second);
		$this->assertFileExists($first);
		$this->assertFileExists($second);

		$migration = require $first;
		$this->assertInstanceOf(MigrationInterface::class, $migration);
		$this->assertNotInstanceOf(ReversibleMigrationInterface::class, $migration);
		$this->assertSame('Custom step', $migration->description());

		$revMigration = require $revPath;
		$this->assertInstanceOf(ReversibleMigrationInterface::class, $revMigration);
		$this->assertSame('Reversible step', $revMigration->description());
	}
}
