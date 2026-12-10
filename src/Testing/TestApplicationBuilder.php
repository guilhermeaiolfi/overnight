<?php

declare(strict_types=1);

namespace ON\Testing;

use function array_is_list;
use function array_merge;
use function getcwd;
use InvalidArgumentException;
use function is_array;
use function is_bool;
use function is_callable;
use function is_string;
use ON\Application;
use ON\Auth\AuthExtension;
use ON\Config\ConfigExtension;
use ON\Console\ConsoleExtension;
use ON\Container\ContainerExtension;
use ON\Data\Definition\Registry;
use ON\DataIntegration\DataExtension;
use ON\DB\DatabaseExtension;
use ON\Event\EventsExtension;
use ON\Extension\ExtensionInterface;
use ON\GraphQL\GraphQLExtension;
use ON\Middleware\PipelineExtension;
use ON\RestApi\RestApiExtension;
use ON\Router\RouterExtension;
use function sys_get_temp_dir;
use function uniqid;

final class TestApplicationBuilder
{
	private ?string $projectPath = null;

	/** @var array<string, string> */
	private array $paths = [];

	private bool $debug = true;

	private string $env = 'testing';

	/** @var array<class-string<ExtensionInterface>, array<string, mixed>> */
	private array $extensions = [];

	private bool $replaceExtensions = false;

	/** @var list<class-string<ExtensionInterface>> */
	private array $disabledExtensions = [];

	/** @var list<callable(ConfigExtension, Application): void> */
	private array $configCallbacks = [];

	/** @var list<callable(Registry, Application): void> */
	private array $collectionCallbacks = [];

	/** @var list<callable(RouterExtension, Application): void> */
	private array $routeCallbacks = [];

	/** @var list<callable(PipelineExtension, Application): void> */
	private array $pipelineCallbacks = [];

	private ?string $pipelineFile = null;

	private ?bool $sqlite = null;

	private string $sqliteDsn = 'sqlite::memory:';

	private string $databaseName = 'default';

	private bool $transactions = false;

	private bool $syncSchema = true;

	private bool $restApiEnabled = false;

	/** @var array<string, mixed> */
	private array $restApiOptions = [];

	private bool $graphQlEnabled = false;

	/** @var array<string, mixed> */
	private array $graphQlOptions = [];

	private bool $consoleEnabled = false;

	/** @var list<mixed> */
	private array $consoleCommands = [];

	/** @var array<string, mixed> */
	private array $fakes = [];

	/**
	 * @param array<string, mixed>|callable(self): void $config
	 */
	public static function fromConfig(array|callable $config = []): self
	{
		$builder = new self();

		if (is_callable($config)) {
			$config($builder);

			return $builder;
		}

		$builder->applyArrayConfig($config);

		return $builder;
	}

	public function project(string $path): self
	{
		$this->projectPath = $path;

		return $this;
	}

	/**
	 * @param array<string, string> $paths
	 */
	public function paths(array $paths): self
	{
		$this->paths = array_merge($this->paths, $paths);

		return $this;
	}

	public function debug(bool $debug = true): self
	{
		$this->debug = $debug;

		return $this;
	}

	public function env(string $env): self
	{
		$this->env = $env;

		return $this;
	}

	/**
	 * @param class-string<ExtensionInterface> $extensionClass
	 * @param array<string, mixed> $options
	 */
	public function withExtension(string $extensionClass, array $options = []): self
	{
		$this->extensions[$extensionClass] = $options;

		return $this;
	}

	/**
	 * @param array<class-string<ExtensionInterface>, array<string, mixed>> $extensions
	 */
	public function withExtensions(array $extensions, bool $replace = false): self
	{
		if ($replace) {
			$this->extensions = $extensions;
			$this->replaceExtensions = true;

			return $this;
		}

		$this->extensions = array_merge($this->extensions, $extensions);

		return $this;
	}

	/**
	 * @param class-string<ExtensionInterface> $extensionClass
	 */
	public function withoutExtension(string $extensionClass): self
	{
		$this->disabledExtensions[] = $extensionClass;
		unset($this->extensions[$extensionClass]);

		return $this;
	}

	/**
	 * @param callable(ConfigExtension, Application): void $callback
	 */
	public function withConfig(callable $callback): self
	{
		$this->configCallbacks[] = $callback;

		return $this;
	}

	/**
	 * @param callable(Registry, Application): void $callback
	 */
	public function withCollections(callable $callback): self
	{
		$this->collectionCallbacks[] = $callback;

		return $this;
	}

	/**
	 * @param callable(RouterExtension, Application): void $callback
	 */
	public function withRoutes(callable $callback): self
	{
		$this->routeCallbacks[] = $callback;

		return $this;
	}

	/**
	 * @param callable(PipelineExtension, Application): void $callback
	 */
	public function withPipeline(callable $callback): self
	{
		$this->pipelineCallbacks[] = $callback;

		return $this;
	}

	public function withPipelineFile(?string $file): self
	{
		$this->pipelineFile = $file;

		return $this;
	}

	public function withSqlite(string $dsn = 'sqlite::memory:', string $databaseName = 'default'): self
	{
		$this->sqlite = true;
		$this->sqliteDsn = $dsn;
		$this->databaseName = $databaseName;

		return $this;
	}

	public function withoutDatabase(): self
	{
		$this->sqlite = false;
		$this->transactions = false;
		$this->syncSchema = false;

		return $this;
	}

	public function withTransactions(bool $enabled = true): self
	{
		$this->transactions = $enabled;

		return $this;
	}

	public function withoutTransactions(): self
	{
		$this->transactions = false;

		return $this;
	}

	public function withSchemaSync(bool $enabled = true): self
	{
		$this->syncSchema = $enabled;

		return $this;
	}

	public function withoutSchemaSync(): self
	{
		$this->syncSchema = false;

		return $this;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function withRestApi(array $options = []): self
	{
		$this->restApiEnabled = true;
		$this->restApiOptions = array_merge($this->restApiOptions, $options);

		return $this;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function withGraphQL(array $options = []): self
	{
		$this->graphQlEnabled = true;
		$this->graphQlOptions = array_merge($this->graphQlOptions, $options);

		return $this;
	}

	/**
	 * @param list<mixed> $commands
	 */
	public function withConsole(array $commands = []): self
	{
		$this->consoleEnabled = true;
		$this->consoleCommands = array_merge($this->consoleCommands, $commands);

		return $this;
	}

	public function fake(string $id, mixed $instance): self
	{
		$this->fakes[$id] = $instance;

		return $this;
	}

	public function boot(): TestApplication
	{
		$needsDatabase = $this->sqlite === true
			|| ($this->sqlite === null && ($this->collectionCallbacks !== [] || $this->restApiEnabled || $this->graphQlEnabled));

		/** @var array<class-string<ExtensionInterface>, array<string, mixed>> $extensions */
		$extensions = $this->replaceExtensions
			? []
			: [
				ConfigExtension::class => [],
				ContainerExtension::class => [],
				EventsExtension::class => [],
				PipelineExtension::class => [],
				RouterExtension::class => [],
				AuthExtension::class => [],
			];

		if (($needsDatabase || $this->collectionCallbacks !== [] || $this->restApiEnabled || $this->graphQlEnabled) && ! isset($extensions[DataExtension::class])) {
			$extensions[DataExtension::class] = [];
		}

		if ($needsDatabase && ! isset($extensions[DatabaseExtension::class])) {
			$extensions[DatabaseExtension::class] = [];
		}

		if ($this->restApiEnabled && ! isset($extensions[RestApiExtension::class])) {
			$extensions[RestApiExtension::class] = [];
		}

		if ($this->graphQlEnabled) {
			$extensions[GraphQLExtension::class] = $this->graphQlOptions;
		}

		if ($this->consoleEnabled && ! isset($extensions[ConsoleExtension::class])) {
			$extensions[ConsoleExtension::class] = [];
		}

		foreach ($this->extensions as $class => $options) {
			$extensions[$class] = $options;
		}

		foreach ($this->disabledExtensions as $disabled) {
			unset($extensions[$disabled]);
		}

		$paths = $this->paths;
		$paths['project'] ??= $this->projectPath ?? (getcwd() ?: '.');

		$tempCacheDir = null;
		if (! $this->debug && ! isset($paths['cache'])) {
			$tempCacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-test-cache-' . uniqid('', true);
			$paths['cache'] = $tempCacheDir;
		}

		return TestApplication::fromBootConfig(
			paths: $paths,
			debug: $this->debug,
			env: $this->env,
			extensions: $extensions,
			sqliteEnabled: $needsDatabase && $this->sqlite !== false,
			sqliteDsn: $this->sqliteDsn,
			databaseName: $this->databaseName,
			useTransactions: $this->transactions && $needsDatabase && $this->sqlite !== false,
			syncSchema: $this->syncSchema && $needsDatabase && $this->sqlite !== false,
			pipelineFile: $this->pipelineFile,
			restApiOptions: $this->restApiOptions,
			configCallbacks: $this->configCallbacks,
			collectionCallbacks: $this->collectionCallbacks,
			routeCallbacks: $this->routeCallbacks,
			pipelineCallbacks: $this->pipelineCallbacks,
			consoleCommands: $this->consoleCommands,
			fakes: $this->fakes,
			tempCacheDir: $tempCacheDir,
		);
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private function applyArrayConfig(array $config): void
	{
		if (isset($config['project']) && is_string($config['project'])) {
			$this->project($config['project']);
		}

		if (isset($config['paths']) && is_array($config['paths'])) {
			$this->paths($config['paths']);
		}

		if (isset($config['debug']) && is_bool($config['debug'])) {
			$this->debug($config['debug']);
		}

		if (isset($config['env']) && is_string($config['env'])) {
			$this->env($config['env']);
		}

		if (isset($config['extensions']) && is_array($config['extensions'])) {
			$this->withExtensions($config['extensions'], (bool) ($config['replace_extensions'] ?? false));
		}

		if (isset($config['without_extensions']) && is_array($config['without_extensions'])) {
			foreach ($config['without_extensions'] as $disabled) {
				if (is_string($disabled)) {
					$this->withoutExtension($disabled);
				}
			}
		}

		if (isset($config['config']) && is_callable($config['config'])) {
			$this->withConfig($config['config']);
		}

		if (isset($config['collections']) && is_callable($config['collections'])) {
			$this->withCollections($config['collections']);
		}

		if (isset($config['routes']) && is_callable($config['routes'])) {
			$this->withRoutes($config['routes']);
		}

		if (isset($config['pipeline']) && is_callable($config['pipeline'])) {
			$this->withPipeline($config['pipeline']);
		}

		if (isset($config['pipeline_file'])) {
			$this->withPipelineFile(is_string($config['pipeline_file']) ? $config['pipeline_file'] : null);
		}

		if (($config['database'] ?? null) === false || ($config['sqlite'] ?? null) === false) {
			$this->withoutDatabase();
		} else {
			if (isset($config['sqlite']) && is_bool($config['sqlite'])) {
				$this->sqlite = $config['sqlite'];
			}
			if (isset($config['sqlite_dsn']) && is_string($config['sqlite_dsn'])) {
				$this->withSqlite($config['sqlite_dsn'], (string) ($config['database_name'] ?? 'default'));
			} elseif (isset($config['database_name']) && is_string($config['database_name'])) {
				$this->databaseName = $config['database_name'];
			}
		}

		if (isset($config['transactions']) && is_bool($config['transactions'])) {
			$this->withTransactions($config['transactions']);
		}

		if (isset($config['sync_schema']) && is_bool($config['sync_schema'])) {
			$this->withSchemaSync($config['sync_schema']);
		}

		$restApi = $config['rest_api'] ?? $config['restApi'] ?? null;
		if ($restApi === true) {
			$this->withRestApi();
		} elseif (is_array($restApi)) {
			$this->withRestApi($restApi);
		}

		$graphQl = $config['graphql'] ?? null;
		if ($graphQl === true) {
			$this->withGraphQL();
		} elseif (is_array($graphQl)) {
			$this->withGraphQL($graphQl);
		}

		$console = $config['console'] ?? null;
		if ($console === true) {
			$this->withConsole();
		} elseif (is_array($console)) {
			if (! array_is_list($console)) {
				throw new InvalidArgumentException('Console test configuration expects a boolean or list of commands.');
			}
			$this->withConsole($console);
		}

		if (isset($config['fakes']) && is_array($config['fakes'])) {
			foreach ($config['fakes'] as $id => $instance) {
				$this->fake((string) $id, $instance);
			}
		}
	}
}
