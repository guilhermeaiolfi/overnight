<?php

declare(strict_types=1);

namespace Tests\ON\DB\Command;

use DateTimeImmutable;
use DI\Container;
use FilesystemIterator;
use ON\Application;
use ON\Config\ConfigExtension;
use ON\Console\ConsoleExtension;
use ON\Container\ContainerExtension;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\DataIntegration\DataExtension;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\DB\Command\MigrateDownCommand;
use ON\DB\Command\MigrateStatusCommand;
use ON\DB\Command\MigrateUpCommand;
use ON\DB\Command\MigrateValidateCommand;
use ON\DB\Command\SchemaDiffCommand;
use ON\DB\Command\SchemaPushCommand;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseExtension;
use ON\DB\DatabaseManager;
use ON\DB\DatabaseStore;
use ON\DB\Migration\MigrationConfig;
use ON\Event\EventsExtension;
use ON\Extension\AbstractExtension;
use ON\Init\Init;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[RequiresPhpExtension('pdo_sqlite')]
final class SchemaCommandsTest extends TestCase
{
	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir() . '/overnight-cli-schema-' . bin2hex(random_bytes(8));
		mkdir($this->tempDir, 0777, true);
	}

	protected function tearDown(): void
	{
		Application::$instance = null;
		$this->removeDirectory($this->tempDir);
	}

	public function testSchemaPushDebugGuardDryRunDestructiveCheckAndDatabaseFiltering(): void
	{
		$dbFileMain = $this->tempDir . '/main.sqlite';
		$dbFileAnalytics = $this->tempDir . '/analytics.sqlite';

		$dbConfig = new DatabaseConfig();
		$dbConfig->addDatabase('main', 'sqlite:' . $dbFileMain);
		$dbConfig->addDatabase('analytics', 'sqlite:' . $dbFileAnalytics);

		$container = new Container();
		$container->set(DatabaseConfig::class, $dbConfig);
		$manager = new DatabaseManager($dbConfig, $container, new DatabaseStore());

		$registry = new Registry();
		$registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')->end()
			->field('legacy', 'string')->nullable(true)->end()
			->end();
		$registry->collection('metric')
			->database('analytics')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();

		$nonDebugApp = $this->createMock(Application::class);
		$nonDebugApp->method('isDebug')->willReturn(false);
		$nonDebugApp->method('hasExtension')->willReturn(false);

		$gateway = ConversionGateway::createDefault();
		$pushCommand = new SchemaPushCommand($manager, $dbConfig, $nonDebugApp, $registry, $gateway);
		$tester = new CommandTester($pushCommand);

		// Refuses without --force when debug is disabled.
		$this->assertSame(Command::FAILURE, $tester->execute([]));
		$this->assertStringContainsString('debug mode is disabled', $tester->getDisplay());

		// --dry-run succeeds in non-debug mode without touching DB.
		$this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
		$this->assertStringContainsString('CREATE TABLE', $tester->getDisplay());

		// --force applies changes for main database (does NOT create 'metric' from 'analytics').
		$this->assertSame(Command::SUCCESS, $tester->execute(['--force' => true]));
		/** @var PDO $mainPdo */
		$mainPdo = $manager->getDatabase('main')->getConnection();
		$this->assertNotFalse($mainPdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='user'")->fetchColumn());
		$this->assertFalse($mainPdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='metric'")->fetchColumn());

		// Targeting --database=analytics creates only 'metric'.
		$this->assertSame(Command::SUCCESS, $tester->execute(['--force' => true, '--database' => 'analytics']));
		/** @var PDO $analyticsPdo */
		$analyticsPdo = $manager->getDatabase('analytics')->getConnection();
		$this->assertNotFalse($analyticsPdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='metric'")->fetchColumn());

		// Now switch to debug app and remove 'legacy' column to trigger destructive drop protection.
		$registryWithoutLegacy = new Registry();
		$registryWithoutLegacy->collection('user')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')->end()
			->end();

		$debugApp = $this->createMock(Application::class);
		$debugApp->method('isDebug')->willReturn(true);
		$debugApp->method('hasExtension')->willReturn(false);

		$debugPush = new SchemaPushCommand($manager, $dbConfig, $debugApp, $registryWithoutLegacy, $gateway);
		$debugTester = new CommandTester($debugPush);

		// Blocks destructive change without --accept-data-loss.
		$this->assertSame(Command::FAILURE, $debugTester->execute([]));
		$this->assertStringContainsString('--accept-data-loss', $debugTester->getDisplay());

		// Succeeds with --accept-data-loss.
		$this->assertSame(Command::SUCCESS, $debugTester->execute(['--accept-data-loss' => true]));

		// Running again reports already in sync.
		$this->assertSame(Command::SUCCESS, $debugTester->execute([]));
		$this->assertStringContainsString('already in sync', $debugTester->getDisplay());
	}

	public function testFullMigrationCliRoundTripDiffStatusUpAliasesAndDown(): void
	{
		$migrationsDir = $this->tempDir . '/migrations';
		$dbConfig = new DatabaseConfig();
		$dbConfig->setMigrationConfig(new MigrationConfig($migrationsDir, 'migrations'));
		$dbConfig->addDatabase('main', 'sqlite:' . $this->tempDir . '/roundtrip.sqlite');

		$container = new Container();
		$container->set(DatabaseConfig::class, $dbConfig);
		$manager = new DatabaseManager($dbConfig, $container, new DatabaseStore());

		$registry = new Registry();
		$registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->maxLength(100)->end()
			->end();

		$app = $this->createMock(Application::class);
		$app->method('isDebug')->willReturn(true);
		$app->method('hasExtension')->willReturn(false);

		$gateway = ConversionGateway::createDefault();

		// --dry-run and --empty on schema:diff (does not write migration or .snapshot.json).
		$diffCommand = new SchemaDiffCommand($manager, $dbConfig, $registry, $gateway, $app);
		$diffTester = new CommandTester($diffCommand);

		$this->assertSame(Command::SUCCESS, $diffTester->execute(['name' => 'dry', '--dry-run' => true]));
		$this->assertStringContainsString('$ctx->schema()->createTable(', $diffTester->getDisplay());
		$this->assertStringNotContainsString('ReversibleMigrationInterface', $diffTester->getDisplay());
		$this->assertDirectoryDoesNotExist($migrationsDir);

		// Generate real reversible migration file + .snapshot.json.
		$this->assertSame(Command::SUCCESS, $diffTester->execute(['name' => 'create_post', '--reversible' => true]));
		$files = glob($migrationsDir . '/*_create_post.php') ?: [];
		$this->assertCount(1, $files);
		$this->assertFileExists($migrationsDir . '/.snapshot.json');

		// Immediate re-run compares against .snapshot.json -> no changes even before db:migrate:up!
		$this->assertSame(Command::SUCCESS, $diffTester->execute([]));
		$this->assertStringContainsString('No schema changes detected', $diffTester->getDisplay());

		// Empty template test.
		$this->assertSame(Command::SUCCESS, $diffTester->execute(['name' => 'seed_data', '--empty' => true, '--dry-run' => true]));
		$this->assertStringContainsString('Add forward migration statements here', $diffTester->getDisplay());

		// Status before running migrations shows 1 pending + 1 drift op.
		$statusCommand = (new MigrateStatusCommand($manager, $dbConfig, $app, $container))->setRegistry($registry, $gateway);
		$statusTester = new CommandTester($statusCommand);
		$this->assertSame(Command::SUCCESS, $statusTester->execute([]));
		$this->assertStringContainsString('pending', $statusTester->getDisplay());
		$this->assertStringContainsString('Schema drift:', $statusTester->getDisplay());

		// Register console commands cleanly and verify aliases 'migrate' and 'db:migrate:all'.
		$console = new ConsoleApplication();
		$upCommand = new MigrateUpCommand($manager, $dbConfig, $app);
		$downCommand = new MigrateDownCommand($manager, $dbConfig, $app);
		$validateCommand = new MigrateValidateCommand($manager, $dbConfig, $app);
		$console->addCommands([$upCommand, $downCommand, $statusCommand, $validateCommand]);

		$this->assertTrue($console->has('migrate'));
		$this->assertTrue($console->has('db:migrate:all'));
		$this->assertTrue($console->has('db:migrate:up'));
		$this->assertTrue($console->has('db:migrate:validate'));

		$upTester = new CommandTester($upCommand);
		$this->assertSame(Command::SUCCESS, $upTester->execute([]));
		$this->assertStringContainsString('Executed 1 migration', $upTester->getDisplay());

		// Status now reports database is in sync.
		$this->assertSame(Command::SUCCESS, $statusTester->execute([]));
		$this->assertStringContainsString('database is in sync', $statusTester->getDisplay());

		// Mutate registry (change column maxLength -> triggers SQLite 12-step rebuild) and generate second reversible migration.
		$registry->getCollection('post')->getField('title')->maxLength(255)->nullable(true);
		// Ensure second file gets a distinct timestamp/name and runs as batch 2.
		$this->assertSame(Command::SUCCESS, $diffTester->execute(['name' => 'alter_post', '--reversible' => true]));
		$alterFiles = glob($migrationsDir . '/*_alter_post.php') ?: [];
		$this->assertCount(1, $alterFiles);

		// Rename second migration if both happened within the same second so chronological order holds.
		$createBase = basename($files[0]);
		$alterBase = basename($alterFiles[0]);
		if (substr($createBase, 0, 15) === substr($alterBase, 0, 15)) {
			$dt = DateTimeImmutable::createFromFormat('Ymd_His', substr($alterBase, 0, 15));
			$newAlter = $migrationsDir . '/' . $dt->modify('+1 second')->format('Ymd_His') . '_alter_post.php';
			rename($alterFiles[0], $newAlter);
		}

		$this->assertSame(Command::SUCCESS, $upTester->execute([]));
		$this->assertSame(Command::SUCCESS, $statusTester->execute([]));
		$this->assertStringContainsString('database is in sync', $statusTester->getDisplay());

		// Roll back latest batch.
		$downTester = new CommandTester($downCommand);
		$this->assertSame(Command::SUCCESS, $downTester->execute(['--batch' => true]));
		$this->assertStringContainsString('Rolled back 1 migration', $downTester->getDisplay());

		$this->assertSame(Command::SUCCESS, $statusTester->execute([]));
		$this->assertStringContainsString('Schema drift:', $statusTester->getDisplay());
	}

	public function testSchemaDiffWorksOfflineWithoutConfiguredDatabasesAndSupportsSqlDialectAndFromDb(): void
	{
		$migrationsDir = $this->tempDir . '/offline-migrations';
		$emptyDbConfig = new DatabaseConfig();
		$emptyDbConfig->setMigrationConfig(new MigrationConfig($migrationsDir, 'migrations'));

		$emptyContainer = new Container();
		$emptyContainer->set(DatabaseConfig::class, $emptyDbConfig);
		$emptyManager = new DatabaseManager($emptyDbConfig, $emptyContainer, new DatabaseStore());

		$registry = new Registry();
		$registry->collection('article')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->maxLength(120)->end()
			->end();

		$app = $this->createMock(Application::class);
		$app->method('isDebug')->willReturn(true);
		$app->method('hasExtension')->willReturn(false);
		$gateway = ConversionGateway::createDefault();

		$offlineDiff = new SchemaDiffCommand($emptyManager, $emptyDbConfig, $registry, $gateway, $app);
		$offlineTester = new CommandTester($offlineDiff);

		// --dialect without --sql is rejected cleanly.
		$this->assertSame(Command::FAILURE, $offlineTester->execute(['--dialect' => 'pgsql']));
		$this->assertStringContainsString('only be used together with --sql', $offlineTester->getDisplay());

		// --sql --dialect=pgsql generates offline SQL without any DB configured.
		$this->assertSame(Command::SUCCESS, $offlineTester->execute([
			'name' => 'pg_init',
			'--sql' => true,
			'--dialect' => 'pgsql',
			'--dry-run' => true,
		]));
		$this->assertStringContainsString('CREATE TABLE "article"', $offlineTester->getDisplay());

		// Default portable schema:diff succeeds offline and saves .snapshot.json.
		$this->assertSame(Command::SUCCESS, $offlineTester->execute(['name' => 'init_article']));
		$this->assertFileExists($migrationsDir . '/.snapshot.json');
		$this->assertCount(1, glob($migrationsDir . '/*_init_article.php') ?: []);

		// With an empty live SQLite DB, --from-db still sees the diff even though .snapshot.json already matches.
		$liveDbConfig = new DatabaseConfig();
		$liveDbConfig->setMigrationConfig(new MigrationConfig($migrationsDir, 'migrations'));
		$liveDbConfig->addDatabase('main', 'sqlite:' . $this->tempDir . '/live.sqlite');

		$liveContainer = new Container();
		$liveContainer->set(DatabaseConfig::class, $liveDbConfig);
		$liveManager = new DatabaseManager($liveDbConfig, $liveContainer, new DatabaseStore());

		$liveDiff = new SchemaDiffCommand($liveManager, $liveDbConfig, $registry, $gateway, $app);
		$liveTester = new CommandTester($liveDiff);

		$this->assertSame(Command::SUCCESS, $liveTester->execute([]));
		$this->assertStringContainsString('No schema changes detected', $liveTester->getDisplay());

		$this->assertSame(Command::SUCCESS, $liveTester->execute([
			'name' => 'from_db',
			'--from-db' => true,
			'--dry-run' => true,
		]));
		$this->assertStringContainsString('$ctx->schema()->createTable(\'article\'', $liveTester->getDisplay());
	}

	public function testMigrateValidateCommandDetectsEditsWarnsInStatusBypassViaNoValidateAndRehashes(): void
	{
		$migrationsDir = $this->tempDir . '/validate-migrations';
		$dbConfig = new DatabaseConfig();
		$dbConfig->setMigrationConfig(new MigrationConfig($migrationsDir, 'migrations'));
		$dbConfig->addDatabase('main', 'sqlite:' . $this->tempDir . '/validate.sqlite');

		$container = new Container();
		$container->set(DatabaseConfig::class, $dbConfig);
		$manager = new DatabaseManager($dbConfig, $container, new DatabaseStore());

		$app = $this->createMock(Application::class);
		$app->method('isDebug')->willReturn(true);
		$app->method('hasExtension')->willReturn(false);

		mkdir($migrationsDir, 0777, true);
		$firstPath = $migrationsDir . '/20260101_000001_init.php';
		file_put_contents(
			$firstPath,
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('CREATE TABLE items (id INTEGER PRIMARY KEY)');
	}
};
PHP,
		);

		$upTester = new CommandTester(new MigrateUpCommand($manager, $dbConfig, $app));
		$validateTester = new CommandTester(new MigrateValidateCommand($manager, $dbConfig, $app));
		$statusTester = new CommandTester(new MigrateStatusCommand($manager, $dbConfig, $app, $container));

		$this->assertSame(Command::SUCCESS, $upTester->execute([]));
		$this->assertSame(Command::SUCCESS, $validateTester->execute([]));
		$this->assertStringContainsString('All executed migrations match their recorded checksums', $validateTester->getDisplay());

		// Modify executed migration on disk.
		file_put_contents(
			$firstPath,
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, note TEXT)');
	}
};
PHP,
		);

		$this->assertSame(Command::FAILURE, $validateTester->execute([]));
		$this->assertStringContainsString('20260101_000001_init (modified after execution)', $validateTester->getDisplay());

		$this->assertSame(Command::SUCCESS, $statusTester->execute([]));
		$this->assertStringContainsString('modified checksums', $statusTester->getDisplay());

		// Add second pending migration; running with --no-validate succeeds, then --rehash clears validation issues.
		file_put_contents(
			$migrationsDir . '/20260101_000002_more.php',
			<<<'PHP'
<?php

declare(strict_types=1);

use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
	public function up(MigrationContext $ctx): void
	{
		$ctx->sql('CREATE TABLE more_items (id INTEGER PRIMARY KEY)');
	}
};
PHP,
		);

		$this->assertSame(Command::SUCCESS, $upTester->execute(['--no-validate' => true]));
		$this->assertSame(Command::SUCCESS, $validateTester->execute(['--rehash' => true]));
		$this->assertStringContainsString('Updated checksum for 1 migration(s)', $validateTester->getDisplay());
		$this->assertSame(Command::SUCCESS, $validateTester->execute([]));
	}

	public function testFullApplicationBootsWithPdoOnlyAndRegistersNativeSchemaCommands(): void
	{
		mkdir($this->tempDir . '/config', 0777, true);
		file_put_contents($this->tempDir . '/.env', "APP_DEBUG=false\nAPP_ENV=testing\n");
		file_put_contents(
			$this->tempDir . '/config/database.all.php',
			<<<'PHP'
<?php
$config = new ON\DB\DatabaseConfig();
$config->addDatabase('main', 'sqlite:var/app.sqlite');
return $config;
PHP,
		);

		$app = new Application([
			'paths' => ['project' => $this->tempDir],
			'extensions' => [
				ConfigExtension::class => [],
				ContainerExtension::class => [],
				EventsExtension::class => [],
				DataExtension::class => [],
				DatabaseExtension::class => [],
				ConsoleExtension::class => [],
				SchemaCommandProbeExtension::class => [],
			],
			'disable_dotenv' => true,
			'debug' => false,
		]);

		/** @var ConsoleExtension $consoleExt */
		$consoleExt = $app->ext('console');
		$consoleExt->flush();
		$console = $consoleExt->getConsoleApp();

		$this->assertTrue($console->has('schema:push'));
		$this->assertTrue($console->has('schema:diff'));
		$this->assertTrue($console->has('db:migrate:up'));
		$this->assertTrue($console->has('migrate'));
		$this->assertTrue($console->has('db:migrate:all'));
		$this->assertTrue($console->has('db:migrate:down'));
		$this->assertTrue($console->has('db:migrate:status'));
		$this->assertTrue($console->has('db:migrate:validate'));

		$statusTester = new CommandTester($console->find('db:migrate:status'));
		$this->assertSame(Command::SUCCESS, $statusTester->execute([]));
		$this->assertStringContainsString('Schema drift:', $statusTester->getDisplay());

		$pushTester = new CommandTester($console->find('schema:push'));
		$this->assertSame(Command::SUCCESS, $pushTester->execute(['--force' => true]));

		$this->assertSame(Command::SUCCESS, $statusTester->execute([]));
		$this->assertStringContainsString('database is in sync', $statusTester->getDisplay());

		/** @var DatabaseManager $dbManager */
		$dbManager = $app->ext('container')->getContainer()->get(DatabaseManager::class);
		/** @var PDO $pdo */
		$pdo = $dbManager->getDatabase()->getConnection();
		$this->assertNotFalse($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='note'")->fetchColumn());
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

final class SchemaCommandProbeExtension extends AbstractExtension
{
	public function register(Init $init): void
	{
		$init->on(DataDefinitionConfigureEvent::class, static function (DataDefinitionConfigureEvent $event): void {
			$event->registry->collection('note')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('body', 'string')->end()
				->end();
		});
	}
}
