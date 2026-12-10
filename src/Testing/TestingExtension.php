<?php

declare(strict_types=1);

namespace ON\Testing;

use DI\Container;
use function is_array;
use function is_callable;
use ON\Auth\AuthExtension;
use ON\Auth\Storage\ArrayStorage;
use ON\Auth\Storage\StorageInterface;
use ON\Config\AppConfig;
use ON\Config\Init\Event\ConfigConfigureEvent;
use ON\Console\Init\Event\ConsoleReadyEvent;
use ON\Container\ContainerConfig;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\Container\Init\Event\ContainerReadyEvent;
use ON\Data\DataRuntime;
use ON\DataIntegration\DataExtension;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseExtension;
use ON\DB\DatabaseInterface;
use ON\DB\DatabaseStoreInterface;
use ON\DB\DebugPDO\DebugPDO;
use ON\Event\EventsExtension;
use ON\Event\NamedEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\After;
use ON\Init\Attribute\Before;
use ON\Init\Attribute\On;
use ON\Middleware\Init\Event\PipelineReadyEvent;
use ON\RestApi\RestApiConfig;
use ON\RestApi\RestApiExtension;
use ON\Router\Init\Event\RouterSetupEvent;
use ON\Testing\Database\PersistentDatabaseStore;
use ON\Testing\Database\TestDataRuntimeFactory;
use ON\Testing\Database\TestTransactionState;
use ON\Testing\Event\EventRecorder;
use ON\Testing\Query\QueryLog;
use RuntimeException;

final class TestingExtension extends AbstractExtension
{
	public const ID = 'testing';

	#[Before]
	public function onConfigConfigureDefaults(ConfigConfigureEvent $event): void
	{
		$config = $event->config;

		$appConfig = $config->get(AppConfig::class);
		$appConfig->set('app.pipeline_file', $this->options['pipelineFile'] ?? null);

		$containerConfig = $config->get(ContainerConfig::class);
		$containerConfig->set('enable_cache', false);
		$containerConfig->set('write_proxies', false);

		if (($this->options['sqlite'] ?? false) === true && $this->app->hasExtension(DatabaseExtension::class)) {
			$dbName = (string) ($this->options['databaseName'] ?? 'default');
			$dsn = (string) ($this->options['sqliteDsn'] ?? 'sqlite::memory:');

			$dbConfig = $config->get(DatabaseConfig::class);
			$dbConfig->addDatabase(
				name: $dbName,
				dsn: $dsn,
				wrapper_class: DebugPDO::class,
			);
			$dbConfig->set("databases.{$dbName}.init_queries", ['PRAGMA foreign_keys = ON']);
		}

		$restOptions = $this->options['restApi'] ?? null;
		if (is_array($restOptions) && $restOptions !== [] && $this->app->hasExtension(RestApiExtension::class)) {
			$restConfig = $config->get(RestApiConfig::class);
			foreach ($restOptions as $key => $value) {
				$restConfig->set((string) $key, $value);
			}
		}
	}

	#[After]
	public function onConfigConfigureCustom(ConfigConfigureEvent $event): void
	{
		foreach ($this->callbacks('configCallbacks') as $callback) {
			$callback($event->config, $this->app);
		}
	}

	#[After]
	public function onContainerConfigure(ContainerConfigureEvent $event): void
	{
		if ($this->app->hasExtension(AuthExtension::class)) {
			$event->containerConfig->addAlias(StorageInterface::class, ArrayStorage::class);
		}

		if ($this->app->hasExtension(DatabaseExtension::class)) {
			$event->containerConfig->set('definitions.services.' . DatabaseStoreInterface::class, PersistentDatabaseStore::class);

			if (isset($this->options['transactionState']) && $this->app->hasExtension(DataExtension::class)) {
				$event->containerConfig->addFactory(DataRuntime::class, TestDataRuntimeFactory::class);
			}
		}
	}

	#[Before]
	public function onContainerReady(ContainerReadyEvent $event): void
	{
		$container = $event->container;
		$transactionState = $this->options['transactionState'] ?? null;
		if ($transactionState instanceof TestTransactionState) {
			if (! $container instanceof Container) {
				throw new RuntimeException('TestTransactionState requires ' . Container::class . '.');
			}

			$container->set(TestTransactionState::class, $transactionState);
		}

		$fakes = $this->options['fakes'] ?? [];
		if (is_array($fakes) && $fakes !== []) {
			if (! $container instanceof Container) {
				throw new RuntimeException('Container faking requires ' . Container::class . '.');
			}

			foreach ($fakes as $id => $instance) {
				$container->set((string) $id, $instance);
			}
		}

		if (! $this->app->hasExtension(EventsExtension::class)) {
			return;
		}

		/** @var EventsExtension $eventsExt */
		$eventsExt = $this->app->ext(EventsExtension::class);
		$queryLog = $this->options['queryLog'] ?? null;

		if ($queryLog instanceof QueryLog) {
			$eventsExt->registerListener('core.db.manager.create', static function (NamedEvent $namedEvent) use ($queryLog): void {
				$database = $namedEvent->getSubject();
				if (! $database instanceof DatabaseInterface) {
					return;
				}

				$connection = $database->getConnection();
				if ($connection instanceof DebugPDO) {
					$connection->setQueryRecorder($queryLog);
				}
			});
		}

		$eventRecorder = $this->options['eventRecorder'] ?? null;
		if ($eventRecorder instanceof EventRecorder) {
			$eventsExt->eventDispatcher = $eventRecorder->wrap($eventsExt->eventDispatcher);
		}
	}

	#[On(optional: true)]
	public function onDataDefinitionConfigure(DataDefinitionConfigureEvent $event): void
	{
		foreach ($this->callbacks('collectionCallbacks') as $callback) {
			$callback($event->registry, $this->app);
		}
	}

	#[On(optional: true)]
	public function onRouterSetup(RouterSetupEvent $event): void
	{
		foreach ($this->callbacks('routeCallbacks') as $callback) {
			$callback($event->router, $this->app);
		}
	}

	#[On(optional: true)]
	public function onPipelineReady(PipelineReadyEvent $event): void
	{
		foreach ($this->callbacks('pipelineCallbacks') as $callback) {
			$callback($event->pipeline, $this->app);
		}
	}

	#[On(optional: true)]
	public function onConsoleReady(ConsoleReadyEvent $event): void
	{
		$commands = $this->options['consoleCommands'] ?? [];
		if (! is_array($commands)) {
			return;
		}

		foreach ($commands as $command) {
			$event->console->addCommand($command);
		}
	}

	/**
	 * @return list<callable>
	 */
	private function callbacks(string $key): array
	{
		$list = $this->options[$key] ?? [];
		if (! is_array($list)) {
			return [];
		}

		$callbacks = [];
		foreach ($list as $item) {
			if (is_callable($item)) {
				$callbacks[] = $item;
			}
		}

		return $callbacks;
	}
}
