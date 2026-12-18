<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use InvalidArgumentException;
use ON\DataIntegration\Container\ContainerServiceResolver;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

final class ContainerServiceResolverTest extends TestCase
{
	public function testResolvesTypedServiceFromContainer(): void
	{
		$service = new stdClass();
		$resolver = new ContainerServiceResolver($this->createContainer([
			stdClass::class => $service,
		]));

		$this->assertSame($service, $resolver->resolve(stdClass::class));
	}

	public function testRejectsEmptyServiceIdentifier(): void
	{
		$resolver = new ContainerServiceResolver($this->createContainer([]));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Service identifier must be a non-empty string.');

		/** @phpstan-ignore argument.type */
		$resolver->resolve('   ');
	}

	public function testRejectsNonObjectContainerEntry(): void
	{
		$resolver = new ContainerServiceResolver($this->createContainer([
			stdClass::class => 'not-an-object',
		]));

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage("Container entry 'stdClass' must resolve to an object, string returned.");

		$resolver->resolve(stdClass::class);
	}

	public function testRejectsMismatchedServiceInstanceType(): void
	{
		$resolver = new ContainerServiceResolver($this->createContainer([
			ContainerInterface::class => new stdClass(),
		]));

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('must resolve to an instance of Psr\\Container\\ContainerInterface, stdClass returned.');

		$resolver->resolve(ContainerInterface::class);
	}

	/**
	 * @param array<string, mixed> $entries
	 */
	private function createContainer(array $entries): ContainerInterface
	{
		return new class ($entries) implements ContainerInterface {
			/** @param array<string, mixed> $entries */
			public function __construct(private readonly array $entries)
			{
			}

			public function get(string $id): mixed
			{
				if (! array_key_exists($id, $this->entries)) {
					throw new RuntimeException("Service '{$id}' not found.");
				}

				return $this->entries[$id];
			}

			public function has(string $id): bool
			{
				return array_key_exists($id, $this->entries);
			}
		};
	}
}
