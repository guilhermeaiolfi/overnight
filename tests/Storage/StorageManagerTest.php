<?php

declare(strict_types=1);

namespace Tests\ON\Storage;

use ON\Config\ConfigExtension;
use ON\FS\Path;
use ON\FS\PathRegistry;
use ON\Storage\Driver\LocalStorageDriver;
use ON\Storage\Exception\DiskNotConfiguredException;
use ON\Storage\Exception\StorageException;
use ON\Storage\StorageConfig;
use ON\Storage\StorageDriverInterface;
use ON\Storage\StorageEntry;
use ON\Storage\StorageExtension;
use ON\Storage\StorageManager;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

final class StorageManagerTest extends TestCase
{
	/** @var list<string> */
	private array $tempDirs = [];

	protected function tearDown(): void
	{
		parent::tearDown();

		foreach ($this->tempDirs as $dir) {
			$this->removeDirectory($dir);
		}
		$this->tempDirs = [];
	}

	public function testNamedDisksDefaultDiskSwitchingAndForwarding(): void
	{
		$primary = $this->makeTempDir('primary');
		$archive = $this->makeTempDir('archive');

		$config = (new StorageConfig())
			->addLocalDisk('primary', root: $primary, baseUrl: 'https://cdn.example.test/primary')
			->addLocalDisk('archive', root: $archive, baseUrl: 'https://cdn.example.test/archive');

		$manager = new StorageManager($config, new PathRegistry(['project' => $primary]));

		$this->assertSame('primary', $manager->getDefaultDiskName());
		$this->assertTrue($manager->hasDisk('primary'));
		$this->assertTrue($manager->hasDisk('archive'));
		$this->assertFalse($manager->hasDisk('missing'));

		// Default disk forwarding via StorageDriverInterface on StorageManager
		$manager->createDirectory('docs');
		$manager->put('docs/hello.txt', 'world');
		$this->assertTrue($manager->exists('docs/hello.txt'));
		$this->assertSame('world', $manager->get('docs/hello.txt'));
		$this->assertSame(5, $manager->size('docs/hello.txt'));
		$this->assertSame('text/plain', $manager->mimeType('docs/hello.txt'));
		$this->assertGreaterThan(0, $manager->lastModified('docs/hello.txt'));
		$this->assertSame('https://cdn.example.test/primary/docs/hello.txt', $manager->url('docs/hello.txt'));

		$stream = $manager->readStream('docs/hello.txt');
		$this->assertSame('world', $stream->getContents());
		$stream->close();

		$manager->copy('docs/hello.txt', 'docs/copy.txt');
		$manager->move('docs/copy.txt', 'docs/moved.txt');
		$entries = iterator_to_array($manager->listContents('docs'));
		$this->assertSame(
			['docs/hello.txt', 'docs/moved.txt'],
			array_map(static fn (StorageEntry $entry): string => $entry->path, $entries),
		);
		$manager->delete('docs/moved.txt');
		$manager->deleteDirectory('docs');
		$this->assertFalse($manager->exists('docs/hello.txt'));

		// Switching default disk
		$manager->setDefaultDisk('archive');
		$this->assertSame('archive', $manager->getDefaultDiskName());
		$manager->put('backup.bin', '1234');
		$this->assertTrue($manager->disk('archive')->exists('backup.bin'));
		$this->assertFalse($manager->disk('primary')->exists('backup.bin'));
	}

	public function testRegisterCallableServiceIdAndDynamicDiskResolvers(): void
	{
		$dirA = $this->makeTempDir('service');
		$dirB = $this->makeTempDir('dynamic');
		$driverService = new LocalStorageDriver(Path::from($dirA));

		$container = new class ($driverService) implements ContainerInterface {
			public function __construct(private readonly StorageDriverInterface $service)
			{
			}

			public function get(string $id): mixed
			{
				if ($id === 'custom.disk.service') {
					return $this->service;
				}
				if ($id === TestDynamicDiskResolver::class) {
					return new TestDynamicDiskResolver();
				}

				throw new RuntimeException("Unknown service {$id}");
			}

			public function has(string $id): bool
			{
				return in_array($id, ['custom.disk.service', TestDynamicDiskResolver::class], true);
			}
		};

		$config = (new StorageConfig())
			->addDisk('from-service', 'custom.disk.service')
			->addDisk('from-closure', fn (StorageManager $m, string $name): StorageDriverInterface => new LocalStorageDriver(Path::from($dirB)))
			->setDiskResolver(TestDynamicDiskResolver::class);

		$manager = new StorageManager($config, new PathRegistry(['project' => $dirA]), $container);
		$programmatic = new LocalStorageDriver(Path::from($dirA));
		$manager->register('programmatic', $programmatic);

		$this->assertSame($programmatic, $manager->disk('programmatic'));
		$this->assertSame($driverService, $manager->disk('from-service'));

		$manager->disk('from-closure')->put('hello.txt', 'closure');
		$this->assertSame('closure', $manager->disk('from-closure')->get('hello.txt'));

		// Dynamic resolver instantiates tenant_42 disk on demand
		$manager->addDiskResolver(static function (string $name) use ($dirB): ?array {
			if (! str_starts_with($name, 'tenant:')) {
				return null;
			}

			return ['driver' => 'local', 'root' => $dirB, 'baseUrl' => 'https://tenants.example.test/' . $name];
		});

		$tenantDisk = $manager->disk('tenant:acme');
		$tenantDisk->put('logo.txt', 'acme');
		$this->assertSame('https://tenants.example.test/tenant:acme/logo.txt', $tenantDisk->url('logo.txt'));

		$resolverClassDisk = $manager->disk('resolver-disk');
		$this->assertSame('https://resolver.example.test/a.txt', $resolverClassDisk->url('a.txt'));

		$this->expectException(DiskNotConfiguredException::class);
		$manager->disk('totally-unknown');
	}

	public function testStorageExtensionWiresContainerAndSupportsCachedConfigBoot(): void
	{
		$project = $this->makeTempDir('app-project');
		$customRoot = $this->makeTempDir('custom-root');
		$closureRoot = $this->makeTempDir('closure-root');

		$app = $this->bootApp(static function (TestApplicationBuilder $builder) use ($project, $customRoot, $closureRoot): void {
			$builder
				->withoutDatabase()
				->project($project)
				->debug(false)
				->withExtension(StorageExtension::class, [
					'default' => 'uploads',
					'disks' => [
						'uploads' => ['driver' => 'local', 'root' => $customRoot, 'baseUrl' => '/uploads'],
						'runtime' => static fn (): StorageDriverInterface => new LocalStorageDriver(Path::from($closureRoot)),
					],
					'diskResolver' => static fn (string $name): ?array => $name === 'dynamic'
						? ['driver' => 'local', 'root' => $customRoot, 'baseUrl' => '/dynamic']
						: null,
				])
				->withConfig(static function (ConfigExtension $config): void {
					$config->get(StorageConfig::class)->addLocalDisk('extra', path: 'var', subpath: 'extra');
				});
		});

		$manager = $app->service(StorageManager::class);
		$this->assertSame($manager, $app->service(StorageDriverInterface::class));
		$this->assertSame('uploads', $manager->getDefaultDiskName());

		$manager->put('item.txt', 'cached-config-ok');
		$this->assertSame('cached-config-ok', $manager->get('item.txt'));
		$this->assertSame('/uploads/item.txt', $manager->url('item.txt'));

		$manager->disk('runtime')->put('run.txt', 'closure-ok');
		$this->assertSame('closure-ok', $manager->disk('runtime')->get('run.txt'));
		$this->assertSame('/dynamic/item.txt', $manager->disk('dynamic')->url('item.txt'));
		$this->assertTrue($manager->hasDisk('extra'));
	}

	public function testStorageExtensionFallsBackToDefaultLocalDiskWhenUnconfigured(): void
	{
		$project = $this->makeTempDir('default-app');

		$app = $this->bootApp(static function (TestApplicationBuilder $builder) use ($project): void {
			$builder->withoutDatabase()
				->project($project)
				->withExtension(StorageExtension::class);
		});

		$manager = $app->service(StorageManager::class);
		$this->assertSame('local', $manager->getDefaultDiskName());
		$manager->put('default.txt', 'hi');
		$this->assertFileExists($project . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'default.txt');
	}

	public function testRejectsInvalidDiskFactoryReturnType(): void
	{
		$dir = $this->makeTempDir('bad-factory');
		$config = (new StorageConfig())->addDisk('broken', static fn (): string => 'not-a-driver');
		$manager = new StorageManager($config, new PathRegistry(['project' => $dir]));

		$this->expectException(StorageException::class);
		$manager->disk('broken');
	}

	private function makeTempDir(string $suffix): string
	{
		$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-storage-mgr-' . $suffix . '-' . bin2hex(random_bytes(6));
		mkdir($dir, 0777, true);
		$this->tempDirs[] = $dir;

		return $dir;
	}

	private function removeDirectory(string $directory): void
	{
		if (! is_dir($directory)) {
			return;
		}
		foreach (scandir($directory) ?: [] as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$path = $directory . DIRECTORY_SEPARATOR . $entry;
			if (is_dir($path) && ! is_link($path)) {
				$this->removeDirectory($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($directory);
	}
}

final class TestDynamicDiskResolver
{
	public function __invoke(string $diskName): ?StorageDriverInterface
	{
		if ($diskName !== 'resolver-disk') {
			return null;
		}

		return new LocalStorageDriver(
			Path::from(sys_get_temp_dir()),
			baseUrl: 'https://resolver.example.test',
		);
	}
}
