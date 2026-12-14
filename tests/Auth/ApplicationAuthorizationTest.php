<?php

declare(strict_types=1);

namespace Tests\ON\Auth;

use ON\Auth\AbstractPolicy;
use ON\Auth\AuthenticationServiceInterface;
use ON\Auth\AuthorizationServiceInterface;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PolicyGate;
use ON\Auth\ResourceOperation;
use ON\Auth\ResourcePolicyInterface;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\DataIntegration\OperationContext;
use ON\DataIntegration\RepositoryManager;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\Before;
use ON\Init\Attribute\On;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;

final class ApplicationAuthorizationTest extends TestCase
{
	public function testAppOwnsItsAuthorizationApiAndIdentityShape(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withSqlite()->withExtension(ReportPermissions::class));
		$app->pdo()->exec("INSERT INTO reports (id, team) VALUES (1, 'north'), (2, 'south')");

		$roles = $app->service(AuthorizationServiceInterface::class);
		$this->assertInstanceOf(ReportRoles::class, $roles);
		$app->actingAs(['roles' => ['editor'], 'team' => 'north']);
		$identity = $app->service(AuthenticationServiceInterface::class)->getIdentity();
		$this->assertTrue($roles->isAllowed($identity, 'report.read'));

		$gate = $app->service(PolicyGate::class);
		$this->assertFalse($gate->can(new ResourceOperation('reports', 'publish', $identity)));
		$this->assertTrue($gate->can(new ResourceOperation('reports', 'publish', ['roles' => ['publisher']])));

		$repository = $app->service(RepositoryManager::class);
		$this->assertSame([['id' => 1]], $repository->list('reports', ['id'], $identity));
		$this->expectException(AccessDeniedException::class);
		$repository->list('reports', ['id'], ['roles' => [], 'team' => 'north']);
	}
}

final class ReportPermissions extends AbstractExtension
{
	#[Before]
	public function configure(ContainerConfigureEvent $event): void
	{
		$event->containerConfig->addAliases([
			AuthorizationServiceInterface::class => ReportRoles::class,
			ResourcePolicyInterface::class => ReportAccess::class,
		]);
	}

	#[On]
	public function collections(DataDefinitionConfigureEvent $event): void
	{
		$event->registry->collection('reports')->primaryKey('id')
			->field('id', 'int')->end()
			->field('team', 'string')->end();
		$event->hooks->collection('reports')->policy(ReportAccess::class);
	}
}

/** The application's existing role service knows nothing about collections. */
final class ReportRoles implements AuthorizationServiceInterface
{
	public function isAllowed(array $identity, string $permission): bool
	{
		$roles = $identity['roles'] ?? [];

		return match ($permission) {
			'report.read' => in_array('editor', $roles, true),
			'report.publish' => in_array('publisher', $roles, true),
			default => false,
		};
	}
}

final class ReportAccess extends AbstractPolicy implements ResourcePolicyInterface
{
	public function __construct(private ReportRoles $roles)
	{
	}

	public function can(ResourceOperation $operation): bool
	{
		return $operation->resource === 'reports' && $operation->action === 'publish'
			&& is_array($operation->user) && $this->roles->isAllowed($operation->user, 'report.publish');
	}

	public function list(OperationContext $operation): bool
	{
		return is_array($operation->user) && isset($operation->user['team'])
			&& $this->roles->isAllowed($operation->user, 'report.read');
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('team', static fn (FieldSourceInterface $row) => x()->eq($row->field('team'), $user['team']));
	}
}
