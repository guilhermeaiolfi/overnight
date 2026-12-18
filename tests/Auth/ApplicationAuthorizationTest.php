<?php

declare(strict_types=1);

namespace Tests\ON\Auth;

use Laminas\Diactoros\Response\JsonResponse;
use ON\Auth\AuthenticationServiceInterface;
use ON\Auth\AuthorizationServiceInterface;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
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

	public function testRuntimeUsesTheApplicationAclThroughTheRegisteredPolicy(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withSqlite()->withExtension(AclBindings::class)->withExtension(NewsPermissions::class));
		$app->pdo()->exec("INSERT INTO news_article (id, team) VALUES (1, 'north'), (2, 'south')");
		$editor = ['id' => 42, 'team' => 'north'];
		$news = $app->registry()->getCollection('news_article');
		$gate = new PolicyGate(new PolicyResolver(new ContainerServiceResolver($app->container())));
		$this->assertTrue($gate->can(new OperationContext($news, Action::List, $editor)));
		$this->assertFalse($gate->can(new OperationContext($news, Action::Get, $editor)));
		$runtime = $app->dataRuntime();
		$query = $runtime->forUser($editor)->query($news);
		$this->assertSame([['id' => 1]], $query->select($query->field('id'))->fetchAll());

		try {
			$deniedQuery = $runtime->forUser(['id' => 43, 'team' => 'north'])->query($news);
			$deniedQuery->select($deniedQuery->field('id'))->fetchAll();
			$this->fail('Expected AccessDeniedException for unauthorized user.');
		} catch (AccessDeniedException $e) {
			$this->assertFalse($e->isGuest());
		}

		try {
			$guestQuery = $runtime->forUser(null)->query($news);
			$guestQuery->select($guestQuery->field('id'))->fetchAll();
			$this->fail('Expected AccessDeniedException for guest.');
		} catch (AccessDeniedException $e) {
			$this->assertTrue($e->isGuest());
		}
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
		$event->definitions->collection('news_article')
			->policy(NewsAccess::class)
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('team', 'string')->end();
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
