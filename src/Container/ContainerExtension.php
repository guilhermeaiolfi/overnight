<?php

declare(strict_types=1);

namespace ON\Container;

use function DI\autowire;
use DI\ContainerBuilder;
use function DI\create;
use DI\Definition\Helper\DefinitionHelper;
use function DI\factory;
use function DI\get;
use function is_file;
use function is_numeric;
use function is_object;
use ON\Application;
use ON\Auth\AuthorizationServiceInterface;
use ON\Auth\PermissionAuthorizationInterface;
use ON\Auth\PolicyAuthorizationService;
use ON\Cache\CacheClearerDefinition;
use ON\Cache\CachePathCleaner;
use ON\Cache\Container\FilesystemAdapterFactory;
use ON\Cache\Init\Event\CacheClearersConfigureEvent;
use ON\Config\Config;
use ON\Config\ConfigExtension;
use ON\Config\Init\Event\ConfigConfigureEvent;
use ON\Config\Init\Event\ConfigReadyEvent;
use ON\Console\Command\ServeCommand;
use ON\Container\Executor\ExecutorFactory;
use ON\Container\Executor\ExecutorInterface;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\Container\Init\Event\ContainerReadyEvent;
use ON\Extension\AbstractExtension;
use ON\FS\Path;
use ON\FS\PathRegistry;
use ON\Init\Attribute\On;
use ON\Init\InitContext;
use ON\Logging\Container\LoggerFactory;
use ON\Router\Container\RouterFactory;
use ON\Session\Container\SessionFactory;
use ON\View\Plates\PlatesEngineFactory;
use ON\View\ViewManager;
use Psr\Container\ContainerInterface;
use function rtrim;
use RuntimeException;

class ContainerExtension extends AbstractExtension
{
	public const ID = 'container';

	protected $container;

	protected string $cache_path;
	protected array $definitions;

	private int $delegatorCounter = 0;

	#[On]
	public function configureContainer(ConfigConfigureEvent $event, InitContext $context): void
	{
		$containerConfig = $event->config->get(ContainerConfig::class);
		$context->emit(new ContainerConfigureEvent($this, $containerConfig));
	}

	#[On(optional: true)]
	public function onCacheClearersConfigure(CacheClearersConfigureEvent $event): void
	{
		$event->registry->add(new CacheClearerDefinition(
			name: 'container',
			label: 'Container',
			clear: function (): void {
				CachePathCleaner::clearDirectoryContents($this->getCachePath(), fast: true);
			},
			priority: 90,
			description: 'Clears compiled container and proxy cache files.'
		));
	}

	#[On]
	public function buildContainer(ConfigReadyEvent $event, InitContext $context): void
	{
		$configs = $event->config->get();

		$this->createConfiguredContainer($event->config);

		$context->emit(new ContainerReadyEvent($this, $this->container));
	}

	public function createConfiguredContainer(ConfigExtension $config_ext): void
	{
		$configs = $config_ext->get();

		$this->container = $this->createContainer($configs[ContainerConfig::class]);

		foreach ($configs as $class => $config) {
			if (is_object($config) && ! ($config instanceof Config)) {
				continue;
			}

			$this->container->set($class, $config);
		}

		// we need to set it to the container in case other places need the instance of Application
		$this->container->set(Application::class, $this->app);
		$this->container->set(get_class($this->app), $this->app);
		$this->container->set(PathRegistry::class, $this->app->paths);

		foreach ($this->app->getInstalledExtensions() as $extensionClass) {
			$this->container->set($extensionClass, $this->app->ext($extensionClass));
		}

	}

	public function getContainer(): ContainerInterface
	{
		return $this->container;
	}

	public function hasCache()
	{
		return is_file(rtrim($this->cache_path, '/') . '/CompiledContainer.php');
	}

	public function getCachePath(): string
	{
		return $this->cache_path;
	}

	public function createContainer($config)
	{
		$builder = new ContainerBuilder();

		$cachePath = $this->options["cache_path"] ?? $config->get('cache_path');
		if ($cachePath !== null) {
			$this->cache_path = Path::from($cachePath, $this->app->paths->get('project'))
				->getAbsolutePath();
		} else {
			$this->cache_path = $this->app->paths->get('cache')->append('container')->getAbsolutePath();
		}

		$enableCache = (bool) $config->get("enable_cache", false);
		$write_proxies_to_file = (bool) $config->get("write_proxies", true);

		if ($enableCache || $write_proxies_to_file) {
			$this->ensureCachePathExists($this->cache_path);
		}

		if ($enableCache) {
			$builder->enableCompilation($this->cache_path);
		}

		$builder->writeProxiesToFile($write_proxies_to_file, $this->cache_path);

		// Always register runtime definitions with the builder. Compiled containers
		// optimize get(), but calls to make() still consult the live definition
		// source, so skipping these definitions after the first compilation breaks
		// factory-backed entries such as CycleDatabase.
		$this->definitions = [];

		// default dependencies
		$this->definitions[ExecutorInterface::class] = factory(ExecutorFactory::class);

		// Supply the application registry to services that also support standalone use.
		foreach ([
			FilesystemAdapterFactory::class,
			LoggerFactory::class,
			RouterFactory::class,
			ServeCommand::class,
			SessionFactory::class,
			PlatesEngineFactory::class,
			ViewManager::class,
		] as $class) {
			$this->definitions[$class] = autowire($class)->constructorParameter('paths', get(PathRegistry::class));
		}

		foreach ($config->get('definitions.services', []) as $name => $service) {
			$this->definitions[$name] = is_object($service) ? $service : create($service);
		}

		foreach ($config->get('definitions.factories', []) as $name => $factory) {
			$this->definitions[$name] = factory($factory);
		}

		foreach ($config->get('definitions.invokables', []) as $key => $object) {
			$name = is_numeric($key) ? $object : $key;
			$this->definitions[$name] = create($object);
			if ($name !== $object) {
				// create an alias to the service itself
				$this->definitions[$object] = get($name);
			}
		}

		foreach ($config->get('definitions.autowires', []) as $name) {
			$this->definitions[$name] = autowire($name);
		}

		foreach ($config->get('definitions.aliases', []) as $alias => $target) {
			$this->definitions[$alias] = get((string) $target);
		}

		// A custom authorization service chooses whether to expose permission checks.
		if (! isset($this->definitions[AuthorizationServiceInterface::class])) {
			$this->definitions[PermissionAuthorizationInterface::class] ??= get(PolicyAuthorizationService::class);
			$this->definitions[AuthorizationServiceInterface::class] = get(PermissionAuthorizationInterface::class);
		}

		foreach ($config->get('definitions.delegators', []) as $name => $delegators) {
			foreach ($delegators as $delegator) {
				$previous = $name . '-' . ++$this->delegatorCounter;
				$this->definitions[$previous] = $this->definitions[$name];
				$this->definitions[$name] = $this->createDelegatorFactory($delegator, $previous, $name);
			}
		}

		$builder->addDefinitions($this->definitions);

		if (! $config->get("enable_cache", false)) {
			$builder->addDefinitions(
				new ConfigDefinitionSource(
					$config
				)
			);
		}

		// default autowire is true
		$autowire = $config->get("autowire", true);
		$builder->useAutowiring($autowire);

		if ($config->get('definition_cache', false)) {
			$builder->enableDefinitionCache();
		}

		// default autowire is true
		$use_attributes = $config->get("use_attributes", true);
		$builder->useAttributes($use_attributes);

		$container = $builder->build();

		return $container;
	}

	private function ensureCachePathExists(string $cachePath): void
	{
		if (is_dir($cachePath)) {
			return;
		}

		if (! mkdir($cachePath, 0777, true) && ! is_dir($cachePath)) {
			throw new RuntimeException(sprintf(
				'Unable to create container cache directory "%s".',
				$cachePath
			));
		}
	}

	private function createDelegatorFactory(string $delegator, string $previous, string $name): DefinitionHelper
	{
		return factory(function (
			ContainerInterface $container,
			string $delegator,
			string $previous,
			string $name
		) {
			$factory = new $delegator();
			$callable = function () use ($previous, $container) {
				return $container->get($previous);
			};

			return $factory($container, $name, $callable);
		})->parameter('delegator', $delegator)
		  ->parameter('previous', $previous)
		  ->parameter('name', $name);
	}
}
