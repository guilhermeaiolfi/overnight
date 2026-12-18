<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Cache\CacheClearerDefinition;
use ON\Cache\Init\Event\CacheClearersConfigureEvent;
use ON\Console\Init\Event\ConsoleReadyEvent;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\Container\Init\Event\ContainerReadyEvent;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapping;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Support\ServiceResolverInterface;
use ON\DataIntegration\Command\DefinitionsClearCommand;
use ON\DataIntegration\Command\DefinitionsWarmupCommand;
use ON\DataIntegration\Container\BehaviorResolverFactory;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\Container\DataRuntimeFactory;
use ON\DataIntegration\Container\DataRuntimeProviderFactory;
use ON\DataIntegration\Container\PolicyGateFactory;
use ON\DataIntegration\Container\PolicyResolverFactory;
use ON\DataIntegration\Definition\DefinitionCache;
use ON\DataIntegration\Definition\DefinitionCacheFactory;
use ON\DataIntegration\Definition\DefinitionRegistryProvider;
use ON\DataIntegration\Mapper\ConversionGatewayFactory;
use ON\Extension\AbstractExtension;
use ON\FS\Path;
use ON\Init\Attribute\After;
use ON\Init\Attribute\On;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class DataExtension extends AbstractExtension
{
	public const ID = 'data';

	#[On]
	public function onContainerConfigure(ContainerConfigureEvent $event): void
	{
		$event->containerConfig->addFactories([
			Registry::class => DefinitionRegistryProvider::class,
			DefinitionCache::class => DefinitionCacheFactory::class,
			ConversionGateway::class => ConversionGatewayFactory::class,
			BehaviorResolver::class => BehaviorResolverFactory::class,
			PolicyResolver::class => PolicyResolverFactory::class,
			PolicyGate::class => PolicyGateFactory::class,
			DataRuntime::class => DataRuntimeFactory::class,
			DataRuntimeProvider::class => DataRuntimeProviderFactory::class,
		]);
		$event->containerConfig->addAlias(ServiceResolverInterface::class, ContainerServiceResolver::class);
	}

	/**
	 * Overnight DatabaseManager connection name used by the shared DataRuntime.
	 */
	public function getDatabaseName(): ?string
	{
		$database = $this->options['database'] ?? null;

		return is_string($database) && $database !== '' ? $database : null;
	}

	/**
	 * Cycle database name within the DatabaseManager connection.
	 */
	public function getCycleDatabaseName(): string
	{
		$cycleDatabase = $this->options['cycleDatabase'] ?? null;

		return is_string($cycleDatabase) && $cycleDatabase !== '' ? $cycleDatabase : 'default';
	}

	// Install the default gateway after the regular ContainerReady listeners.
	#[After]
	public function onContainerReady(ContainerReadyEvent $event): void
	{
		Mapping::setDefaultGateway($event->container->get(ConversionGateway::class));
	}

	#[On(optional: true)]
	public function onConsoleReady(ConsoleReadyEvent $event): void
	{
		$event->console->addCommand(DefinitionsClearCommand::class);
		$event->console->addCommand(DefinitionsWarmupCommand::class);
	}

	#[On(optional: true)]
	public function onCacheClearersConfigure(CacheClearersConfigureEvent $event): void
	{
		$event->registry->add(new CacheClearerDefinition(
			name: 'data-definitions',
			label: 'ON\Data definitions',
			clear: static function (ContainerInterface $container, OutputInterface $output): void {
				$container->get(DefinitionCache::class)->clear();
			},
			priority: 92,
			description: 'Clears cached ON\Data definition registry.'
		));
	}

	public function getCacheFile(): string
	{
		$cacheFile = $this->options['cache_file'] ?? $this->options['cache_path'] ?? null;

		if (is_string($cacheFile) && trim($cacheFile) !== '') {
			return Path::from($cacheFile, $this->app->paths->get('project'))->getAbsolutePath();
		}

		return $this->app->paths->get('cache')->append('data-definitions.php')->getAbsolutePath();
	}
}
