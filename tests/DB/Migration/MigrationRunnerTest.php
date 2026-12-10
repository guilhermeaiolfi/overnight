<?php

declare(strict_types=1);

namespace Tests\ON\DB\Migration;

use FilesystemIterator;
use InvalidArgumentException;
use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Pdo\PdoConnection;
use ON\DB\Migration\MigrationConfig;
use ON\DB\Migration\MigrationRecord;
use ON\DB\Migration\MigrationRunner;
use ON\DB\Migration\MigrationValidationIssue;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

#[RequiresPhpExtension('pdo_sqlite')]
final class MigrationRunnerTest extends TestCase
{
	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir() . '/overnight-migrations-' . bin2hex(random_bytes(8));
		mkdir($this->tempDir, 0777, true);
	}

	protected function tearDown(): void
	{
		$this->removeDirectory($this->tempDir);
	}

	public function testMigrationConfigSupportsSetStateAndValidatesTable(): void
	{
		$config = new MigrationConfig('db/migrations', 'schema_versions');
		$exported = var_export($config, true);
		/** @var MigrationConfig $restored */
		$restored = eval('return ' . $exported . ';');

		$this->assertInstanceOf(MigrationConfig::class, $restored);
		$this->assertSame('db/migrations', $restored->getDirectory());
		$this->assertSame('schema_versions', $restored->getTable());

		$this->expectException(InvalidArgumentException::class);
		new MigrationConfig('migrations', 'bad table');
	}

	public function testMigrateUpAutoInitializesPrefixedTrackingTableBatchesStepAndDataBackfill(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'), tablePrefix: 'app_');
		$config = new MigrationConfig($this->tempDir, 'migrations');
		$runner = new MigrationRunner($connection, $config);

		$initialStatus = $runner->status();
		$this->assertFalse($initialStatus->tableExists);
		$this->assertSame([], $initialStatus->executed);

		$this->writeMigration(
			'20260101_000001_create_users',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;
use ON\DB\Migration\ReversibleMigrationInterface;

return new class () extends AbstractMigration implements ReversibleMigrationInterface {
	public function description(): string
	{
		return 'Create users table';
	}

	public function up(MigrationContext $ctx): void
	{
		$prefix = $ctx->tablePrefix();
		$ctx->sql("CREATE TABLE {$prefix}users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'member')");
		$ctx->sql("INSERT INTO {$prefix}users (name) VALUES (?)", ['Alice']);
	}

	public function down(MigrationContext $ctx): void
	{
		$prefix = $ctx->tablePrefix();
		$ctx->sql("DROP TABLE {$prefix}users");
	}
};
PHP,
		);

		$this->writeMigration(
			'20260101_000002_backfill_roles',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;
use ON\DB\Migration\ReversibleMigrationInterface;

return new class () extends AbstractMigration implements ReversibleMigrationInterface {
	public function description(): string
	{
		return 'Backfill user role via PHP';
	}

	public function up(MigrationContext $ctx): void
	{
		$rows = $ctx->fetchAll('SELECT id, name FROM ' . $ctx->tablePrefix() . 'users');
		foreach ($rows as $row) {
			if ($row['name'] === 'Alice') {
				$stmt = $ctx->pdo()->prepare('UPDATE ' . $ctx->tablePrefix() . 'users SET role = ? WHERE id = ?');
				$stmt->execute(['admin', $row['id']]);
			}
		}
	}

	public function down(MigrationContext $ctx): void
	{
		$ctx->sql('UPDATE ' . $ctx->tablePrefix() . "users SET role = 'member'");
	}
};
PHP,
		);

		$statusBefore = $runner->status();
		$this->assertCount(2, $statusBefore->pending);

		// Partial --step=1 runs first migration in batch 1.
		$firstRun = $runner->migrateUp(step: 1);
		$this->assertCount(1, $firstRun);
		$this->assertSame('20260101_000001_create_users', $firstRun[0]->version);
		$this->assertSame('Create users table', $firstRun[0]->description);
		$this->assertSame(1, $firstRun[0]->batch);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $firstRun[0]->executedAt);
		$this->assertGreaterThanOrEqual(0, $firstRun[0]->executionTimeMs);

		// Second run puts remaining migration in batch 2 and executes PHP backfill.
		$secondRun = $runner->migrateUp();
		$this->assertCount(1, $secondRun);
		$this->assertSame('20260101_000002_backfill_roles', $secondRun[0]->version);
		$this->assertSame(2, $secondRun[0]->batch);

		$user = $connection->fetchOne('SELECT name, role FROM app_users WHERE name = ?', ['Alice']);
		$this->assertSame(['name' => 'Alice', 'role' => 'admin'], $user);

		// Tracking table has prefix app_migrations.
		$tracked = $connection->fetchAll('SELECT version, batch FROM app_migrations ORDER BY batch, version');
		$this->assertCount(2, $tracked);

		// Step rollback only reverts batch 2.
		$downOne = $runner->migrateDown(step: 1);
		$this->assertCount(1, $downOne);
		$this->assertSame('20260101_000002_backfill_roles', $downOne[0]->version);
		$userAfterDown = $connection->fetchOne('SELECT role FROM app_users WHERE name = ?', ['Alice']);
		$this->assertSame(['role' => 'member'], $userAfterDown);

		// Add another migration and run both pending together in batch 2, then rollback entire batch 2.
		$this->writeMigration(
			'20260101_000003_add_index',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;
use ON\DB\Migration\ReversibleMigrationInterface;

return new class () extends AbstractMigration implements ReversibleMigrationInterface {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('CREATE INDEX idx_users_name ON ' . $ctx->tablePrefix() . 'users (name)');
	}

	public function down(MigrationContext $ctx): void
	{
		$ctx->sql('DROP INDEX idx_users_name');
	}
};
PHP,
		);

		$thirdRun = $runner->migrateUp();
		$this->assertCount(2, $thirdRun);
		$this->assertSame(2, $thirdRun[0]->batch);
		$this->assertSame(2, $thirdRun[1]->batch);

		$rolledBatch = $runner->migrateDown(batch: true);
		$this->assertCount(2, $rolledBatch);
		$this->assertSame('20260101_000003_add_index', $rolledBatch[0]->version);
		$this->assertSame('20260101_000002_backfill_roles', $rolledBatch[1]->version);
		$this->assertCount(1, $runner->status()->executed);
	}

	public function testTransactionalFailureRollsBackAndLeavesTrackingClean(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$runner = new MigrationRunner($connection, new MigrationConfig($this->tempDir));

		$this->writeMigration(
			'20260101_000001_broken',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('CREATE TABLE tmp_items (id INTEGER PRIMARY KEY)');
		throw new RuntimeException('Simulated migration failure');
	}
};
PHP,
		);

		try {
			$runner->migrateUp();
			$this->fail('Expected migration failure.');
		} catch (RuntimeException $e) {
			$this->assertSame('Simulated migration failure', $e->getMessage());
		}

		$this->assertNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'tmp_items'"));
		$this->assertSame([], $runner->status()->executed);
	}

	public function testSqliteForeignKeysDisabledRestoresPragmaAndEnforcesForeignKeyCheck(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('PRAGMA foreign_keys = ON');
		$connection = new PdoConnection($pdo);
		$runner = new MigrationRunner($connection, new MigrationConfig($this->tempDir));

		$connection->execute('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
		$connection->execute("INSERT INTO authors VALUES (1, 'Ada')");
		$connection->execute('CREATE TABLE books (id INTEGER PRIMARY KEY, author_id INTEGER NOT NULL REFERENCES authors(id))');
		$connection->execute('INSERT INTO books VALUES (10, 1)');

		$this->writeMigration(
			'20260102_000001_rebuild_authors',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function requiresForeignKeysDisabled(): bool
	{
		return true;
	}

	public function up(MigrationContext $ctx): void
	{
		$fk = $ctx->fetchOne('PRAGMA foreign_keys');
		if ((int) ($fk['foreign_keys'] ?? 1) !== 0) {
			throw new RuntimeException('Expected foreign_keys PRAGMA to be disabled during rebuild.');
		}

		$ctx->sql('CREATE TABLE authors_new (id INTEGER PRIMARY KEY, name TEXT NOT NULL, bio TEXT)');
		$ctx->sql('INSERT INTO authors_new (id, name) SELECT id, name FROM authors');
		$ctx->sql('DROP TABLE authors');
		$ctx->sql('ALTER TABLE authors_new RENAME TO authors');
	}
};
PHP,
		);

		$applied = $runner->migrateUp();
		$this->assertCount(1, $applied);
		$this->assertSame(1, (int) ($connection->fetchOne('PRAGMA foreign_keys')['foreign_keys'] ?? 0));

		// A rebuild that leaves broken FKs must roll back via PRAGMA foreign_key_check AND still restore foreign_keys = ON.
		$this->writeMigration(
			'20260102_000002_break_fk',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function requiresForeignKeysDisabled(): bool
	{
		return true;
	}

	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('DELETE FROM authors WHERE id = 1');
	}
};
PHP,
		);

		try {
			$runner->migrateUp();
			$this->fail('Expected foreign_key_check failure.');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('Foreign key integrity check failed', $e->getMessage());
		}

		// PRAGMA foreign_keys restored to ON, and author row 1 rolled back intact!
		$this->assertSame(1, (int) ($connection->fetchOne('PRAGMA foreign_keys')['foreign_keys'] ?? 0));
		$this->assertNotNull($connection->fetchOne('SELECT id FROM authors WHERE id = 1'));
	}

	public function testMysqlImplicitDdlCommitDoesNotThrowNoActiveTransaction(): void
	{
		$pdo = new class () extends PDO {
			public bool $inTx = false;
			public int $begins = 0;
			public int $commits = 0;
			public int $rollbacks = 0;

			public function __construct()
			{
				parent::__construct('sqlite::memory:');
			}

			public function beginTransaction(): bool
			{
				$this->begins++;
				$this->inTx = true;

				return true;
			}

			public function inTransaction(): bool
			{
				return $this->inTx;
			}

			public function commit(): bool
			{
				if (! $this->inTx) {
					throw new PDOException('There is no active transaction');
				}
				$this->commits++;
				$this->inTx = false;

				return true;
			}

			public function rollBack(): bool
			{
				if (! $this->inTx) {
					throw new PDOException('There is no active transaction');
				}
				$this->rollbacks++;
				$this->inTx = false;

				return true;
			}
		};

		$connection = new class ($pdo) implements ConnectionInterface {
			public bool $trackingExists = false;
			/** @var list<MigrationRecord> */
			public array $recorded = [];

			public function __construct(
				private readonly PDO $pdo,
			) {
			}

			public function family(): DatabaseFamily
			{
				return DatabaseFamily::MySQL;
			}

			public function nativeDriver(): PDO
			{
				return $this->pdo;
			}

			public function isInTransaction(): bool
			{
				return $this->pdo->inTransaction();
			}

			public function tablePrefix(): string
			{
				return '';
			}

			public function fetchAll(string $sql, array $params = []): array
			{
				if (str_contains($sql, 'FROM `migrations`')) {
					return [];
				}

				return [];
			}

			public function fetchOne(string $sql, array $params = []): ?array
			{
				if (str_contains($sql, 'information_schema.tables')) {
					return $this->trackingExists ? ['TABLE_NAME' => 'migrations'] : null;
				}
				if (str_contains($sql, 'MAX(batch)')) {
					return ['max_batch' => 0];
				}

				return null;
			}

			public function iterate(string $sql, array $params = []): iterable
			{
				return [];
			}

			public function execute(string $sql, array $params = []): int
			{
				if (str_starts_with($sql, 'CREATE TABLE')) {
					$this->trackingExists = true;
				}
				if (str_starts_with($sql, 'ALTER TABLE') || str_starts_with($sql, 'CREATE TABLE')) {
					// Simulate MySQL/MariaDB implicit DDL commit clearing the active transaction!
					$this->pdo->inTx = false;
				}

				return 0;
			}

			public function lastInsertId(?string $sequence = null): string|false
			{
				return '0';
			}

			public function transaction(callable $callback): mixed
			{
				throw new RuntimeException('MySQL runner path must manage PDO transaction safely.');
			}
		};

		$this->writeMigration(
			'20260103_000001_mysql_ddl',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('ALTER TABLE users ADD COLUMN bio TEXT NULL');
	}
};
PHP,
		);

		$runner = new MigrationRunner($connection, new MigrationConfig($this->tempDir));
		$applied = $runner->migrateUp();

		$this->assertCount(1, $applied);
		$this->assertSame(1, $pdo->begins);
		$this->assertSame(0, $pdo->commits);
		$this->assertSame(0, $pdo->rollbacks);
	}

	public function testStatusReportsMissingFilesForExecutedRecords(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$runner = new MigrationRunner($connection, new MigrationConfig($this->tempDir));
		$runner->getRepository()->ensureTable();
		$runner->getRepository()->recordExecuted(new MigrationRecord(
			version: '20260101_000001_deleted',
			description: 'Deleted',
			batch: 1,
			executedAt: '2026-01-01 00:00:00',
			executionTimeMs: 5,
		));

		$status = $runner->status();
		$this->assertTrue($status->tableExists);
		$this->assertCount(1, $status->executed);
		$this->assertCount(1, $status->missingFiles);
		$this->assertSame('20260101_000001_deleted', $status->missingFiles[0]->version);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('migration file was not found');
		$runner->migrateDown(1);
	}

	public function testMigrateDownRejectsForwardOnlyMigration(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$runner = new MigrationRunner($connection, new MigrationConfig($this->tempDir));

		$this->writeMigration(
			'20260101_000001_forward_only',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
	}
};
PHP,
		);

		$applied = $runner->migrateUp();
		$this->assertCount(1, $applied);
		$this->assertNotSame('', $applied[0]->checksum);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('forward-only');
		$runner->migrateDown(1);
	}

	public function testChecksumValidationIgnoresFormattingDetectsEditsBlocksUpAndRehashes(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$runner = new MigrationRunner($connection, new MigrationConfig($this->tempDir));

		$path = $this->writeMigration(
			'20260101_000001_create_items',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
	}
};
PHP,
		);

		$runner->migrateUp();
		$this->assertSame([], $runner->validate());

		// Editing only comments/whitespace keeps the normalized token checksum unchanged.
		file_put_contents(
			$path,
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		// Explanatory comment should not trigger drift
		$ctx->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
	}
};
PHP,
		);
		$this->assertSame([], $runner->validate());

		// Modifying actual SQL changes the checksum and blocks further migrateUp() unless --no-validate or --rehash.
		file_put_contents(
			$path,
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, title TEXT)');
	}
};
PHP,
		);

		$issues = $runner->validate();
		$this->assertCount(1, $issues);
		$this->assertSame('20260101_000001_create_items', $issues[0]->version);
		$this->assertSame(MigrationValidationIssue::REASON_MODIFIED, $issues[0]->reason);
		$this->assertNotSame($issues[0]->expectedChecksum, $issues[0]->actualChecksum);

		$this->writeMigration(
			'20260101_000002_second',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('CREATE TABLE second_items (id INTEGER PRIMARY KEY)');
	}
};
PHP,
		);

		try {
			$runner->migrateUp();
			$this->fail('Expected validation failure before running second migration.');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('validation failed', $e->getMessage());
		}

		// Explicitly skipping validation allows pending migrations to run.
		$applied = $runner->migrateUp(validate: false);
		$this->assertCount(1, $applied);
		$this->assertSame('20260101_000002_second', $applied[0]->version);

		// Rehash updates stored checksum and clears validation errors.
		$this->assertSame(1, $runner->rehash());
		$this->assertSame([], $runner->validate());
	}

	public function testContextSchemaBuilderExecutesPortableCreateAndSqliteRebuildInsideForeignKeyTransaction(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('PRAGMA foreign_keys = ON');
		$connection = new PdoConnection($pdo, tablePrefix: 'app_');
		$runner = new MigrationRunner($connection, new MigrationConfig($this->tempDir));

		$this->writeMigration(
			'20260101_000001_create_posts',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->schema()->createTable('posts', function ($table): void {
			$table->id();
			$table->string('title', 150);
			$table->string('slug', 150)->unique();
		});
	}
};
PHP,
		);

		$this->writeMigration(
			'20260101_000002_alter_posts_rebuild',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\Data\Mapper\StorageType;
use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function requiresForeignKeysDisabled(): bool
	{
		return true;
	}

	public function up(MigrationContext $ctx): void
	{
		$ctx->schema()->alterTable('posts', function ($table): void {
			$table->alterColumn('title', StorageType::string(255))->nullable();
			$table->addColumn('body', StorageType::text())->nullable();
		});
	}
};
PHP,
		);

		$applied = $runner->migrateUp();
		$this->assertCount(2, $applied);
		$this->assertSame(1, (int) ($connection->fetchOne('PRAGMA foreign_keys')['foreign_keys'] ?? 0));

		$connection->execute("INSERT INTO app_posts (id, title, slug, body) VALUES (1, NULL, 'hello', 'world')");
		$row = $connection->fetchOne('SELECT title, slug, body FROM app_posts WHERE id = 1');
		$this->assertSame(['title' => null, 'slug' => 'hello', 'body' => 'world'], $row);
	}

	private function writeMigration(string $version, string $content): string
	{
		$path = $this->tempDir . DIRECTORY_SEPARATOR . $version . '.php';
		file_put_contents($path, str_replace("\r\n", "\n", $content));

		return $path;
	}

	private function removeDirectory(string $directory): void
	{
		if (! is_dir($directory)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $item) {
			$item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}
		@rmdir($directory);
	}
}
