<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use Closure;
use Cycle\Database\Config\DatabaseConfig as CycleDatabaseConfig;
use Cycle\Database\Config\SQLite\MemoryConnectionConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\DatabaseInterface as CycleDatabaseInterface;
use Cycle\Database\DatabaseManager as CycleDatabaseManager;
use Cycle\Database\Driver\DriverInterface;
use DI\Container;
use ON\Application;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Support\ServiceResolverInterface;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\Container\DataRuntimeFactory;
use ON\DB\Cycle\CycleDatabase;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseManager;
use ON\DB\DatabaseStore;
use ON\DB\PdoDatabase;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

#[RequiresPhpExtension('pdo_sqlite')]
final class DataRuntimeFactoryTest extends TestCase
{
	public function testFactoryBuildsExecutableRuntimeFromDefaultPdoDatabaseAndGateway(): void
	{
		$config = new DatabaseConfig();
		$config->addDatabase(
			name: 'main',
			dsn: 'sqlite::memory:',
			prefix: 'app_',
			insert_returning: false,
		);
		$store = new DatabaseStore();
		$container = new Container();
		$container->set(DatabaseConfig::class, $config);
		$manager = new DatabaseManager($config, $container, $store);

		$pdoDb = $manager->getDatabase();
		$this->assertInstanceOf(PdoDatabase::class, $pdoDb);
		$this->assertSame('app_', $pdoDb->getPrefix());
		$this->assertFalse($pdoDb->getInsertReturning());
		/** @var PDO $pdo */
		$pdo = $pdoDb->getConnection();
		$pdo->exec('CREATE TABLE app_item (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$pdo->exec("INSERT INTO app_item (name) VALUES ('alpha'), ('beta')");

		$app = $this->createMock(Application::class);
		$app->method('hasExtension')->with('data')->willReturn(false);

		$container->set(Application::class, $app);
		$container->set(DatabaseManager::class, $manager);
		$container->set(ConversionGateway::class, ConversionGateway::createDefault());

		$runtime = (new DataRuntimeFactory())($container);
		$this->assertInstanceOf(DataRuntime::class, $runtime);

		$definitions = new Definitions();
		$definitions->collection('item')
			->table('item')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();
		$registry = $definitions->build();

		$query = $runtime->query($registry->getCollection('item'));
		$this->assertTrue($query->isExecutable());
		$this->assertSame([
			['id' => 1, 'name' => 'alpha'],
			['id' => 2, 'name' => 'beta'],
		], $query->select($query->id, $query->name)->orderBy($query->id->asc())->fetchAll());

		$connection = DataRuntimeFactory::connectionFromDatabase($pdoDb);
		$this->assertSame('app_', $connection->tablePrefix());
		$this->assertFalse($connection->insertReturningOverride());
	}

	public function testFactoryWiresSharedBehaviorResolverAndServiceResolverIntoDataRuntime(): void
	{
		$config = new DatabaseConfig();
		$config->addDatabase(name: 'main', dsn: 'sqlite::memory:');
		$store = new DatabaseStore();
		$container = new Container();
		$container->set(DatabaseConfig::class, $config);
		$manager = new DatabaseManager($config, $container, $store);

		/** @var PDO $pdo */
		$pdo = $manager->getDatabase()->getConnection();
		$pdo->exec('CREATE TABLE item (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$pdo->exec("INSERT INTO item (name) VALUES ('alpha')");

		$app = $this->createMock(Application::class);
		$app->method('hasExtension')->with('data')->willReturn(false);

		$calls = [];
		$probe = new class ($calls) extends Behavior {
			/** @param list<string> $calls */
			public function __construct(private array &$calls)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->calls[] = $context->collection->getName() . ':' . ($options['tag'] ?? '');

				return $next($context);
			}
		};

		$services = new ContainerServiceResolver($container);
		$behaviors = new BehaviorResolver($services);
		$container->set(Application::class, $app);
		$container->set(DatabaseManager::class, $manager);
		$container->set(ConversionGateway::class, ConversionGateway::createDefault());
		$container->set(ServiceResolverInterface::class, $services);
		$container->set(BehaviorResolver::class, $behaviors);
		$container->set($probe::class, $probe);

		$runtime = (new DataRuntimeFactory())($container);

		// Register runtime-only behavior AFTER DataRuntimeFactory created $runtime;
		// both $runtime and $runtime->forUser(...) must observe it via the shared BehaviorResolver.
		$behaviors->registerForCollection('item', $probe::class, ['tag' => 'shared']);

		$definitions = new Definitions();
		$definitions->collection('item')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();
		$registry = $definitions->build($services);

		$query = $runtime->query($registry->getCollection('item'));
		$query->select($query->name)->fetchAll();

		$userQuery = $runtime->forUser((object) ['id' => 1])->query($registry->getCollection('item'));
		$userQuery->select($userQuery->name)->fetchAll();

		$this->assertSame(['item:shared', 'item:shared'], $calls);
	}

	public function testDataRuntimeRespectsScopedDatabaseInstances(): void
	{
		$config = new DatabaseConfig();
		$config->addDatabase(name: 'main', dsn: 'sqlite::memory:');
		$store = new DatabaseStore();
		$container = new Container();
		$container->set(DatabaseConfig::class, $config);
		$manager = new DatabaseManager($config, $container, $store);

		$startupPdo = $manager->getDatabase()->getConnection();
		$startupPdo->exec('CREATE TABLE item (id INTEGER PRIMARY KEY, name TEXT)');
		$startupPdo->exec("INSERT INTO item VALUES (1, 'startup')");

		$app = $this->createMock(Application::class);
		$app->method('hasExtension')->with('data')->willReturn(false);
		$container->set(Application::class, $app);
		$container->set(DatabaseManager::class, $manager);
		$container->set(ConversionGateway::class, ConversionGateway::createDefault());

		$runtime = (new DataRuntimeFactory())($container);

		$definitions = new Definitions();
		$definitions->collection('item')
			->table('item')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->end();
		$registry = $definitions->build();

		$scopedNames = $store->scoped(function () use ($manager, $runtime, $registry): array {
			$scopedDb = $manager->getDatabase();
			/** @var PDO $scopedPdo */
			$scopedPdo = $scopedDb->getConnection();
			$scopedPdo->exec('CREATE TABLE item (id INTEGER PRIMARY KEY, name TEXT)');
			$scopedPdo->exec("INSERT INTO item VALUES (10, 'request_scope')");

			$query = $runtime->query($registry->getCollection('item'));

			return $query->select($query->name)->fetchAll();
		});

		$this->assertSame([['name' => 'request_scope']], $scopedNames);

		// Outside the closed request scope, singleton DataRuntime falls back to startup connection cleanly.
		$afterQuery = $runtime->query($registry->getCollection('item'));
		$this->assertSame([['name' => 'startup']], $afterQuery->select($afterQuery->name)->fetchAll());
	}

	public function testFactoryBuildsExecutableRuntimeFromCycleDatabaseAndGateway(): void
	{
		if (! class_exists(CycleDatabaseManager::class)) {
			$this->markTestSkipped('Requires optional cycle/orm package.');
		}

		$cycleManager = new CycleDatabaseManager(new CycleDatabaseConfig([
			'default' => 'default',
			'databases' => [
				'default' => ['connection' => 'sqlite'],
			],
			'connections' => [
				'sqlite' => new SQLiteDriverConfig(
					connection: new MemoryConnectionConfig()
				),
			],
		]));
		$database = $cycleManager->database('default');
		$database->execute('CREATE TABLE item (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$database->execute("INSERT INTO item (name) VALUES ('alpha'), ('beta')");

		$cycle = $this->createMock(CycleDatabase::class);
		$cycle->method('getConnection')->willReturn($cycleManager);

		$dbManager = $this->createMock(DatabaseManager::class);
		$dbManager->method('getDatabase')->with(null)->willReturn($cycle);

		$app = $this->createMock(Application::class);
		$app->method('hasExtension')->with('data')->willReturn(false);

		$gateway = ConversionGateway::createDefault();

		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(
			static fn (string $id): bool => $id === DatabaseManager::class
		);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($app, $dbManager, $gateway): object {
				return match ($id) {
					Application::class => $app,
					DatabaseManager::class => $dbManager,
					ConversionGateway::class => $gateway,
					default => throw new RuntimeException("Unexpected service {$id}"),
				};
			}
		);

		$runtime = (new DataRuntimeFactory())($container);
		$this->assertInstanceOf(DataRuntime::class, $runtime);

		$definitions = new Definitions();
		$definitions->collection('item')
			->table('item')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();
		$registry = $definitions->build();

		$query = $runtime->query($registry->getCollection('item'));
		$this->assertTrue($query->isExecutable());

		$rows = $query->select($query->id, $query->name)->orderBy($query->id->asc())->fetchAll();
		$this->assertSame([
			['id' => 1, 'name' => 'alpha'],
			['id' => 2, 'name' => 'beta'],
		], $rows);
	}

	public function testConnectionFromCycleDatabasePreservesTablePrefix(): void
	{
		if (! class_exists(CycleDatabaseManager::class)) {
			$this->markTestSkipped('Requires optional cycle/orm package.');
		}

		$cycleManager = new CycleDatabaseManager(new CycleDatabaseConfig([
			'default' => 'default',
			'databases' => [
				'default' => ['connection' => 'sqlite', 'prefix' => 'app_'],
			],
			'connections' => [
				'sqlite' => new SQLiteDriverConfig(
					connection: new MemoryConnectionConfig()
				),
			],
		]));

		$connection = DataRuntimeFactory::connectionFromCycleDatabase($cycleManager->database('default'));

		$this->assertSame('app_', $connection->tablePrefix());
	}

	public function testConnectionFromCycleDatabaseRejectsUnsupportedDriver(): void
	{
		if (! class_exists(CycleDatabaseManager::class)) {
			$this->markTestSkipped('Requires optional cycle/orm package.');
		}

		$driver = $this->createMock(DriverInterface::class);
		$database = $this->createMock(CycleDatabaseInterface::class);
		$database->method('getDriver')->willReturn($driver);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('DataRuntime requires a Cycle PDO driver');

		DataRuntimeFactory::connectionFromCycleDatabase($database);
	}
}
