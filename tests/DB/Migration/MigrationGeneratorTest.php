<?php

declare(strict_types=1);

namespace Tests\ON\DB\Migration;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Definition\Registry;
use ON\DB\Migration\MigrationConfig;
use ON\DB\Migration\MigrationGenerator;
use ON\DB\Migration\MigrationInterface;
use ON\DB\Migration\MigrationRunner;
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

	public function testRenderFromDiffGeneratesRunnableMigrationWithReverseDownAndRebuildFlag(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$synchronizer = new SchemaSynchronizer();
		$generator = new MigrationGenerator();

		// Initial table creation + round-trip via generated file.
		$registry = new Registry();
		$registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->maxLength(100)->end()
			->field('legacy_note', 'string')->nullable(true)->end()
			->end();

		$diffCreate = $synchronizer->diff($registry, $connection);
		$codeCreate = $generator->renderFromDiff($diffCreate, $connection, 'Create posts');
		$createPath = $generator->write($this->tempDir, '20260101_000001_create_posts', $codeCreate);

		$loadedCreate = require $createPath;
		$this->assertInstanceOf(MigrationInterface::class, $loadedCreate);
		$this->assertSame('Create posts', $loadedCreate->description());

		$runner = new MigrationRunner($connection, new MigrationConfig($this->tempDir));
		$runner->migrateUp();
		$this->assertNotNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'post'"));

		// Drop a column and change title maxLength/nullability -> SQLite 12-step rebuild -> requiresForeignKeysDisabled = true + irreversible comment.
		$registry2 = new Registry();
		$registry2->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->maxLength(255)->nullable(true)->end()
			->end();

		$diffAlter = $synchronizer->diff($registry2, $connection);
		$codeAlter = $generator->renderFromDiff($diffAlter, $connection, 'Alter post table');
		$this->assertStringContainsString('public function requiresForeignKeysDisabled(): bool', $codeAlter);
		$this->assertStringContainsString('WARNING:', $codeAlter);

		$alterPath = $generator->write($this->tempDir, '20260101_000002_alter_posts', $codeAlter);
		$loadedAlter = require $alterPath;
		$this->assertInstanceOf(MigrationInterface::class, $loadedAlter);
		$this->assertTrue($loadedAlter->requiresForeignKeysDisabled());

		$runner->migrateUp();
		$cols = $connection->fetchAll('PRAGMA table_info(post)');
		$this->assertSame(['id', 'title'], array_column($cols, 'name'));
	}

	public function testWriteAvoidsOverwritingExistingFileAndRenderEmptyWorks(): void
	{
		$generator = new MigrationGenerator();
		$code = $generator->renderEmpty('Custom step');

		$first = $generator->write($this->tempDir, '20260101_000000_custom', $code);
		$second = $generator->write($this->tempDir, '20260101_000000_custom', $code);

		$this->assertNotSame($first, $second);
		$this->assertFileExists($first);
		$this->assertFileExists($second);

		$migration = require $first;
		$this->assertInstanceOf(MigrationInterface::class, $migration);
		$this->assertSame('Custom step', $migration->description());
	}
}
