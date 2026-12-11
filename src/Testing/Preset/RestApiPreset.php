<?php

declare(strict_types=1);

namespace ON\Testing\Preset;

use ON\Application;
use ON\Config\ConfigExtension;
use ON\RestApi\RestApiConfig;
use ON\RestApi\RestApiExtension;
use ON\Testing\TestApplicationBuilder;

final class RestApiPreset implements TestPresetInterface
{
	public static function configure(TestApplicationBuilder $builder, array $options): void
	{
		$builder->withData()->withExtension(RestApiExtension::class);

		if ($options === []) {
			return;
		}

		$builder->withConfig(static function (ConfigExtension $config, Application $app) use ($options): void {
			if ($app->hasExtension(RestApiExtension::class)) {
				$restConfig = $config->get(RestApiConfig::class);
				foreach ($options as $key => $value) {
					$restConfig->set($key, $value);
				}
			}
		});
	}
}
