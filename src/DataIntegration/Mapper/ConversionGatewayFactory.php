<?php

declare(strict_types=1);

namespace ON\DataIntegration\Mapper;

use DI\FactoryInterface;
use ON\Application;
use ON\Config\ConfigExtension;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Metadata\CachedListItemTypeExtractor;
use ON\Data\Mapper\Metadata\ListItemTypeExtractorInterface;
use ON\Data\Mapper\Metadata\MapCollectionAttributeExtractor;
use ON\Data\Mapper\Metadata\PhpDocListItemTypeExtractor;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;

final class ConversionGatewayFactory
{
	public function __invoke(ContainerInterface $container): ConversionGateway
	{
		if (! $container instanceof FactoryInterface) {
			throw new RuntimeException(
				'Conversion gateway construction requires a container that implements DI\\FactoryInterface.'
			);
		}

		$config = $this->config($container);
		$gateway = ConversionGateway::createDefault(
			$this->resolveListItemTypeExtractors($config, $container)
		);
		$gateway->getMapperManager()->setConstructor(
			static function (string $component) use ($container): object {
				try {
					$instance = $container->make($component);

					if (! $instance instanceof $component) {
						throw new RuntimeException(sprintf(
							'Container returned an invalid mapper component for "%s".',
							$component
						));
					}

					return $instance;
				} catch (NotFoundExceptionInterface) {
				}

				return new $component();
			}
		);

		// Prefer request adaptation over ObjectMapper for ServerRequestInterface roots.
		$gateway->getMapperManager()->prepend(PsrRequestMapper::class);

		// MapperManager::prepend() unshifts, so apply declared prepends in reverse
		// to preserve declaration order as runtime precedence (first prepended = first tried).
		foreach (array_reverse($config->prependedComponents) as $component) {
			$gateway->getMapperManager()->prepend($component);
		}

		foreach ($config->components as $component) {
			$gateway->getMapperManager()->register($component);
		}

		return $gateway;
	}

	/**
	 * @return list<ListItemTypeExtractorInterface>|null
	 */
	private function resolveListItemTypeExtractors(
		DataMapperConfig $config,
		FactoryInterface $container,
	): ?array {
		if ($config->listItemTypeExtractors !== null) {
			$extractors = [];
			foreach ($config->listItemTypeExtractors as $extractorClass) {
				$extractors[] = $this->instantiateExtractor($extractorClass, $container);
			}

			return $extractors;
		}

		if ($config->phpDocListItemTypes === true) {
			return [
				new MapCollectionAttributeExtractor(),
				new CachedListItemTypeExtractor(new PhpDocListItemTypeExtractor()),
			];
		}

		if ($config->phpDocListItemTypes === false) {
			return [
				new MapCollectionAttributeExtractor(),
			];
		}

		return null;
	}

	private function instantiateExtractor(
		mixed $extractorClass,
		FactoryInterface $container,
	): ListItemTypeExtractorInterface {
		if (
			! is_string($extractorClass)
			|| ! class_exists($extractorClass)
			|| ! is_a($extractorClass, ListItemTypeExtractorInterface::class, true)
		) {
			throw new RuntimeException(sprintf(
				'List item type extractor "%s" must be a class implementing %s.',
				is_scalar($extractorClass) ? (string) $extractorClass : get_debug_type($extractorClass),
				ListItemTypeExtractorInterface::class
			));
		}

		try {
			$instance = $container->make($extractorClass);
		} catch (NotFoundExceptionInterface) {
			$instance = new $extractorClass();
		}

		if (! $instance instanceof ListItemTypeExtractorInterface) {
			throw new RuntimeException(sprintf(
				'Container returned an invalid list item type extractor for "%s".',
				$extractorClass
			));
		}

		return $instance;
	}

	private function config(ContainerInterface $container): DataMapperConfig
	{
		$app = $container->get(Application::class);
		if ($app->hasExtension(ConfigExtension::class)) {
			return $app->ext(ConfigExtension::class)->get(DataMapperConfig::class);
		}

		return new DataMapperConfig();
	}
}
