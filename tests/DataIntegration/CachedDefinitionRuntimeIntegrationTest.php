<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\SQLite\MemoryConnectionConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\DatabaseManager;
use Cycle\ORM\Schema\GeneratedField as CycleGeneratedField;
use Cycle\Schema\Registry as CycleRegistry;
use FilesystemIterator;
use ON\Config\ConfigExtension;
use ON\Container\ContainerExtension;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Policy\AllowAllPolicy;
use ON\DataIntegration\DataExtension;
use ON\DataIntegration\Definition\DefinitionCache;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\DB\Cycle\Schema\CycleRegistryGenerator;
use ON\DB\DatabaseConfig as OvernightDatabaseConfig;
use ON\DB\DatabaseExtension;
use ON\Event\EventsExtension;
use ON\Extension\AbstractExtension;
use ON\Init\Init;
use ON\RestApi\Addon\RevisionAddon;
use ON\RestApi\RestApiConfig;
use ON\RestApi\RestApiExtension;
use ON\RestApi\Support\PrimaryKey;
use ON\Testing\TestApplication;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Cold build → cache → warm boot: Cycle + RestApi metadata without definition listeners.
 */
final class CachedDefinitionRuntimeIntegrationTest extends TestCase
{
	private string $projectDir;

	protected function setUp(): void
	{
		$this->projectDir = sys_get_temp_dir() . '/overnight-cached-def-' . bin2hex(random_bytes(8));
		mkdir($this->projectDir, 0777, true);
		CachedDefinitionProbeExtension::reset();
	}

	protected function tearDown(): void
	{
		CachedDefinitionProbeExtension::reset();
		parent::tearDown();
		gc_collect_cycles();
		$this->removeDirectory($this->projectDir);
	}

	public function testWarmBootServesCycleAndRestApiWithoutDefinitionListeners(): void
	{
		$cold = $this->bootApplication();
		$coldRegistry = $cold->registry();
		$cache = $cold->service(DefinitionCache::class);

		$this->assertSame(1, CachedDefinitionProbeExtension::$configureCalls);
		$this->assertFileExists($cache->getFile());
		$this->assertTrue($coldRegistry->hasCollection('user'));
		$this->assertTrue($coldRegistry->hasCollection('post'));

		CachedDefinitionProbeExtension::reset();

		$warmRegistry = $this->bootApplication()->registry();

		$this->assertSame(0, CachedDefinitionProbeExtension::$configureCalls);
		$this->assertTrue($warmRegistry->hasCollection('user'));
		$this->assertTrue($warmRegistry->hasCollection('post'));
		$this->assertSame($coldRegistry->toArray(), $warmRegistry->toArray());

		$user = $warmRegistry->getCollection('user');
		$post = $warmRegistry->getCollection('post');
		$this->assertNotNull($user);
		$this->assertNotNull($post);

		$pk = PrimaryKey::of($user);
		$this->assertSame(['id'], $pk->getFieldNames());
		$this->assertSame(['id' => 7], $pk->getValue(7)->getValues());

		$author = $post->getRelation('author');
		$this->assertNotNull($author);
		$this->assertSame(['user_id'], $author->getInnerKeys());
		$this->assertSame('user', $author->getCollectionName());

		$posts = $user->getRelation('posts');
		$this->assertNotNull($posts);
		$this->assertTrue($posts->getCardinality()->isMany());

		$tags = $post->getRelation('tags');
		$this->assertInstanceOf(M2MRelation::class, $tags);
		$this->assertTrue($tags->isJunction());
		$this->assertSame('post_tag', $tags->getThrough()->getCollectionName());

		$cycle = (new CycleRegistryGenerator($warmRegistry))->run($this->createCycleRegistry());
		$id = $cycle->getEntity('user')->getFields()->get('id');
		$this->assertTrue($id->isPrimary());
		$this->assertSame(CycleGeneratedField::ON_INSERT, $id->getGenerated());

		$authorRel = $cycle->getEntity('post')->getRelations()->get('author');
		$this->assertSame('belongsTo', $authorRel->getType());
		$this->assertSame('user', $authorRel->getTarget());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testColdAndWarmBootRegisterRevisionAddonAtRuntimeWithoutMutatingSealedRegistry(): void
	{
		$dbPath = $this->projectDir . '/runtime-revisions.sqlite';
		$pdo = new PDO('sqlite:' . $dbPath);
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE user (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE post (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, title TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE tag (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE post_tag (post_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (post_id, tag_id))');
		$pdo->exec('CREATE TABLE revisions (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			collection TEXT NOT NULL,
			item_id TEXT NOT NULL,
			action TEXT NOT NULL,
			data TEXT,
			delta TEXT,
			parent INTEGER,
			created_at TEXT NOT NULL
		)');

		// Cold boot: builds Definitions, writes DefinitionCache, registers RevisionAddon on shared BehaviorResolver.
		$cold = $this->bootApplicationWithRevisions($dbPath);
		$this->assertSame(1, CachedDefinitionProbeExtension::$configureCalls);

		$coldRegistry = $cold->registry();
		$coldUser = $coldRegistry->getCollection('user');
		$this->assertNotNull($coldUser);
		$this->assertFalse(BehaviorResolver::has($coldUser, RevisionAddon::class));
		$this->assertArrayNotHasKey(RevisionAddon::class, $coldUser->getMetadata(DefinitionMetadata::BEHAVIORS, []));

		$coldRuntime = $cold->service(DataRuntime::class);
		$coldSession = $coldRuntime->forUser((object) ['id' => 1])->session();
		$coldSession->create(['email' => 'ada@example.com'], $coldUser);
		$coldSession->flush();

		$coldRevisions = $pdo->query('SELECT collection, action, item_id FROM revisions ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
		$this->assertCount(1, $coldRevisions);
		$this->assertSame(['collection' => 'user', 'action' => 'create', 'item_id' => '1'], $coldRevisions[0]);

		// Warm boot: skips DataDefinitionConfigureEvent, loads sealed Registry from cache, still registers RevisionAddon.
		CachedDefinitionProbeExtension::reset();
		$warm = $this->bootApplicationWithRevisions($dbPath);
		$this->assertSame(0, CachedDefinitionProbeExtension::$configureCalls);

		$warmRegistry = $warm->registry();
		$warmUser = $warmRegistry->getCollection('user');
		$this->assertNotNull($warmUser);
		$this->assertFalse(BehaviorResolver::has($warmUser, RevisionAddon::class));
		$this->assertSame($coldRegistry->toArray(), $warmRegistry->toArray());

		$warmRuntime = $warm->service(DataRuntime::class);
		$warmSession = $warmRuntime->forUser((object) ['id' => 1])->session();
		$key = $warmUser->getKey(1);
		$warmSession->identify($warmUser, $key);
		$warmSession->getRecords()->get($key)?->mergeCleanValues(['id' => 1, 'email' => 'ada@example.com']);
		$warmSession->update(['id' => 1, 'email' => 'grace@example.com'], $warmUser)->identity($key);
		$warmSession->flush();

		$revisions = $pdo->query('SELECT collection, action, item_id, delta FROM revisions ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
		$this->assertCount(2, $revisions);
		$this->assertSame('update', $revisions[1]['action']);
		$this->assertSame(['email' => 'grace@example.com'], json_decode((string) $revisions[1]['delta'], true));

		// Release PDO handles before tearDown removes the temporary SQLite file on Windows.
		$pdo = null;
		$coldRuntime = null;
		$warmRuntime = null;
		$coldSession = null;
		$warmSession = null;
		$cold = null;
		$warm = null;
		$this->tearDownTestApplication();
		gc_collect_cycles();
	}

	private function bootApplicationWithRevisions(string $sqlitePath): TestApplication
	{
		return $this->bootApp(function (TestApplicationBuilder $builder) use ($sqlitePath): void {
			$builder->project($this->projectDir)
				->paths(['cache' => $this->projectDir . '/var/cache'])
				->debug(false)
				->withExtensions([
					ConfigExtension::class => [],
					ContainerExtension::class => [],
					DataExtension::class => [],
					DatabaseExtension::class => [],
					EventsExtension::class => [],
					RestApiExtension::class => [],
					CachedDefinitionProbeExtension::class => [],
				], replace: true)
				->withConfig(static function (ConfigExtension $config) use ($sqlitePath): void {
					$dbConfig = new OvernightDatabaseConfig();
					$dbConfig->addDatabase(
						name: 'main',
						dsn: 'sqlite:' . $sqlitePath,
					);
					$config->set(OvernightDatabaseConfig::class, $dbConfig);

					$restConfig = new RestApiConfig();
					$restConfig->set('addons', [RevisionAddon::class]);
					$config->set(RestApiConfig::class, $restConfig);
				});
		});
	}

	private function bootApplication(): TestApplication
	{
		return $this->bootApp(function (TestApplicationBuilder $builder): void {
			$builder->project($this->projectDir)
				->paths(['cache' => $this->projectDir . '/var/cache'])
				->debug(false)
				->withExtensions([
					ConfigExtension::class => [],
					ContainerExtension::class => [],
					DataExtension::class => [],
					DatabaseExtension::class => [],
					EventsExtension::class => [],
					CachedDefinitionProbeExtension::class => [],
				], replace: true);
		});
	}

	private function createCycleRegistry(): CycleRegistry
	{
		$dbal = new DatabaseManager(new DatabaseConfig([
			'default' => 'default',
			'databases' => [
				'default' => ['connection' => 'sqlite'],
			],
			'connections' => [
				'sqlite' => new SQLiteDriverConfig(
					connection: new MemoryConnectionConfig(),
				),
			],
		]));

		return new CycleRegistry($dbal);
	}

	private function removeDirectory(string $directory): void
	{
		if (! is_dir($directory)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($iterator as $item) {
			if ($item->isDir()) {
				rmdir($item->getPathname());
			} else {
				unlink($item->getPathname());
			}
		}

		rmdir($directory);
	}
}

final class CachedDefinitionProbeExtension extends AbstractExtension
{
	public static int $configureCalls = 0;

	public static function reset(): void
	{
		self::$configureCalls = 0;
	}

	public function register(Init $init): void
	{
		$init->on(DataDefinitionConfigureEvent::class, [$this, 'onConfigure']);
	}

	public function onConfigure(DataDefinitionConfigureEvent $event): void
	{
		self::$configureCalls++;

		$event->definitions->collection('user')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->end()
			->end();

		$event->definitions->collection('post')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'primary')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->nullable(true)->end()
			->relation('tags', M2MRelation::class)
				->collection('tag')
				->innerKey('id')->outerKey('id')
				->through('post_tag')
					->innerKey('post_id')->outerKey('tag_id')
					->end()
				->end()
			->end();

		$event->definitions->collection('tag')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'primary')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();

		$event->definitions->collection('post_tag')
			->policy(AllowAllPolicy::class)
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
	}
}
