<?php

declare(strict_types=1);

namespace Tests\ON\Auth;

use Laminas\Diactoros\Response\JsonResponse;
use ON\Auth\AbstractPolicy;
use ON\Auth\Action;
use ON\Auth\AuthenticationServiceInterface;
use ON\Auth\AuthorizationServiceInterface;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PolicyGate;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\DataIntegration\OperationContext;
use ON\DataIntegration\RepositoryManager;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\On;
use ON\Router\RouterExtension;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;

final class ApplicationAuthorizationTest extends TestCase
{
	public function testExistingAclServiceCanKeepItsOwnApiWithoutPolicyChecks(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withExtension(AclBindings::class)
			->withRoutes(static function (RouterExtension $router): void {
				$router->get('/acl', AclPage::class . '::index');
			}));
		$this->assertInstanceOf(ApplicationAcl::class, $app->service(AuthorizationServiceInterface::class));
		$app->actingAs(42)->getJson('/acl')->assertOk();
		$app->actingAs(43)->getJson('/acl')->assertForbidden();
	}

	public function testRepositoryUsesTheApplicationAclThroughTheRegisteredPolicy(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withSqlite()->withExtension(AclBindings::class)->withExtension(NewsPermissions::class));
		$app->pdo()->exec("INSERT INTO news_article (id, team) VALUES (1, 'north'), (2, 'south')");
		$editor = ['id' => 42, 'team' => 'north'];
		$news = $app->registry()->getCollection('news_article');
		$gate = $app->service(PolicyGate::class);
		$this->assertTrue($gate->can(new OperationContext($news, Action::List, $editor)));
		$this->assertFalse($gate->can(new OperationContext($news, Action::Get, $editor)));
		$repository = $app->service(RepositoryManager::class);
		$this->assertSame([['id' => 1]], $repository->list('news_article', ['id'], $editor));

		$this->expectException(AccessDeniedException::class);
		$this->expectExceptionCode(403);
		$repository->list('news_article', ['id'], ['id' => 43, 'team' => 'north']);
	}
}

final class AclBindings extends AbstractExtension
{
	#[On]
	public function configure(ContainerConfigureEvent $event): void
	{
		$event->containerConfig->addAlias(AuthorizationServiceInterface::class, ApplicationAcl::class);
	}
}

final class ApplicationAcl implements AuthorizationServiceInterface
{
	public function isAllowed(int $userId, string $resource, string $action): bool
	{
		return [$userId, $resource, $action] === [42, 'module:news', 'read'];
	}
}

final class AclPage
{
	public function checkPermissions(AuthenticationServiceInterface $auth, AuthorizationServiceInterface $authorization): bool
	{
		return $authorization instanceof ApplicationAcl
			&& $authorization->isAllowed($auth->getIdentity(), 'module:news', 'read');
	}

	public function index(): JsonResponse
	{
		return new JsonResponse(['news' => true]);
	}
}

final class NewsPermissions extends AbstractExtension
{
	#[On]
	public function collections(DataDefinitionConfigureEvent $event): void
	{
		$event->registry->collection('news_article')->primaryKey('id')
			->field('id', 'int')->end()
			->field('team', 'string')->end();
		$event->hooks->collection('news_article')->policy(NewsAccess::class);
	}
}

final class NewsAccess extends AbstractPolicy
{
	public function __construct(private ApplicationAcl $acl)
	{
	}

	public function list(OperationContext $operation): bool
	{
		return isset($operation->user['id'], $operation->user['team'])
			&& $this->acl->isAllowed($operation->user['id'], 'module:news', 'read');
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('team', static fn (FieldSourceInterface $row) => x()->eq($row->field('team'), $user['team']));
	}
}
