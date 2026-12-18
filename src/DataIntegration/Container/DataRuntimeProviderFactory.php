<?php

declare(strict_types=1);

namespace ON\DataIntegration\Container;

use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use Psr\Container\ContainerInterface;

/**
 * Builds a lazy {@see DataRuntimeProvider} backed by the application container
 * so offline definition builds never resolve {@see DataRuntime} or open a database connection.
 */
final class DataRuntimeProviderFactory
{
	public function __invoke(ContainerInterface $container): DataRuntimeProvider
	{
		return new DataRuntimeProvider(
			static fn (): DataRuntime => $container->get(DataRuntime::class),
		);
	}
}
