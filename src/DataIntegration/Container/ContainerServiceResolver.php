<?php

declare(strict_types=1);

namespace ON\DataIntegration\Container;

use function class_exists;
use function get_debug_type;
use function interface_exists;
use InvalidArgumentException;
use function is_object;
use ON\Data\Support\ServiceResolverInterface;
use Psr\Container\ContainerInterface;
use function sprintf;
use function trim;
use UnexpectedValueException;

/**
 * Adapts the PSR-11 application container to ON\Data's {@see ServiceResolverInterface}
 * for build-time and runtime policy/behavior resolution.
 */
final readonly class ContainerServiceResolver implements ServiceResolverInterface
{
	public function __construct(
		private ContainerInterface $container,
	) {
	}

	/**
	 * @template T of object
	 * @param class-string<T> $id
	 * @return T
	 */
	public function resolve(string $id): object
	{
		if (trim($id) === '') {
			throw new InvalidArgumentException('Service identifier must be a non-empty string.');
		}

		$service = $this->container->get($id);
		if (! is_object($service)) {
			throw new UnexpectedValueException(sprintf(
				"Container entry '%s' must resolve to an object, %s returned.",
				$id,
				get_debug_type($service),
			));
		}

		if ((class_exists($id) || interface_exists($id)) && ! $service instanceof $id) {
			throw new UnexpectedValueException(sprintf(
				"Container entry '%s' must resolve to an instance of %s, %s returned.",
				$id,
				$id,
				$service::class,
			));
		}

		/** @var T $service */
		return $service;
	}
}
