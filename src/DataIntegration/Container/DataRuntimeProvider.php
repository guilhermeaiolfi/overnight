<?php

declare(strict_types=1);

namespace ON\DataIntegration\Container;

use ON\Data\DataRuntime;
use Psr\Container\ContainerInterface;

/** Defer opening the database until a behavior runs, keeping definition compilation offline. */
final readonly class DataRuntimeProvider
{
	public function __construct(private ContainerInterface $container)
	{
	}

	public function get(): DataRuntime
	{
		return $this->container->get(DataRuntime::class);
	}
}
