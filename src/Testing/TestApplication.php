<?php

declare(strict_types=1);

namespace ON\Testing;

use function array_key_exists;
use function array_merge;
use function array_replace;
use function class_exists;
use function count;
use DI\Container;
use function error_reporting;
use function file_exists;
use function http_build_query;
use function ini_get;
use function ini_set;
use function is_dir;
use function is_string;
use function json_encode;
use const JSON_THROW_ON_ERROR;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\Uri;
use ON\Application;
use ON\Auth\AuthenticationService;
use ON\Auth\AuthenticationServiceInterface;
use ON\Auth\AuthExtension;
use ON\Auth\Storage\StorageInterface;
use ON\Config\ConfigExtension;
use ON\Console\ConsoleExtension;
use ON\Container\ContainerExtension;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\DataRuntime;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapping;
use ON\DataIntegration\Container\DataRuntimeFactory;
use ON\DataIntegration\DataExtension;
use ON\DB\DatabaseExtension;
use ON\DB\DatabaseInterface;
use ON\DB\DatabaseManager;
use ON\DB\DebugPDO\DebugPDO;
use ON\DB\PdoDatabase;
use ON\Event\EventsExtension;
use ON\Extension\ExtensionInterface;
use ON\Middleware\PipelineExtension;
use ON\Router\RouterExtension;
use ON\Testing\Console\ConsoleTestResult;
use ON\Testing\Database\TestTransactionState;
use ON\Testing\Event\EventRecorder;
use ON\Testing\Event\TestingEventDispatcher;
use ON\Testing\Fixture\RegistryFixture;
use ON\Testing\Http\TestResponse;
use ON\Testing\Query\QueryLog;
use function parse_str;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use function rmdir;
use RuntimeException;
use function sprintf;
use function strtolower;
use function strtoupper;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;
use function unlink;

final class TestApplication
{
	private readonly Application $app;

	private readonly QueryLog $queryLog;

	private readonly EventRecorder $eventRecorder;

	private readonly ?TestTransactionState $transactionState;

	private ?RegistryFixture $fixture = null;

	/** @var array<string, string> */
	private array $defaultHeaders = [];

	/** @var array<string, string> */
	private array $defaultCookies = [];

	/** @var array<string, mixed> */
	private array $defaultServerParams = [];

	/** @var array<string, true> */
	private array $activeTransactionDatabases = [];

	private bool $tornDown = false;

	private ?Application $previousAppInstance;

	private bool $hadAppDebug;

	private mixed $previousAppDebug;

	private bool $hadAppEnv;

	private mixed $previousAppEnv;

	private string|false $previousDisplayErrors;

	private string|false $previousDisplayStartupErrors;

	private int $previousErrorReporting;

	/**
	 * @param array<string, string> $paths
	 * @param array<class-string<ExtensionInterface>, array<string, mixed>> $extensions
	 * @param array<string, mixed> $restApiOptions
	 * @param list<callable(ConfigExtension, Application): void> $configCallbacks
	 * @param list<callable(Registry, Application): void> $collectionCallbacks
	 * @param list<callable(RouterExtension, Application): void> $routeCallbacks
	 * @param list<callable(PipelineExtension, Application): void> $pipelineCallbacks
	 * @param list<mixed> $consoleCommands
	 * @param array<string, mixed> $fakes
	 */
	private function __construct(
		array $paths,
		bool $debug,
		string $env,
		array $extensions,
		bool $sqliteEnabled,
		string $sqliteDsn,
		private readonly string $databaseName,
		bool $useTransactions,
		bool $syncSchema,
		?string $pipelineFile,
		array $restApiOptions,
		array $configCallbacks,
		array $collectionCallbacks,
		array $routeCallbacks,
		array $pipelineCallbacks,
		array $consoleCommands,
		array $fakes,
		private readonly ?string $tempCacheDir,
	) {
		$this->queryLog = new QueryLog();
		$this->eventRecorder = new EventRecorder();
		$this->transactionState = $useTransactions ? new TestTransactionState() : null;

		$this->previousAppInstance = Application::$instance;
		$this->hadAppDebug = array_key_exists('APP_DEBUG', $_ENV);
		$this->previousAppDebug = $_ENV['APP_DEBUG'] ?? null;
		$this->hadAppEnv = array_key_exists('APP_ENV', $_ENV);
		$this->previousAppEnv = $_ENV['APP_ENV'] ?? null;
		$this->previousDisplayErrors = ini_get('display_errors');
		$this->previousDisplayStartupErrors = ini_get('display_startup_errors');
		$this->previousErrorReporting = error_reporting();

		Application::$instance = null;

		$extensions[TestingExtension::class] = [
			'sqlite' => $sqliteEnabled,
			'sqliteDsn' => $sqliteDsn,
			'databaseName' => $databaseName,
			'pipelineFile' => $pipelineFile,
			'restApi' => $restApiOptions,
			'configCallbacks' => $configCallbacks,
			'collectionCallbacks' => $collectionCallbacks,
			'routeCallbacks' => $routeCallbacks,
			'pipelineCallbacks' => $pipelineCallbacks,
			'consoleCommands' => $consoleCommands,
			'fakes' => $fakes,
			'queryLog' => $this->queryLog,
			'eventRecorder' => $this->eventRecorder,
			'transactionState' => $this->transactionState,
		];

		try {
			$this->app = new Application([
				'paths' => $paths,
				'debug' => $debug,
				'env' => $env,
				'disable_dotenv' => true,
				'extensions' => $extensions,
			]);

			if ($sqliteEnabled && $syncSchema && $this->app->hasExtension(DataExtension::class) && $this->app->hasExtension(DatabaseExtension::class)) {
				$this->synchronizeSchema();
				$this->queryLog->clear();
			}

			if ($useTransactions && $this->app->hasExtension(DatabaseExtension::class)) {
				$this->beginTransaction($this->databaseName);
			}

			$this->eventRecorder->clear();
		} catch (Throwable $exception) {
			$this->restoreGlobalState();
			$this->cleanupTempCache();

			throw $exception;
		}
	}

	/**
	 * @param array<string, mixed>|callable(TestApplicationBuilder): void $config
	 */
	public static function boot(array|callable $config = []): self
	{
		return TestApplicationBuilder::fromConfig($config)->boot();
	}

	public static function builder(): TestApplicationBuilder
	{
		return new TestApplicationBuilder();
	}

	/**
	 * @internal
	 *
	 * @param array<string, string> $paths
	 * @param array<class-string<ExtensionInterface>, array<string, mixed>> $extensions
	 * @param array<string, mixed> $restApiOptions
	 * @param list<callable(ConfigExtension, Application): void> $configCallbacks
	 * @param list<callable(Registry, Application): void> $collectionCallbacks
	 * @param list<callable(RouterExtension, Application): void> $routeCallbacks
	 * @param list<callable(PipelineExtension, Application): void> $pipelineCallbacks
	 * @param list<mixed> $consoleCommands
	 * @param array<string, mixed> $fakes
	 */
	public static function fromBootConfig(
		array $paths,
		bool $debug,
		string $env,
		array $extensions,
		bool $sqliteEnabled,
		string $sqliteDsn,
		string $databaseName,
		bool $useTransactions,
		bool $syncSchema,
		?string $pipelineFile,
		array $restApiOptions,
		array $configCallbacks,
		array $collectionCallbacks,
		array $routeCallbacks,
		array $pipelineCallbacks,
		array $consoleCommands,
		array $fakes,
		?string $tempCacheDir,
	): self {
		return new self(
			paths: $paths,
			debug: $debug,
			env: $env,
			extensions: $extensions,
			sqliteEnabled: $sqliteEnabled,
			sqliteDsn: $sqliteDsn,
			databaseName: $databaseName,
			useTransactions: $useTransactions,
			syncSchema: $syncSchema,
			pipelineFile: $pipelineFile,
			restApiOptions: $restApiOptions,
			configCallbacks: $configCallbacks,
			collectionCallbacks: $collectionCallbacks,
			routeCallbacks: $routeCallbacks,
			pipelineCallbacks: $pipelineCallbacks,
			consoleCommands: $consoleCommands,
			fakes: $fakes,
			tempCacheDir: $tempCacheDir,
		);
	}

	public function app(): Application
	{
		return $this->app;
	}

	public function container(): ContainerInterface
	{
		return $this->app->ext(ContainerExtension::class)->getContainer();
	}

	/**
	 * @template T of object
	 * @param class-string<T>|string $id
	 * @return ($id is class-string<T> ? T : mixed)
	 */
	public function service(string $id): mixed
	{
		return $this->container()->get($id);
	}

	public function fake(string $id, mixed $instance): self
	{
		$container = $this->container();
		if (! $container instanceof Container) {
			throw new RuntimeException('Container faking requires ' . Container::class . '.');
		}

		$container->set($id, $instance);

		return $this;
	}

	public function database(?string $name = null): DatabaseInterface
	{
		if (! $this->app->hasExtension(DatabaseExtension::class)) {
			throw new RuntimeException('DatabaseExtension is not installed on this TestApplication.');
		}

		/** @var DatabaseManager $manager */
		$manager = $this->container()->get(DatabaseManager::class);
		$database = $manager->getDatabase($name ?? $this->databaseName);
		$connection = $database->getConnection();
		if ($connection instanceof DebugPDO && $connection->getQueryRecorder() !== $this->queryLog) {
			$connection->setQueryRecorder($this->queryLog);
		}

		return $database;
	}

	public function pdo(?string $name = null): PDO
	{
		return $this->extractPdo($this->database($name));
	}

	public function registry(): Registry
	{
		return $this->container()->get(Registry::class);
	}

	public function dataRuntime(): DataRuntime
	{
		return $this->container()->get(DataRuntime::class);
	}

	public function queries(): QueryLog
	{
		return $this->queryLog;
	}

	public function flushQueries(): self
	{
		$this->queryLog->clear();

		return $this;
	}

	public function events(): EventRecorder
	{
		return $this->eventRecorder;
	}

	public function flushEvents(): self
	{
		$this->eventRecorder->clear();

		return $this;
	}

	public function fixtures(): RegistryFixture
	{
		return $this->fixture ??= new RegistryFixture($this->registry(), $this->dataRuntime());
	}

	public function actingAs(mixed $user): self
	{
		if (! $this->app->hasExtension(AuthExtension::class)) {
			throw new RuntimeException('AuthExtension is not installed on this TestApplication.');
		}

		$container = $this->container();
		if ($container->has(StorageInterface::class)) {
			/** @var StorageInterface $storage */
			$storage = $container->get(StorageInterface::class);
			$storage->write($user);

			return $this;
		}

		$auth = $container->get(AuthenticationServiceInterface::class);
		if ($auth instanceof AuthenticationService) {
			$auth->getStorage()->write($user);

			return $this;
		}

		throw new RuntimeException('Cannot set identity: authentication storage is not accessible.');
	}

	public function actingAsGuest(): self
	{
		if (! $this->app->hasExtension(AuthExtension::class)) {
			throw new RuntimeException('AuthExtension is not installed on this TestApplication.');
		}

		$container = $this->container();
		if ($container->has(StorageInterface::class)) {
			/** @var StorageInterface $storage */
			$storage = $container->get(StorageInterface::class);
			$storage->clear();

			return $this;
		}

		$auth = $container->get(AuthenticationServiceInterface::class);
		if ($auth instanceof AuthenticationService) {
			$auth->getStorage()->clear();

			return $this;
		}

		throw new RuntimeException('Cannot clear identity: authentication storage is not accessible.');
	}

	/**
	 * @param array<string, string> $headers
	 */
	public function withHeaders(array $headers): self
	{
		$this->defaultHeaders = $this->mergeHeaders($this->defaultHeaders, $headers);

		return $this;
	}

	public function withHeader(string $name, string $value): self
	{
		return $this->withHeaders([$name => $value]);
	}

	public function withoutHeaders(): self
	{
		$this->defaultHeaders = [];

		return $this;
	}

	/**
	 * @param array<string, string> $cookies
	 */
	public function withCookies(array $cookies): self
	{
		$this->defaultCookies = array_merge($this->defaultCookies, $cookies);

		return $this;
	}

	/**
	 * @param array<string, mixed> $params
	 */
	public function withServerParams(array $params): self
	{
		$this->defaultServerParams = array_merge($this->defaultServerParams, $params);

		return $this;
	}

	public function beginTransaction(?string $database = null): self
	{
		if ($this->transactionState === null) {
			throw new RuntimeException('Enable withTransactions() when booting the test application to manage rollback transactions.');
		}

		$db = $this->database($database);
		$pdo = $this->extractPdo($db);
		if (! $pdo->inTransaction()) {
			$pdo->beginTransaction();
			$this->activeTransactionDatabases[$db->getName()] = true;
			$this->transactionState->enter($db->getName());
		}

		return $this;
	}

	public function rollback(?string $database = null): self
	{
		if ($this->transactionState === null) {
			return $this;
		}

		$db = $this->database($database);
		$dbName = $db->getName();
		if (! $this->transactionState->isActive($dbName)) {
			return $this;
		}

		$pdo = $this->extractPdo($db);

		if ($pdo->inTransaction()) {
			$pdo->rollBack();
		}

		unset($this->activeTransactionDatabases[$dbName]);
		$this->transactionState->leave($dbName);

		return $this;
	}

	public function resetDatabase(?string $database = null): self
	{
		$this->rollback($database);
		$this->beginTransaction($database);
		$this->queryLog->clear();
		$this->eventRecorder->clear();
		$this->fixture?->resetSequences();

		return $this;
	}

	public function send(ServerRequestInterface $request): TestResponse
	{
		if (! $this->app->hasExtension(PipelineExtension::class)) {
			throw new RuntimeException('PipelineExtension is not installed on this TestApplication.');
		}

		$pipeline = $this->app->ext(PipelineExtension::class);
		$offset = count($this->queryLog->all());
		$response = $pipeline->handle($request);
		$requestQueries = $this->queryLog->slice($offset);

		return new TestResponse($response, $requestQueries);
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, string> $headers
	 * @param array<string, mixed>|null $parsedBody
	 * @param array<string, mixed> $uploadedFiles
	 */
	public function request(
		string $method,
		string $uri,
		array $query = [],
		array $headers = [],
		?string $rawBody = null,
		?array $parsedBody = null,
		array $uploadedFiles = [],
	): TestResponse {
		$uriObject = new Uri($uri);
		$uriQuery = [];
		if ($uriObject->getQuery() !== '') {
			parse_str($uriObject->getQuery(), $uriQuery);
		}

		$mergedQuery = array_replace($uriQuery, $query);
		if ($mergedQuery !== [] && $query !== []) {
			$uriObject = $uriObject->withQuery(http_build_query($mergedQuery));
		}

		$mergedHeaders = $this->mergeHeaders($this->defaultHeaders, $headers);
		$stream = (new StreamFactory())->createStream($rawBody ?? '');
		if ($stream->isSeekable()) {
			$stream->rewind();
		}

		$request = new ServerRequest(
			serverParams: $this->defaultServerParams,
			uploadedFiles: $uploadedFiles,
			uri: $uriObject,
			method: strtoupper($method),
			body: $stream,
			headers: $mergedHeaders,
			cookieParams: $this->defaultCookies,
			queryParams: $mergedQuery,
			parsedBody: $parsedBody,
		);

		return $this->send($request);
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, string> $headers
	 */
	public function get(string $uri, array $query = [], array $headers = []): TestResponse
	{
		return $this->request('GET', $uri, query: $query, headers: $headers);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, string> $headers
	 * @param array<string, mixed> $files
	 */
	public function post(string $uri, array $data = [], array $headers = [], array $files = []): TestResponse
	{
		return $this->request('POST', $uri, headers: $headers, parsedBody: $data, uploadedFiles: $files);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, string> $headers
	 */
	public function put(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->request('PUT', $uri, headers: $headers, parsedBody: $data);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, string> $headers
	 */
	public function patch(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->request('PATCH', $uri, headers: $headers, parsedBody: $data);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, string> $headers
	 */
	public function delete(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->request('DELETE', $uri, headers: $headers, parsedBody: $data);
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, string> $headers
	 */
	public function getJson(string $uri, array $query = [], array $headers = []): TestResponse
	{
		return $this->request('GET', $uri, query: $query, headers: $this->jsonHeaders($headers));
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @param array<string, string> $headers
	 */
	public function postJson(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->jsonRequest('POST', $uri, $data, $headers);
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @param array<string, string> $headers
	 */
	public function putJson(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->jsonRequest('PUT', $uri, $data, $headers);
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @param array<string, string> $headers
	 */
	public function patchJson(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->jsonRequest('PATCH', $uri, $data, $headers);
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @param array<string, string> $headers
	 */
	public function deleteJson(string $uri, array $data = [], array $headers = []): TestResponse
	{
		return $this->jsonRequest('DELETE', $uri, $data, $headers);
	}

	/**
	 * @param array<string, mixed> $variables
	 * @param array<string, string> $headers
	 */
	public function graphql(
		string $query,
		array $variables = [],
		?string $operationName = null,
		string $path = '/graphql',
		array $headers = [],
	): TestResponse {
		$payload = ['query' => $query];
		if ($variables !== []) {
			$payload['variables'] = $variables;
		}
		if ($operationName !== null) {
			$payload['operationName'] = $operationName;
		}

		return $this->postJson($path, $payload, $headers);
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $options
	 */
	public function console(string $command, array $input = [], array $options = []): ConsoleTestResult
	{
		if (! $this->app->hasExtension(ConsoleExtension::class)) {
			throw new RuntimeException('ConsoleExtension is not installed on this TestApplication.');
		}

		/** @var ConsoleExtension $consoleExt */
		$consoleExt = $this->app->ext(ConsoleExtension::class);
		$consoleExt->flush();

		$consoleCommand = $consoleExt->getConsoleApp()->find($command);
		$tester = new CommandTester($consoleCommand);
		$status = $tester->execute($input, $options);

		return new ConsoleTestResult($status, $tester->getDisplay());
	}

	public function measureQueries(callable $callback): QueryLog
	{
		$offset = count($this->queryLog->all());
		$callback($this);

		return $this->queryLog->slice($offset);
	}

	public function assertQueryCount(int $expected, bool $includeTransactionControl = false): self
	{
		$this->queryLog->assertCount($expected, $includeTransactionControl);

		return $this;
	}

	public function assertQueryCountLessThan(int $maxExclusive, bool $includeTransactionControl = false): self
	{
		$this->queryLog->assertCountLessThan($maxExclusive, $includeTransactionControl);

		return $this;
	}

	public function assertQueryCountAtMost(int $maxInclusive, bool $includeTransactionControl = false): self
	{
		$this->queryLog->assertCountAtMost($maxInclusive, $includeTransactionControl);

		return $this;
	}

	public function assertNoDuplicateQueries(bool $includeTransactionControl = false): self
	{
		$this->queryLog->assertNoDuplicateQueries($includeTransactionControl);

		return $this;
	}

	/**
	 * @param ?callable(object): bool $filter
	 */
	public function assertDispatched(string $event, ?callable $filter = null): self
	{
		$this->eventRecorder->assertDispatched($event, $filter);

		return $this;
	}

	/**
	 * @param ?callable(object): bool $filter
	 */
	public function assertDispatchedTimes(string $event, int $times, ?callable $filter = null): self
	{
		$this->eventRecorder->assertDispatchedTimes($event, $times, $filter);

		return $this;
	}

	/**
	 * @param ?callable(object): bool $filter
	 */
	public function assertNotDispatched(string $event, ?callable $filter = null): self
	{
		$this->eventRecorder->assertNotDispatched($event, $filter);

		return $this;
	}

	public function tearDown(): void
	{
		if ($this->tornDown) {
			return;
		}
		$this->tornDown = true;

		try {
			if ($this->app->hasExtension(DatabaseExtension::class) && $this->container()->has(DatabaseManager::class)) {
				/** @var DatabaseManager $manager */
				$manager = $this->container()->get(DatabaseManager::class);

				foreach (array_keys($this->activeTransactionDatabases) as $dbName) {
					try {
						$pdo = $this->extractPdo($manager->getDatabase($dbName));
						if ($pdo->inTransaction()) {
							$pdo->rollBack();
						}
					} catch (Throwable) {
					}
				}
				$this->activeTransactionDatabases = [];
				$this->transactionState?->clear();

				try {
					$manager->close();
				} catch (Throwable) {
				}
			}

			$this->eventRecorder->restore();
			if ($this->app->hasExtension(EventsExtension::class)) {
				/** @var EventsExtension $eventsExt */
				$eventsExt = $this->app->ext(EventsExtension::class);
				if ($eventsExt->eventDispatcher instanceof TestingEventDispatcher) {
					$eventsExt->eventDispatcher = $eventsExt->eventDispatcher->inner();
				}
			}

			if (class_exists(Mapping::class)) {
				Mapping::resetDefaultGateway();
			}
		} finally {
			$this->restoreGlobalState();
			$this->cleanupTempCache();
		}
	}

	public function close(): void
	{
		$this->tearDown();
	}

	private function synchronizeSchema(): void
	{
		$registry = $this->registry();
		if ($registry->getCollections() === []) {
			return;
		}

		$database = $this->database($this->databaseName);
		$connection = DataRuntimeFactory::connectionFromDatabase($database);
		$gateway = $this->container()->get(ConversionGateway::class);

		(new SchemaSynchronizer($gateway))->push(
			registry: $registry,
			connection: $connection,
		);
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @param array<string, string> $headers
	 */
	private function jsonRequest(string $method, string $uri, array $data, array $headers): TestResponse
	{
		$encoded = json_encode($data, JSON_THROW_ON_ERROR);

		return $this->request(
			method: $method,
			uri: $uri,
			headers: $this->jsonHeaders($headers, includeContentType: true),
			rawBody: $encoded,
		);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	private function jsonHeaders(array $headers, bool $includeContentType = false): array
	{
		$defaults = ['Accept' => 'application/json'];
		if ($includeContentType) {
			$defaults['Content-Type'] = 'application/json';
		}

		return $this->mergeHeaders($defaults, $headers);
	}

	/**
	 * @param array<string, string> $base
	 * @param array<string, string> $override
	 * @return array<string, string>
	 */
	private function mergeHeaders(array $base, array $override): array
	{
		$indexed = [];
		foreach ($base as $name => $value) {
			$indexed[strtolower($name)] = [$name, $value];
		}

		foreach ($override as $name => $value) {
			$indexed[strtolower($name)] = [$name, $value];
		}

		$merged = [];
		foreach ($indexed as [$name, $value]) {
			$merged[$name] = $value;
		}

		return $merged;
	}

	private function extractPdo(DatabaseInterface $database): PDO
	{
		if ($database instanceof PdoDatabase) {
			$pdo = $database->getRawConnection();
			if ($pdo instanceof PDO) {
				return $pdo;
			}
		}

		$connection = $database->getConnection();
		if ($connection instanceof PDO) {
			return $connection;
		}

		throw new RuntimeException(sprintf(
			'TestApplication transaction/PDO operations require a PDO-backed database, got "%s".',
			$database::class
		));
	}

	private function restoreGlobalState(): void
	{
		Application::$instance = $this->previousAppInstance;

		if ($this->hadAppDebug) {
			$_ENV['APP_DEBUG'] = $this->previousAppDebug;
		} else {
			unset($_ENV['APP_DEBUG']);
		}

		if ($this->hadAppEnv) {
			$_ENV['APP_ENV'] = $this->previousAppEnv;
		} else {
			unset($_ENV['APP_ENV']);
		}

		if (is_string($this->previousDisplayErrors)) {
			ini_set('display_errors', $this->previousDisplayErrors);
		}
		if (is_string($this->previousDisplayStartupErrors)) {
			ini_set('display_startup_errors', $this->previousDisplayStartupErrors);
		}
		error_reporting($this->previousErrorReporting);
	}

	private function cleanupTempCache(): void
	{
		if ($this->tempCacheDir === null || ! is_dir($this->tempCacheDir)) {
			return;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($this->tempCacheDir, RecursiveDirectoryIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($items as $item) {
			$path = $item->getPathname();
			if ($item->isDir()) {
				@rmdir($path);
			} elseif (file_exists($path)) {
				@unlink($path);
			}
		}

		@rmdir($this->tempCacheDir);
	}
}
