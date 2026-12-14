<?php

declare(strict_types=1);

namespace Tests\ON\Auth;

use ON\Auth\Action;
use ON\Auth\AllowAllPolicy;
use ON\Auth\AuthExtension;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PermissionAuthorizationInterface;
use ON\Auth\ResourceOperation;
use ON\Auth\ResourcePolicyInterface;
use ON\Auth\User\StandardUser;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\DataIntegration\DataExtension;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\DataIntegration\OperationContext;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\On;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;

final class ResourceAuthorizationTest extends TestCase
{
	public function testMissingResourcePolicyDeniesByDefault(): void
	{
		$app = $this->bootApp();
		$authorization = $app->service(PermissionAuthorizationInterface::class);
		$this->assertFalse($authorization->can('news::read'));
		$operation = new ResourceOperation('module:news', 'publish');
		$this->assertFalse($authorization->can($operation));
		$this->expectException(AccessDeniedException::class);
		$this->expectExceptionCode(401);
		$authorization->authorize($operation);
	}

	public function testApplicationPolicyWorksWithoutDataExtensionOrDatabase(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withExtension(ResourcePermissions::class));
		$this->assertFalse($app->app()->hasExtension(DataExtension::class));
		$authorization = $app->service(PermissionAuthorizationInterface::class);
		$editor = new StandardUser(['id' => 'editor']);
		$publish = new ResourceOperation('module:news', 'publish', $editor);
		$this->assertTrue($authorization->can($publish));
		$authorization->authorize($publish);
		$this->assertFalse($authorization->can(new ResourceOperation('module:news', 'publish')));
		$this->assertFalse($authorization->can(new ResourceOperation('module:reports', 'publish', $editor)));
		$this->expectException(AccessDeniedException::class);
		$this->expectExceptionCode(403);
		$authorization->authorize(new ResourceOperation('module:news', 'remove', $editor));
	}

	public function testSameNameNeverGrantsAccessAcrossPolicyTypes(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withData()->withoutDatabase()->withExtension(ResourcePermissions::class));
		$authorization = $app->service(PermissionAuthorizationInterface::class);
		$registry = $app->registry();
		foreach (['publications', 'reports'] as $name) {
			$resource = new ResourceOperation($name, ReportPermission::Export);
			$collection = new OperationContext($registry->getCollection($name), ReportPermission::Export);
			$this->assertSame($name === 'reports', $authorization->can($resource));
			$this->assertSame($name === 'publications', $authorization->can($collection));
		}
	}

	public function testDefaultServiceWorksWithoutAuthExtension(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withoutExtension(AuthExtension::class)->withData()->withoutDatabase()->withExtension(ResourcePermissions::class));
		$authorization = $app->service(PermissionAuthorizationInterface::class);
		$this->assertTrue($authorization->can(new OperationContext($app->registry()->getCollection('publications'), Action::List)));
	}
}

enum ReportPermission
{
	case Export;
}

final class ResourcePermissions extends AbstractExtension
{
	#[On]
	public function configure(ContainerConfigureEvent $event): void
	{
		$event->containerConfig->addAlias(ResourcePolicyInterface::class, TestResourcePolicy::class);
	}

	#[On(optional: true)]
	public function collections(DataDefinitionConfigureEvent $event): void
	{
		$event->registry->collection('publications');
		$event->registry->collection('reports');
		$event->hooks->collection('publications')->policy(AllowAllPolicy::class);
	}
}

final class TestResourcePolicy implements ResourcePolicyInterface
{
	public function can(ResourceOperation $operation): bool
	{
		return match ($operation->resource) {
			'module:news' => $operation->action === 'publish' && $operation->user?->getId() === 'editor',
			'reports' => $operation->action === ReportPermission::Export,
			default => false,
		};
	}
}
