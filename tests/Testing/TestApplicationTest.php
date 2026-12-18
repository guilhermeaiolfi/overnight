<?php

declare(strict_types=1);

namespace Tests\ON\Testing;

use function array_key_exists;
use function count;
use Laminas\Diactoros\Response\JsonResponse;
use LogicException;
use ON\Application;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapping;
use ON\Router\RouterExtension;
use ON\Testing\Preset\RestApiPreset;
use ON\Testing\Preset\TestPresetInterface;
use ON\Testing\TestApplication;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use ReflectionProperty;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

interface GreetingServiceInterface
{
	public function greet(string $name): string;
}

final class RealGreetingService implements GreetingServiceInterface
{
	public function greet(string $name): string
	{
		return 'Hello, ' . $name;
	}
}

final class FakeGreetingService implements GreetingServiceInterface
{
	public function greet(string $name): string
	{
		return 'Fake hi, ' . $name;
	}
}

final class GreetConsoleCommand extends Command
{
	public function __construct(
		private readonly GreetingServiceInterface $greeter,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->setName('test:greet')->setDescription('Greet from test console');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$output->writeln($this->greeter->greet('Overnight'));

		return Command::SUCCESS;
	}
}

final class GreetingPage
{
	public function __construct(
		private readonly GreetingServiceInterface $greeter,
	) {
	}

	public function show(string $name): JsonResponse
	{
		return new JsonResponse(['message' => $this->greeter->greet($name)]);
	}
}

final class HealthRoutePreset implements TestPresetInterface
{
	public static function configure(TestApplicationBuilder $builder, array $options): void
	{
		$builder->withRoutes(static function (RouterExtension $router) use ($options): void {
			$router->get('/health', static fn (): JsonResponse => new JsonResponse($options));
		});
	}
}

final class TestApplicationTest extends TestCase
{
	public function testAppDefinedPresetCanConfigureTheBuilder(): void
	{
		$this->bootApp([
			'presets' => [HealthRoutePreset::class => ['status' => 'ready']],
		]);

		$this->getJson('/health')->assertOk()->assertExactJson(['status' => 'ready']);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testRestPresetSuppliesDefaultSqliteWithoutCollections(): void
	{
		$app = $this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class);
		});

		$this->assertSame('sqlite', $app->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME));
	}

	public function testBootCreatesZeroDiskArtifactsAndRestoresGlobalState(): void
	{
		$varDir = __DIR__ . '/../../var';
		$existedBefore = is_dir($varDir);

		$previousInstance = Application::$instance;
		$sentinelApp = $this->createStub(Application::class);
		Application::$instance = $sentinelApp;

		$hadDebug = array_key_exists('APP_DEBUG', $_ENV);
		$previousDebug = $_ENV['APP_DEBUG'] ?? null;
		$hadEnv = array_key_exists('APP_ENV', $_ENV);
		$previousEnv = $_ENV['APP_ENV'] ?? null;

		$_ENV['APP_DEBUG'] = '0';
		$_ENV['APP_ENV'] = 'custom-before';

		try {
			$app = TestApplication::boot([
				'debug' => true,
				'env' => 'ci-testing',
			]);

			$this->assertSame($app->app(), Application::$instance);
			$this->assertSame('ci-testing', $app->app()->getEnvironment());
			$this->assertTrue($app->app()->isDebug());

			$app->tearDown();

			$this->assertSame($sentinelApp, Application::$instance);
			$this->assertSame('0', $_ENV['APP_DEBUG'] ?? null);
			$this->assertSame('custom-before', $_ENV['APP_ENV'] ?? null);

			if (! $existedBefore) {
				$this->assertDirectoryDoesNotExist($varDir);
			}
		} finally {
			Application::$instance = $previousInstance;
			if ($hadDebug) {
				$_ENV['APP_DEBUG'] = $previousDebug;
			} else {
				unset($_ENV['APP_DEBUG']);
			}
			if ($hadEnv) {
				$_ENV['APP_ENV'] = $previousEnv;
			} else {
				unset($_ENV['APP_ENV']);
			}
		}
	}

	public function testColdDebugFalseBootUsesIsolatedTempCacheAndCleansItUp(): void
	{
		$app = TestApplication::boot([
			'debug' => false,
			'env' => 'production',
		]);

		$cachePath = $app->app()->paths->get('cache')->getAbsolutePath();
		$this->assertStringContainsString('overnight-test-cache-', $cachePath);
		$this->assertDirectoryExists($cachePath);

		$app->tearDown();

		$this->assertDirectoryDoesNotExist($cachePath);
	}

	public function testPreBootAndPostBootContainerFaking(): void
	{
		$preBootFake = new FakeGreetingService();

		$this->bootApp(static function ($builder) use ($preBootFake): void {
			$builder
				->fake(GreetingServiceInterface::class, $preBootFake)
				->withRoutes(static function (RouterExtension $router): void {
					$router->get('/greet/{name}', GreetingPage::class . '::show');
				});
		});

		$this->assertSame($preBootFake, $this->service(GreetingServiceInterface::class));
		$this->getJson('/greet/World')
			->assertOk()
			->assertJsonPath('message', 'Fake hi, World');

		$replacement = new RealGreetingService();
		$this->fake(GreetingServiceInterface::class, $replacement);

		$this->assertSame($replacement, $this->service(GreetingServiceInterface::class));
	}

	public function testMappingDefaultGatewayIsResetOnTearDown(): void
	{
		$gatewayProp = new ReflectionProperty(Mapping::class, 'defaultGateway');
		$previousGateway = $gatewayProp->getValue();

		try {
			Mapping::resetDefaultGateway();

			$app = TestApplication::builder()
				->withCollections(static function (Definitions $definitions): void {
					$definitions->collection('note')
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('body', 'string')->end()
						->end();
				})
				->withoutDatabase()
				->boot();

			$this->assertInstanceOf(ConversionGateway::class, $gatewayProp->getValue());

			$app->tearDown();

			$this->assertNull($gatewayProp->getValue());
		} finally {
			$gatewayProp->setValue(null, $previousGateway);
		}
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testConsoleHelperRunsNativeSchemaCommandsAndCustomCommands(): void
	{
		$this->bootApp(static function ($builder): void {
			$builder
				->withSqlite()
				->withoutSchemaSync()
				->withCollections(static function (Definitions $definitions): void {
					$definitions->collection('article')
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->end()
						->end();
				})
				->fake(GreetingServiceInterface::class, new FakeGreetingService())
				->withConsole([GreetConsoleCommand::class]);
		});

		$this->console('test:greet')
			->assertSuccessful()
			->assertOutputContains('Fake hi, Overnight');

		$this->console('schema:push', ['--dry-run' => true])
			->assertSuccessful()
			->assertOutputContains('CREATE TABLE');

		$this->console('schema:push')
			->assertSuccessful()
			->assertOutputContains('Applied');

		$this->console('db:migrate:status')
			->assertSuccessful()
			->assertOutputContains('database is in sync');
	}

	public function testTestAppThrowsClearErrorBeforeBoot(): void
	{
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('not booted');

		$this->testApp();
	}

	public function testTraitAutomaticallyTearsDownPreviousAppOnReBoot(): void
	{
		$first = $this->bootApp();
		$second = $this->bootApp();

		$this->assertNotSame($first, $second);
		$this->assertSame($second->app(), Application::$instance);
		$this->assertGreaterThanOrEqual(0, count($second->events()->all()));
	}
}
