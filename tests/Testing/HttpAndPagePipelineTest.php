<?php

declare(strict_types=1);

namespace Tests\ON\Testing;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response\RedirectResponse;
use ON\Auth\User\StandardUser;
use ON\Router\RouterExtension;
use ON\Testing\TestCase;
use ON\View\ViewResult;
use Psr\Http\Message\ServerRequestInterface;

final class SamplePlainPage
{
	public function show(int $id, string $name, ServerRequestInterface $request): JsonResponse
	{
		return new JsonResponse([
			'id' => $id,
			'name' => $name,
			'query' => $request->getQueryParams(),
			'header' => $request->getHeaderLine('X-Test-Header'),
			'cookie' => $request->getCookieParams()['session_hint'] ?? null,
		]);
	}

	public function createValidate(ServerRequestInterface $request): bool
	{
		$body = $request->getParsedBody();

		return is_array($body) && ! empty($body['title']);
	}

	public function handleCreateError(): ViewResult
	{
		return new ViewResult('error', ['reason' => 'Title is required']);
	}

	public function errorView(ViewResult $result): HtmlResponse
	{
		return new HtmlResponse('<h1>Validation Error: ' . $result->get('reason') . '</h1>', 422);
	}

	public function create(ServerRequestInterface $request): JsonResponse
	{
		$body = (array) $request->getParsedBody();

		return new JsonResponse(['created' => true, 'title' => $body['title']], 201);
	}
}

final class SecureAdminPage
{
	public function isSecure(): bool
	{
		return true;
	}

	public function checkDeletePermissions(): bool
	{
		return false;
	}

	public function index(ServerRequestInterface $request): JsonResponse
	{
		return new JsonResponse(['secret' => 'classified']);
	}

	public function delete(): JsonResponse
	{
		return new JsonResponse(['deleted' => true]);
	}
}

final class HttpAndPagePipelineTest extends TestCase
{
	public function testRouteParameterInjectionValidationAndResponseAssertions(): void
	{
		$this->bootApp(static function ($builder): void {
			$builder->withRoutes(static function (RouterExtension $router): void {
				$router->get('/pages/{id}/{name}', SamplePlainPage::class . '::show');
				$router->post('/pages', SamplePlainPage::class . '::create');
				$router->get('/redirect-me', static fn (): RedirectResponse => new RedirectResponse('/destination', 302));
				$router->get('/no-content', static fn (): EmptyResponse => new EmptyResponse(204));
			});
		});

		$this->withHeader('X-Test-Header', 'alpha')
			->withHeader('x-test-header', 'beta')
			->withCookies(['session_hint' => 'cookie-1']);

		$this->getJson('/pages/42/overnight?filter=active', ['sort' => 'asc'])
			->assertOk()
			->assertSuccessful()
			->assertHeader('Content-Type')
			->assertHeaderMissing('X-Missing-Header')
			->assertJson(['id' => 42, 'name' => 'overnight'])
			->assertJsonPath('query.filter', 'active')
			->assertJsonPath('query.sort', 'asc')
			->assertJsonPath('header', 'beta')
			->assertJsonPath('cookie', 'cookie-1')
			->assertJsonPathExists('query.filter')
			->assertJsonPathMissing('query.nonexistent')
			->assertJsonStructure(['id', 'name', 'query' => ['filter', 'sort']])
			->assertExactJson([
				'id' => 42,
				'name' => 'overnight',
				'query' => ['filter' => 'active', 'sort' => 'asc'],
				'header' => 'beta',
				'cookie' => 'cookie-1',
			]);

		$this->postJson('/pages', ['title' => 'First Post'])
			->assertCreated()
			->assertJsonPath('created', true)
			->assertJsonPath('title', 'First Post');

		$this->postJson('/pages', [])
			->assertUnprocessable()
			->assertSee('Validation Error: Title is required')
			->assertDontSee('created');

		$this->get('/redirect-me')
			->assertRedirect('/destination');

		$this->get('/no-content')
			->assertNoContent();
	}

	public function testActingAsAndAuthorizationThroughRealSecurityMiddlewares(): void
	{
		$this->bootApp(static function ($builder): void {
			$builder->withRoutes(static function (RouterExtension $router): void {
				$router->get('/admin', SecureAdminPage::class . '::index');
				$router->delete('/admin/item', SecureAdminPage::class . '::delete');
			});
		});

		// Unauthenticated request fails SecurityMiddleware with 401
		$this->getJson('/admin')
			->assertUnauthorized();

		// Acting as a user via ArrayStorage passes SecurityMiddleware
		$this->actingAs(new StandardUser(['id' => 1, 'username' => 'admin', 'role' => 'admin']));

		$this->getJson('/admin')
			->assertOk()
			->assertJsonPath('secret', 'classified');

		// AuthorizationMiddleware denies delete via checkDeletePermissions()
		$this->deleteJson('/admin/item')
			->assertForbidden();

		// Switching back to guest clears identity cleanly
		$this->actingAsGuest();

		$this->getJson('/admin')
			->assertUnauthorized();
	}
}
