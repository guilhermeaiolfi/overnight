<?php

declare(strict_types=1);

namespace Tests\ON\Auth;

use Laminas\Diactoros\Response\JsonResponse;
use ON\Auth\AbstractPolicy;
use ON\Auth\Action;
use ON\Auth\AuthenticationServiceInterface;
use ON\Auth\AuthorizationServiceInterface;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PermissionAuthorizationInterface;
use ON\Auth\PolicyAuthorizationService;
use ON\Auth\PolicyGate;
use ON\Auth\ResourceOperation;
use ON\Auth\ResourcePolicyInterface;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\Data\Definition\Registry;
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
		$this->assertFalse($app->container()->has(PermissionAuthorizationInterface::class));
		$app->actingAs(42)->getJson('/acl')->assertOk();
		$app->actingAs(43)->getJson('/acl')->assertForbidden();
	}

	public function testDeniedAliasUsesTheCurrentIdentity(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withData()->withoutDatabase()->withExtension(NewsPermissions::class));
		$authorization = $app->service(PermissionAuthorizationInterface::class);
		$this->assertFalse($authorization->can('news::read'));
		$app->actingAs(['roles' => ['publisher'], 'team' => 'north']);
		$this->expectException(AccessDeniedException::class);
		$this->expectExceptionCode(403);
		$authorization->authorize('news::read');
	}

	public function testControllerAndRepositoryUseTheSameApplicationService(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withSqlite()->withExtension(NewsPermissions::class)
			->withRoutes(static function (RouterExtension $router): void {
				$router->get('/news', NewsPage::class . '::index');
			}));
		$app->pdo()->exec("INSERT INTO news_article (id, team) VALUES (1, 'north'), (2, 'south')");

		$authorization = $app->service(PermissionAuthorizationInterface::class);
		$this->assertInstanceOf(NewsAuthorization::class, $authorization);
		$this->assertSame($authorization, $app->service(AuthorizationServiceInterface::class));
		$editor = ['roles' => ['editor'], 'team' => 'north'];
		$app->actingAs($editor);
		$news = $app->registry()->getCollection('news_article');
		$this->assertTrue($authorization->can(new OperationContext($news, Action::List, $editor)));
		$this->assertFalse($authorization->can(new OperationContext($news, Action::Get, $editor)));
		$this->assertTrue($authorization->can('news::read'));
		$authorization->authorize('news::read');
		$this->assertFalse($authorization->can('news::unknown'));
		$this->assertFalse($authorization->can(new ResourceOperation('module:news', 'publish', $editor)));
		$app->getJson('/news')->assertOk();

		$repository = $app->service(RepositoryManager::class);
		$this->assertSame([['id' => 1]], $repository->list('news_article', ['id'], $editor));

		$publisher = ['roles' => ['publisher'], 'team' => 'north'];
		$app->actingAs($publisher);
		$this->assertTrue($authorization->can('dashboard'));
		$authorization->authorize('dashboard');
		$this->assertTrue($authorization->can(new ResourceOperation('module:news', 'publish', $publisher)));
		$this->assertFalse($authorization->can('news::read'));
		$app->getJson('/news')->assertForbidden();

		// The collection policy alone would allow this editor. The service veto must apply everywhere.
		$suspended = $editor + ['suspended' => true];
		$app->actingAs($suspended);
		$app->getJson('/news')->assertForbidden();
		$this->expectException(AccessDeniedException::class);
		$this->expectExceptionCode(403);
		$repository->list('news_article', ['id'], $suspended);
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

final class NewsPage
{
	public function checkPermissions(PermissionAuthorizationInterface $authorization): bool
	{
		return $authorization->can('news::read');
	}

	public function index(): JsonResponse
	{
		return new JsonResponse(['news' => true]);
	}
}

final class NewsPermissions extends AbstractExtension
{
	#[Before]
	public function configure(ContainerConfigureEvent $event): void
	{
		$event->containerConfig->addAliases([
			PermissionAuthorizationInterface::class => NewsAuthorization::class,
			ResourcePolicyInterface::class => NewsAccess::class,
		]);
	}

	#[On]
	public function collections(DataDefinitionConfigureEvent $event): void
	{
		$event->registry->collection('news_article')->primaryKey('id')
			->field('id', 'int')->end()
			->field('team', 'string')->end();
		$event->hooks->collection('news_article')->policy(NewsAccess::class);
	}
}

final class NewsAuthorization extends PolicyAuthorizationService
{
	public function __construct(
		PolicyGate $policies,
		private AuthenticationServiceInterface $auth,
		private Registry $registry,
	) {
		parent::__construct($policies, $auth);
	}

	protected function resolve(mixed $permission): ?OperationContext
	{
		$news = $this->registry->getCollection('news_article');
		if ($permission !== 'news::read' || $news === null) {
			return null;
		}

		return new OperationContext($news, Action::List, $this->auth->getIdentity());
	}

	public function can(mixed $permission): bool
	{
		if ($permission === 'dashboard') {
			return $this->auth->hasIdentity();
		}
		if ($permission instanceof OperationContext && ($permission->user['suspended'] ?? false)) {
			return false;
		}

		return parent::can($permission);
	}

	public function isAllowed(array $identity, string $permission): bool
	{
		$roles = $identity['roles'] ?? [];

		return match ($permission) {
			'news.read' => in_array('editor', $roles, true),
			'news.publish' => in_array('publisher', $roles, true),
			default => false,
		};
	}
}

final class NewsAccess extends AbstractPolicy implements ResourcePolicyInterface
{
	public function __construct(private NewsAuthorization $roles)
	{
	}

	public function can(ResourceOperation $operation): bool
	{
		return $operation->resource === 'module:news' && $operation->action === 'publish'
			&& is_array($operation->user) && $this->roles->isAllowed($operation->user, 'news.publish');
	}

	public function list(OperationContext $operation): bool
	{
		return is_array($operation->user) && isset($operation->user['team'])
			&& $this->roles->isAllowed($operation->user, 'news.read');
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('team', static fn (FieldSourceInterface $row) => x()->eq($row->field('team'), $user['team']));
	}
}
