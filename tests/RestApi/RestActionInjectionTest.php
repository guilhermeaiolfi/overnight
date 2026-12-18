<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use DI\ContainerBuilder;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\RestApi\Action\Directus\BatchUpdateAction;
use ON\RestApi\Action\Directus\CreateAction;
use ON\RestApi\Action\Directus\FilesAction;
use ON\RestApi\Action\Directus\UpdateAction;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\RestIdentityResolver;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionParameter;

/**
 * PHP-DI does not inject optional constructor params (`Type $x = null`).
 * MutationCoordinator and RestIdentityResolver must stay required, and legacy
 * FileUploadEventEmitter injection must remain removed.
 */
final class RestActionInjectionTest extends TestCase
{
	public function testWriteActionsRequireMutationCoordinatorAndIdentityWithoutDefaultNull(): void
	{
		foreach ([CreateAction::class, UpdateAction::class, BatchUpdateAction::class, FilesAction::class] as $actionClass) {
			$constructor = (new ReflectionClass($actionClass))->getConstructor();
			$this->assertNotNull($constructor);

			foreach ($constructor->getParameters() as $parameter) {
				$this->assertNotSame(
					'fileUploadEventEmitter',
					$parameter->getName(),
					$actionClass . ' must no longer inject FileUploadEventEmitter.',
				);
			}

			$mutations = $this->findParameter($actionClass, 'mutations');
			$this->assertFalse($mutations->isDefaultValueAvailable());
			$this->assertSame(MutationCoordinator::class, $mutations->getType()?->getName());
			$this->assertFalse($mutations->getType()?->allowsNull() ?? true);

			$identity = $this->findParameter($actionClass, 'identity');
			$this->assertFalse($identity->isDefaultValueAvailable());
			$this->assertSame(RestIdentityResolver::class, $identity->getType()?->getName());
			$this->assertFalse($identity->getType()?->allowsNull() ?? true);
		}
	}

	public function testPhpDiAutowiresRestWriteActionsWithoutFileUploadEventEmitter(): void
	{
		$mutations = (new ReflectionClass(MutationCoordinator::class))->newInstanceWithoutConstructor();
		$identity = new RestIdentityResolver();

		$builder = new ContainerBuilder();
		$builder->useAutowiring(true);
		$builder->addDefinitions([
			Registry::class => static fn (): Registry => (new Definitions())->build(),
			RestApiConfig::class => static fn (): RestApiConfig => new RestApiConfig([]),
			MutationCoordinator::class => static fn () => $mutations,
			RestIdentityResolver::class => static fn (): RestIdentityResolver => $identity,
		]);

		$container = $builder->build();
		foreach ([CreateAction::class, UpdateAction::class, BatchUpdateAction::class, FilesAction::class] as $actionClass) {
			$action = $container->get($actionClass);
			$mutationsProp = (new ReflectionClass($actionClass))->getProperty('mutations');
			$identityProp = (new ReflectionClass($actionClass))->getProperty('identity');

			$this->assertSame($mutations, $mutationsProp->getValue($action));
			$this->assertSame($identity, $identityProp->getValue($action));
		}
	}

	/**
	 * @param class-string $actionClass
	 */
	private function findParameter(string $actionClass, string $name): ReflectionParameter
	{
		$constructor = (new ReflectionClass($actionClass))->getConstructor();
		$this->assertNotNull($constructor);

		foreach ($constructor->getParameters() as $parameter) {
			if ($parameter->getName() === $name) {
				return $parameter;
			}
		}

		$this->fail($actionClass . " is missing {$name} constructor parameter.");
	}
}
