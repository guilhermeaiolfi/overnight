<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use FilesystemIterator;
use ON\Application;
use ON\Cache\CacheClearerRegistry;
use ON\Cache\CacheExtension;
use ON\Config\ConfigExtension;
use ON\Console\ConsoleExtension;
use ON\Container\ContainerExtension;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\Data\Behavior\Auditable;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Behavior\Slug;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\FieldTypeInterface;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Mapping;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\MappingRuntime;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\BranchNodeResolutionInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\Resolver\NodeResolverInterface;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Support\ServiceResolverInterface;
use ON\DataIntegration\Command\DefinitionsClearCommand;
use ON\DataIntegration\Command\DefinitionsWarmupCommand;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\DataExtension;
use ON\DataIntegration\Definition\DefinitionCache;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\After;
use ON\Init\Attribute\On;
use ON\Init\Init;
use ON\Init\InitException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;

final class DefinitionRegistryProviderTest extends TestCase
{
	private string $previousCwd;
	private string $projectDir;

	protected function setUp(): void
	{
		$this->previousCwd = getcwd();
		$this->projectDir = $this->createProjectDir();
		DataDefinitionProbeExtension::reset();
		FailingDataDefinitionExtension::reset();
		DslDefinitionProbeExtension::reset();
		OfflineDatabaseProbeExtension::reset();
	}

	protected function tearDown(): void
	{
		chdir($this->previousCwd);
		Application::$instance = null;
		Mapping::resetDefaultGateway();
		DataDefinitionProbeExtension::reset();
		FailingDataDefinitionExtension::reset();
		DslDefinitionProbeExtension::reset();
		OfflineDatabaseProbeExtension::reset();
		ConfiguredDataResolver::reset();
		$this->removeDirectory($this->projectDir);
	}

	public function testColdBuildDispatchesBuildEventWritesVersionedCacheAndReturnsSealedRegistry(): void
	{
		$app = $this->createApplication(debug: false);
		$container = $app->ext('container')->getContainer();

		$registry = $container->get(Registry::class);
		$cache = $container->get(DefinitionCache::class);
		$rawCacheFile = require $cache->getFile();

		$this->assertInstanceOf(Registry::class, $registry);
		$this->assertInstanceOf(ContainerServiceResolver::class, $container->get(ServiceResolverInterface::class));
		$this->assertSame(1, DataDefinitionProbeExtension::$configureCalls);
		$this->assertSame(1, DataDefinitionProbeExtension::$doneCalls);
		$this->assertFileExists($cache->getFile());
		$this->assertSame(['id'], $registry->getCollection('users')?->getPrimaryKey());
		$this->assertSame(DefinitionCache::CACHE_VERSION, $rawCacheFile['version'] ?? null);
		$this->assertSame($registry->toArray(), $rawCacheFile['registry'] ?? null);
		$this->assertSame($registry->toArray(), $cache->load());
		$this->assertSame($registry->toArray(), Registry::fromArray($cache->load())->toArray());
		$this->assertStringStartsWith("<?php\n\nreturn array (", file_get_contents($cache->getFile()) ?: '');

		$users = $registry->getCollection('users');
		$this->assertInstanceOf(Collection::class, $users);
		$this->expectException(SealedDefinitionException::class);
		$users->field('extra', 'string');
	}

	public function testWarmBuildLoadsCacheAndSkipsBuildEvent(): void
	{
		$cacheFile = $this->projectDir . '/var/cache/data-definitions.php';
		$this->writeProjectFiles(debug: false);
		(new DefinitionCache($cacheFile))->write($this->usersDefinitionArray('cached_users'));

		$app = $this->createApplication(writeFiles: false, debug: false);
		$registry = $app->ext('container')->getContainer()->get(Registry::class);

		$this->assertSame(0, DataDefinitionProbeExtension::$configureCalls);
		$this->assertSame(0, DataDefinitionProbeExtension::$doneCalls);
		$this->assertTrue($registry->hasCollection('cached_users'));
		$this->assertFalse($registry->hasCollection('users'));
	}

	public function testStaleLegacyUnversionedCacheIsRejectedAndRebuilt(): void
	{
		$cacheFile = $this->projectDir . '/var/cache/data-definitions.php';
		$this->writeProjectFiles(debug: false);
		if (! is_dir(dirname($cacheFile))) {
			mkdir(dirname($cacheFile), 0777, true);
		}
		// Legacy unversioned ON\DataIntegration\Definition\Registry::all() format
		$legacy = [
			'collections' => [
				'stale_users' => [
					'class' => 'ON\\DataIntegration\\Definition\\Collection',
					'primaryKey' => ['id'],
				],
			],
		];
		file_put_contents($cacheFile, "<?php\n\nreturn " . var_export($legacy, true) . ";\n");

		$app = $this->createApplication(writeFiles: false, debug: false);
		$container = $app->ext('container')->getContainer();
		$registry = $container->get(Registry::class);
		$cache = $container->get(DefinitionCache::class);

		$this->assertSame(1, DataDefinitionProbeExtension::$configureCalls);
		$this->assertTrue($registry->hasCollection('users'));
		$this->assertFalse($registry->hasCollection('stale_users'));
		$this->assertSame($registry->toArray(), $cache->load());

		// Subsequent warm boot succeeds cleanly from rebuilt canonical cache
		DataDefinitionProbeExtension::reset();
		$warmApp = $this->createApplication(writeFiles: false, debug: false);
		$warmRegistry = $warmApp->ext('container')->getContainer()->get(Registry::class);
		$this->assertSame(0, DataDefinitionProbeExtension::$configureCalls);
		$this->assertSame($registry->toArray(), $warmRegistry->toArray());
	}

	public function testTruncatedCacheIsRebuiltOnBoot(): void
	{
		$app = $this->createApplication(debug: false);
		$container = $app->ext('container')->getContainer();
		$cache = $container->get(DefinitionCache::class);
		$cache->write($this->usersDefinitionArray('stale_users'));
		file_put_contents($cache->getFile(), '<?php return [');

		$registry = $container->get(Registry::class);

		self::assertSame(1, DataDefinitionProbeExtension::$configureCalls);
		self::assertTrue($registry->hasCollection('users'));
		self::assertSame($registry->toArray(), $cache->load());
	}

	public function testStaleFrameworkVersionOrInvalidEnvelopeCacheIsRejectedAndRebuilt(): void
	{
		$cacheFile = $this->projectDir . '/var/cache/data-definitions.php';
		$this->writeProjectFiles(debug: false);
		if (! is_dir(dirname($cacheFile))) {
			mkdir(dirname($cacheFile), 0777, true);
		}

		$stalePayloads = [
			'older framework version' => [
				'version' => DefinitionCache::CACHE_VERSION - 1,
				'registry' => $this->usersDefinitionArray('stale_v1'),
			],
			'wrong ondata kind' => [
				'version' => DefinitionCache::CACHE_VERSION,
				'registry' => [
					'kind' => Definitions::FORMAT_KIND,
					'version' => Registry::FORMAT_VERSION,
					'collections' => [],
				],
			],
			'wrong ondata version' => [
				'version' => DefinitionCache::CACHE_VERSION,
				'registry' => [
					'kind' => Registry::FORMAT_KIND,
					'version' => Registry::FORMAT_VERSION + 99,
					'collections' => [],
				],
			],
			'corrupted non-array' => 'not-an-array',
		];

		foreach ($stalePayloads as $label => $stalePayload) {
			DataDefinitionProbeExtension::reset();
			file_put_contents($cacheFile, "<?php\n\nreturn " . var_export($stalePayload, true) . ";\n");

			$app = $this->createApplication(writeFiles: false, debug: false);
			$container = $app->ext('container')->getContainer();
			$registry = $container->get(Registry::class);

			$this->assertSame(1, DataDefinitionProbeExtension::$configureCalls, "Expected rebuild for {$label}");
			$this->assertTrue($registry->hasCollection('users'), "Expected live collection for {$label}");
			$this->assertSame($registry->toArray(), $container->get(DefinitionCache::class)->load(), "Expected rewritten cache for {$label}");
		}
	}

	public function testDebugModeIgnoresCachedDefinitionsAndRebuildsWithoutOverwritingCache(): void
	{
		$cacheFile = $this->projectDir . '/var/cache/data-definitions.php';
		$this->writeProjectFiles(debug: true);
		(new DefinitionCache($cacheFile))->write($this->usersDefinitionArray('cached_users'));
		$originalContent = file_get_contents($cacheFile);

		$app = $this->createApplication(writeFiles: false, debug: true);
		$registry = $app->ext('container')->getContainer()->get(Registry::class);

		$this->assertSame(1, DataDefinitionProbeExtension::$configureCalls);
		$this->assertTrue($registry->hasCollection('users'));
		$this->assertFalse($registry->hasCollection('cached_users'));
		$this->assertSame($originalContent, file_get_contents($cacheFile));
	}

	public function testDebugModeDoesNotWriteCacheFileOnColdBuild(): void
	{
		$app = $this->createApplication(debug: true);
		$container = $app->ext('container')->getContainer();
		$cache = $container->get(DefinitionCache::class);

		$registry = $container->get(Registry::class);

		$this->assertTrue($registry->hasCollection('users'));
		$this->assertFileDoesNotExist($cache->getFile());
	}

	public function testDefinitionCacheClearIsIdempotentWhenFileDoesNotExist(): void
	{
		$this->writeProjectFiles();
		$cache = new DefinitionCache($this->projectDir . '/var/cache/data-definitions.php');

		$this->assertNull($cache->load());

		$cache->clear();
		$cache->write($this->usersDefinitionArray('users'));
		$this->assertTrue($cache->exists());
		$this->assertSame($this->usersDefinitionArray('users'), $cache->load());

		$cache->clear();
		$this->assertFalse($cache->exists());
		$this->assertNull($cache->load());

		// Second clear must not warn or throw
		$cache->clear();
		$this->assertFalse($cache->exists());
	}

	public function testDefinitionCacheWriteRejectsNonCanonicalPayload(): void
	{
		$this->writeProjectFiles();
		$cache = new DefinitionCache($this->projectDir . '/var/cache/data-definitions.php');

		$this->expectException(InvalidDefinitionDataException::class);
		$cache->write(['collections' => []]);
	}

	public function testFailingDefinitionListenerDoesNotWriteCache(): void
	{
		$app = $this->createApplication(extraExtensions: [
			FailingDataDefinitionExtension::class => [],
		], debug: false);
		$container = $app->ext('container')->getContainer();
		$cache = $container->get(DefinitionCache::class);

		try {
			$container->get(Registry::class);
			$this->fail('Expected InitException was not thrown.');
		} catch (InitException $exception) {
			$this->assertSame(DataDefinitionConfigureEvent::class, $exception->getEvent());
			$this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());
			$this->assertSame('definition listener failed', $exception->getPrevious()->getMessage());
		}

		$this->assertSame(1, FailingDataDefinitionExtension::$configureCalls);
		$this->assertFileDoesNotExist($cache->getFile());
	}

	public function testExportRestoreSymmetry(): void
	{
		$definitions = new Definitions();
		DataDefinitionProbeExtension::defineUsers($definitions);

		$registry = $definitions->build();
		$exported = $registry->toArray();
		$restored = Registry::fromArray($exported);

		$this->assertSame($exported, $restored->toArray());
		$this->assertSame($restored->toArray(), Registry::fromArray($restored->toArray())->toArray());
	}

	public function testAtomicCacheWriteCreatesVersionedPhpFileWithoutTemporarySiblings(): void
	{
		$this->writeProjectFiles();
		$cache = new DefinitionCache($this->projectDir . '/var/cache/data-definitions.php');
		$canonical = $this->usersDefinitionArray('users');

		$cache->write($canonical);

		$this->assertFileExists($cache->getFile());
		$this->assertSame([
			'version' => DefinitionCache::CACHE_VERSION,
			'registry' => $canonical,
		], require $cache->getFile());
		$this->assertSame($canonical, $cache->load());
		$this->assertSame([], glob($cache->getFile() . '.*.tmp') ?: []);
	}

	public function testDslPolicyUseWithoutAndContainerServiceResolverRoundTripAcrossColdAndWarmBoot(): void
	{
		$coldApp = $this->createApplication(
			extraExtensions: [DslDefinitionProbeExtension::class => []],
			debug: false,
		);
		$coldRegistry = $coldApp->ext('container')->getContainer()->get(Registry::class);

		$this->assertSame(1, DslDefinitionProbeExtension::$registryDefineCalls);
		$this->assertSame(1, DslDefinitionProbeExtension::$registryAfterDefineCalls);
		$this->assertSame(2, DslDefinitionProbeExtension::$behaviorDefineCalls);
		$this->assertSame(2, DslDefinitionProbeExtension::$behaviorValidateCalls);

		$posts = $coldRegistry->getCollection('posts');
		$drafts = $coldRegistry->getCollection('drafts');
		$this->assertNotNull($posts);
		$this->assertNotNull($drafts);
		$this->assertSame(AllowAllPolicy::class, $posts->getMetadata(DefinitionMetadata::POLICY));
		$this->assertSame(
			[DslProbeBehavior::class => ['field' => 'custom_stamp']],
			$posts->getMetadata(DefinitionMetadata::BEHAVIORS),
		);
		$this->assertTrue($posts->hasField('custom_stamp'));
		$this->assertFalse($posts->hasField('default_stamp'));
		$this->assertNull($drafts->getMetadata(DefinitionMetadata::BEHAVIORS));
		$this->assertFalse($drafts->hasField('default_stamp'));
		$this->assertSame(
			[DslProbeRegistryBehavior::class => ['tag' => 'enabled']],
			$coldRegistry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS),
		);
		$this->assertSame('ok', $coldRegistry->getMetadata('dsl.afterDefine'));

		// Warm boot restores compiled policy/behavior metadata without re-running build hooks
		DslDefinitionProbeExtension::reset();
		$warmApp = $this->createApplication(
			writeFiles: false,
			extraExtensions: [DslDefinitionProbeExtension::class => []],
			debug: false,
		);
		$warmRegistry = $warmApp->ext('container')->getContainer()->get(Registry::class);

		$this->assertSame(0, DslDefinitionProbeExtension::$registryDefineCalls);
		$this->assertSame(0, DslDefinitionProbeExtension::$registryAfterDefineCalls);
		$this->assertSame(0, DslDefinitionProbeExtension::$behaviorDefineCalls);
		$this->assertSame(0, DslDefinitionProbeExtension::$behaviorValidateCalls);
		$this->assertSame($coldRegistry->toArray(), $warmRegistry->toArray());
		$this->assertSame(AllowAllPolicy::class, $warmRegistry->getCollection('posts')?->getMetadata(DefinitionMetadata::POLICY));
		$this->assertSame(
			[DslProbeBehavior::class => ['field' => 'custom_stamp']],
			$warmRegistry->getCollection('posts')?->getMetadata(DefinitionMetadata::BEHAVIORS),
		);
		$this->assertSame(
			[DslProbeRegistryBehavior::class => ['tag' => 'enabled']],
			$warmRegistry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS),
		);
	}

	public function testOfflineDefinitionBuildAndWarmupNeverOpenDatabaseConnection(): void
	{
		$app = $this->createApplication(
			extraExtensions: [OfflineDatabaseProbeExtension::class => []],
			debug: false,
		);
		$container = $app->ext('container')->getContainer();

		$registry = $container->get(Registry::class);

		$this->assertSame(0, OfflineDatabaseProbeExtension::$runtimeFactoryCalls);
		$this->assertTrue($registry->hasCollection('articles'));
		$this->assertTrue($registry->getCollection('articles')?->hasField('slug'));
		$this->assertTrue($registry->hasCollection(Auditable::LOG_COLLECTION));

		// CLI warmup must also stay strictly offline
		$exitCode = (new CommandTester($container->get(DefinitionsWarmupCommand::class)))->execute([]);
		$this->assertSame(Command::SUCCESS, $exitCode);
		$this->assertSame(0, OfflineDatabaseProbeExtension::$runtimeFactoryCalls);
	}

	public function testContainerCanResolveDefinitionCommands(): void
	{
		$app = $this->createApplication();
		$container = $app->ext('container')->getContainer();

		$this->assertInstanceOf(DefinitionsClearCommand::class, $container->get(DefinitionsClearCommand::class));
		$this->assertInstanceOf(DefinitionsWarmupCommand::class, $container->get(DefinitionsWarmupCommand::class));
	}

	public function testDefinitionCommandsClearAndWarmCacheIncludingOverStaleCache(): void
	{
		$app = $this->createApplication(debug: false);
		$container = $app->ext('container')->getContainer();
		$cache = $container->get(DefinitionCache::class);

		if (! is_dir(dirname($cache->getFile()))) {
			mkdir(dirname($cache->getFile()), 0777, true);
		}
		file_put_contents($cache->getFile(), "<?php\n\nreturn ['collections' => ['stale' => []]];\n");

		$this->assertSame(Command::SUCCESS, (new CommandTester($container->get(DefinitionsWarmupCommand::class)))->execute([]));
		$this->assertFileExists($cache->getFile());
		$loaded = $cache->load();
		$this->assertIsArray($loaded);
		$this->assertTrue(Registry::fromArray($loaded)->hasCollection('users'));
		$this->assertFalse(Registry::fromArray($loaded)->hasCollection('stale'));

		$this->assertSame(Command::SUCCESS, (new CommandTester($container->get(DefinitionsClearCommand::class)))->execute([]));
		$this->assertFileDoesNotExist($cache->getFile());
	}

	public function testFailedWarmupPreservesExistingValidCache(): void
	{
		$this->writeProjectFiles(debug: false);
		$cacheFile = $this->projectDir . '/var/cache/data-definitions.php';
		$canonical = $this->usersDefinitionArray('preserved_users');
		(new DefinitionCache($cacheFile))->write($canonical);

		$app = $this->createApplication(
			writeFiles: false,
			extraExtensions: [FailingDataDefinitionExtension::class => []],
			debug: false,
		);
		$container = $app->ext('container')->getContainer();

		try {
			(new CommandTester($container->get(DefinitionsWarmupCommand::class)))->execute([]);
			$this->fail('Expected InitException was not thrown.');
		} catch (InitException) {
		}

		$this->assertSame($canonical, $container->get(DefinitionCache::class)->load());
	}

	public function testCacheExtensionRegistersDataDefinitionClearer(): void
	{
		$app = $this->createApplication(includeCache: true);
		$registry = $app->ext('container')->getContainer()->get(CacheClearerRegistry::class);

		$this->assertTrue($registry->has('data-definitions'));
	}

	public function testCacheClearerClearsContainerManagedDefinitionCache(): void
	{
		$app = $this->createApplication(includeCache: true, debug: false);
		$container = $app->ext('container')->getContainer();
		$cache = $container->get(DefinitionCache::class);

		$container->get(Registry::class);
		$this->assertFileExists($cache->getFile());

		$container->get(CacheClearerRegistry::class)
			->get('data-definitions')
			->clear($container, new NullOutput());

		$this->assertFileDoesNotExist($cache->getFile());
		$this->assertFalse($cache->exists());
	}

	public function testContainerGatewayBecomesDefaultMapperGateway(): void
	{
		$app = $this->createApplication(includeMapperConfig: true);
		$gateway = $app->ext('container')->getContainer()->get(ConversionGateway::class);

		$this->assertSame($gateway, Mapping::getDefaultGateway());
		$this->assertTrue($gateway->getMapperManager()->has(ConfiguredDataFieldType::class));
		$this->assertTrue($gateway->getMapperManager()->has(ConfiguredDataResolver::class));
	}

	public function testPackageMapHelperUsesConfiguredDefaultGateway(): void
	{
		$this->createApplication(includeMapperConfig: true);

		$result = map(['code' => 'abc'])
			->from(StorageRepresentation::class)
			->to([]);

		$this->assertSame(['code' => 'configured:abc'], $result);
		$this->assertSame(1, ConfiguredDataResolver::$constructCalls);
		$this->assertSame(1, ConfiguredDataResolver::$resolveCalls);
	}

	/**
	 * @param array<class-string, array<string, mixed>> $extraExtensions
	 */
	private function createApplication(
		bool $writeFiles = true,
		bool $includeCache = false,
		bool $includeMapperConfig = false,
		array $extraExtensions = [],
		bool $debug = true,
	): Application {
		if ($writeFiles) {
			$this->writeProjectFiles($includeMapperConfig, $debug);
		}

		return new Application([
			'paths' => [
				'project' => $this->projectDir,
			],
			'extensions' => [
				ConfigExtension::class => [],
				ContainerExtension::class => [],
				...($includeCache ? [CacheExtension::class => []] : []),
				ConsoleExtension::class => [],
				DataExtension::class => [],
				DataDefinitionProbeExtension::class => [],
				...$extraExtensions,
			],
			'debug' => $debug,
		]);
	}

	private function writeProjectFiles(bool $includeMapperConfig = false, bool $debug = true): void
	{
		if (! is_dir($this->projectDir . '/config')) {
			mkdir($this->projectDir . '/config', 0777, true);
		}

		$debugFlag = $debug ? 'true' : 'false';
		file_put_contents($this->projectDir . '/.env', "APP_DEBUG={$debugFlag}\nAPP_ENV=testing\n");

		if (! $includeMapperConfig) {
			return;
		}

		file_put_contents(
			$this->projectDir . '/config/data-mapper.all.php',
			<<<'PHP'
<?php

use ON\DataIntegration\Mapper\DataMapperConfig;
use Tests\ON\DataIntegration\ConfiguredDataFieldType;
use Tests\ON\DataIntegration\ConfiguredDataResolver;

$config = new DataMapperConfig();
$config->register(ConfiguredDataFieldType::class);
$config->prepend(ConfiguredDataResolver::class);

return $config;
PHP
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function usersDefinitionArray(string $collection): array
	{
		$definitions = new Definitions();
		$definitions->collection($collection)
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('email', 'string')->end();

		return $definitions->build()->toArray();
	}

	private function createProjectDir(): string
	{
		$dir = sys_get_temp_dir() . '/overnight-data-integration-test-' . bin2hex(random_bytes(8));
		mkdir($dir, 0777, true);

		return $dir;
	}

	private function removeDirectory(string $dir): void
	{
		if (! is_dir($dir)) {
			return;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($items as $item) {
			if ($item->isDir()) {
				rmdir($item->getPathname());
			} else {
				unlink($item->getPathname());
			}
		}

		rmdir($dir);
	}
}

final class DataDefinitionProbeExtension extends AbstractExtension
{
	public static int $configureCalls = 0;
	public static int $doneCalls = 0;

	public function register(Init $init): void
	{
		$init->on(DataDefinitionConfigureEvent::class, [$this, 'onDataDefinitionConfigure'])
			->done([$this, 'onDataDefinitionConfigureDone']);
	}

	public static function reset(): void
	{
		self::$configureCalls = 0;
		self::$doneCalls = 0;
	}

	public static function defineUsers(Definitions $definitions): void
	{
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('email', 'string')->end();
	}

	public function onDataDefinitionConfigure(DataDefinitionConfigureEvent $event): void
	{
		self::$configureCalls++;
		self::defineUsers($event->definitions);
	}

	public function onDataDefinitionConfigureDone(DataDefinitionConfigureEvent $event): void
	{
		self::$doneCalls++;
	}
}

final class FailingDataDefinitionExtension extends AbstractExtension
{
	public static int $configureCalls = 0;

	public function register(Init $init): void
	{
		$init->on(DataDefinitionConfigureEvent::class, [$this, 'onDataDefinitionConfigure']);
	}

	public static function reset(): void
	{
		self::$configureCalls = 0;
	}

	public function onDataDefinitionConfigure(DataDefinitionConfigureEvent $event): void
	{
		self::$configureCalls++;

		throw new RuntimeException('definition listener failed');
	}
}

final class DslProbeDependency
{
	public string $prefix = 'di';
}

final class DslProbeBehavior extends Behavior
{
	public function __construct(
		private readonly DslProbeDependency $dependency,
	) {
	}

	public function define(Collection $collection, array $options): void
	{
		DslDefinitionProbeExtension::$behaviorDefineCalls++;
		$field = is_string($options['field'] ?? null) ? $options['field'] : 'default_stamp';
		$collection->field($field, 'string')->default($this->dependency->prefix)->end();
	}

	public function validate(Collection $collection, array $options): void
	{
		DslDefinitionProbeExtension::$behaviorValidateCalls++;
	}
}

final class DslProbeRegistryBehavior extends RegistryBehavior
{
	public function __construct(
		private readonly DslProbeDependency $dependency,
	) {
	}

	public function define(Definitions $definitions, array $options): void
	{
		DslDefinitionProbeExtension::$registryDefineCalls++;
		$definitions->metadata('dsl.prefix', $this->dependency->prefix);
	}

	public function afterDefine(Definitions $definitions, array $options): void
	{
		DslDefinitionProbeExtension::$registryAfterDefineCalls++;
		$definitions->metadata('dsl.afterDefine', 'ok');
	}
}

final class DslDefinitionProbeExtension extends AbstractExtension
{
	public static int $registryDefineCalls = 0;
	public static int $registryAfterDefineCalls = 0;
	public static int $behaviorDefineCalls = 0;
	public static int $behaviorValidateCalls = 0;

	public static function reset(): void
	{
		self::$registryDefineCalls = 0;
		self::$registryAfterDefineCalls = 0;
		self::$behaviorDefineCalls = 0;
		self::$behaviorValidateCalls = 0;
	}

	#[On]
	public function onDataDefinitionConfigure(DataDefinitionConfigureEvent $event): void
	{
		$event->definitions
			->use(DslProbeRegistryBehavior::class, ['tag' => 'enabled'])
			->use(DslProbeBehavior::class, ['field' => 'default_stamp']);

		$event->definitions->collection('posts')
			->policy(AllowAllPolicy::class)
			->use(DslProbeBehavior::class, ['field' => 'custom_stamp'])
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();

		$event->definitions->collection('drafts')
			->without(DslProbeBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();
	}
}

final class ExplodingDataRuntimeFactory
{
	public function __invoke(ContainerInterface $container): DataRuntime
	{
		OfflineDatabaseProbeExtension::$runtimeFactoryCalls++;

		throw new RuntimeException('Offline definition build must never open a database connection.');
	}
}

final class OfflineDatabaseProbeExtension extends AbstractExtension
{
	public static int $runtimeFactoryCalls = 0;

	public static function reset(): void
	{
		self::$runtimeFactoryCalls = 0;
	}

	#[After]
	public function onContainerConfigure(ContainerConfigureEvent $event): void
	{
		$event->containerConfig->addFactory(DataRuntime::class, ExplodingDataRuntimeFactory::class);
	}

	#[On]
	public function onDataDefinitionConfigure(DataDefinitionConfigureEvent $event): void
	{
		$event->definitions->collection('articles')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->use(Slug::class)
			->use(Auditable::class)
			->end();
	}
}

final class ConfiguredDataFieldType implements FieldTypeInterface
{
	public static function getNames(): array
	{
		return ['configured-data'];
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return 'configured:' . (string) $value;
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return (string) $value;
	}
}

final class ConfiguredDataResolverDependency
{
}

final class ConfiguredDataResolver implements NodeResolverInterface
{
	public static int $constructCalls = 0;
	public static int $resolveCalls = 0;

	public function __construct(
		private readonly ConfiguredDataResolverDependency $dependency,
	) {
		self::$constructCalls++;
	}

	public static function reset(): void
	{
		self::$constructCalls = 0;
		self::$resolveCalls = 0;
	}

	public function resolve(
		MappingNode $node,
		MappingRuntime $runtime,
	): LeafNodeResolutionInterface|BranchNodeResolutionInterface|null {
		if (! $this->dependency instanceof ConfiguredDataResolverDependency) {
			return null;
		}

		if ($node->getName() !== 'code') {
			return null;
		}

		self::$resolveCalls++;

		return LeafNodeResolution::named('code', 'configured-data');
	}
}
