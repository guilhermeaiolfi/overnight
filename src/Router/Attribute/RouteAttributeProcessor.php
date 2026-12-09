<?php

declare(strict_types=1);

namespace ON\Router\Attribute;

use ON\Application;
use ON\Config\ConfigExtension;
use ON\Config\Scanner\AttributeReader;
use ON\Router\RouterConfig;
use Psr\Container\ContainerInterface;

class RouteAttributeProcessor
{
	protected RouterConfig $config;

	public function __construct(
		protected Application $app,
		protected ContainerInterface $container,
		protected array $options = []
	) {
		$this->config = $app->ext(ConfigExtension::class)->get(RouterConfig::class);
	}

	public function __invoke(AttributeReader $reader): void
	{
		$attributes = $reader->getAttributes([], [Route::class]);
		foreach ($attributes as $attribute) {
			/** @var Route $attribute */
			$this->config->addRoute(
				$attribute->getPath(),
				$attribute->__declaringClass . "::" . $attribute->__methodName,
				empty($attribute->getMethods()) ? null : $attribute->getMethods(),
				$attribute->getName(),
				$attribute->getOptions()
			);
		}
	}
}
