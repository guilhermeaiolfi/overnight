<?php

declare(strict_types=1);

namespace Tests\ON\Middleware;

use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\JsonResponse;
use ON\Auth\User\StandardUser;
use ON\Config\AppConfig;
use ON\Config\ConfigExtension;
use ON\Router\RouterExtension;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use ON\View\ViewInterface;
use ON\View\ViewResult;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Exercises plain pages through routing, authentication, authorization, validation, and execution.
 */
final class PlainPageIntegrationTest extends TestCase
{
	public function testPlainPageReturnsJsonResponse(): void
	{
		$page = new class () {
			public function index(): JsonResponse
			{
				return new JsonResponse(['status' => 'ok']);
			}
		};

		$this->bootPage($page);
		$response = $this->get('/test')->assertOk()->assertExactJson(['status' => 'ok']);
		$this->assertInstanceOf(JsonResponse::class, $response->raw());
	}

	public function testPlainPageWithViewResult(): void
	{
		$page = new class () {
			public function index(): ViewResult
			{
				return new ViewResult('success', ['message' => 'Hello']);
			}

			public function successView(ViewResult $result): HtmlResponse
			{
				return new HtmlResponse('<h1>' . $result->get('message') . '</h1>');
			}
		};

		$this->bootPage($page);
		$response = $this->get('/test')->assertOk()->assertSee('<h1>Hello</h1>');
		$this->assertInstanceOf(HtmlResponse::class, $response->raw());
	}

	public function testPlainPageWithRouteParams(): void
	{
		$page = new class () {
			public ?int $receivedId = null;

			public function show(int $id): JsonResponse
			{
				$this->receivedId = $id;

				return new JsonResponse(['id' => $id]);
			}
		};

		$this->bootPage($page, action: 'show', path: '/test/{id}');

		$this->get('/test/42')->assertOk()->assertExactJson(['id' => 42]);
		$this->assertSame(42, $page->receivedId);
	}

	public function testPlainPageWithValidation(): void
	{
		$page = new class () {
			public function createValidate(ServerRequestInterface $request): bool
			{
				$body = $request->getParsedBody();

				return ! empty($body['title']);
			}

			public function create(ServerRequestInterface $request): JsonResponse
			{
				return new JsonResponse(['created' => true]);
			}
		};

		$this->bootPage($page, action: 'create', method: 'POST');

		$this->postJson('/test', ['title' => 'My Post'])->assertOk()->assertExactJson(['created' => true]);
	}

	public function testPlainPageValidationFailsWithoutErrorHandler(): void
	{
		$page = new class () {
			public function createValidate(ServerRequestInterface $request): bool
			{
				return false; // always fails
			}

			public function create(): JsonResponse
			{
				return new JsonResponse(['should' => 'not reach']);
			}
		};

		$this->bootPage($page, action: 'create', method: 'POST');

		$this->postJson('/test', [])->assertUnprocessable()->assertExactJson(['error' => 'Unprocessable Entity']);
	}

	public function testPlainPageWithStringReturn(): void
	{
		$page = new class () {
			public function index(): string
			{
				return 'Success';
			}

			public function successView(ViewResult $result): HtmlResponse
			{
				return new HtmlResponse('rendered success');
			}
		};

		$this->bootPage($page);

		$this->get('/test')->assertOk()->assertSee('rendered success');
	}

	public function testPlainPageWithViewInterface(): void
	{
		$mockView = $this->createMock(ViewInterface::class);
		$mockView->method('render')->willReturn('<html>rendered</html>');

		$page = new class ($mockView) {
			public function __construct(public ViewInterface $view)
			{
			}

			public function index(): ViewResult
			{
				return new ViewResult('success', ['title' => 'Test']);
			}

			public function successView(ViewResult $result): HtmlResponse
			{
				return new HtmlResponse($this->view->render($result->toArray(), 'page/index'));
			}
		};

		$this->bootPage($page);

		$this->get('/test')->assertOk()->assertSee('<html>rendered</html>');
	}

	public function testSecurePageBlocksUnauthenticatedUser(): void
	{
		$page = new class () {
			public function isSecure(): bool
			{
				return true;
			}

			public function index(): JsonResponse
			{
				return new JsonResponse(['ok']);
			}
		};

		$this->bootPage($page, login: true);

		$this->get('/test')->assertOk()->assertSee('login page');
	}

	public function testSecurePageAllowsAuthenticatedUser(): void
	{
		$page = new class () {
			public function isSecure(): bool
			{
				return true;
			}

			public function index(): JsonResponse
			{
				return new JsonResponse(['ok']);
			}
		};

		$this->bootPage($page);
		$this->actingAs(new StandardUser(['id' => 1]));

		$this->get('/test')->assertOk()->assertExactJson(['ok']);
	}

	public function testPublicPageWithoutPermissionHooksPassesThrough(): void
	{
		$page = new class () {
			public function index(): JsonResponse
			{
				return new JsonResponse(['ok']);
			}
		};

		$this->bootPage($page);

		$this->get('/test')->assertOk()->assertExactJson(['ok']);
	}

	public function testCheckPermissionsBlocksDeniedUser(): void
	{
		$page = new class () {
			public function checkPermissions(): bool
			{
				return false;
			}

			public function index(): JsonResponse
			{
				return new JsonResponse(['ok']);
			}
		};

		$this->bootPage($page);

		$this->get('/test')->assertForbidden();
	}

	public function testCheckPermissionsAllowsAuthorizedUser(): void
	{
		$page = new class () {
			public function checkPermissions(): bool
			{
				return true;
			}

			public function index(): JsonResponse
			{
				return new JsonResponse(['ok']);
			}
		};

		$this->bootPage($page);

		$this->get('/test')->assertOk()->assertExactJson(['ok']);
	}

	public function testActionSpecificCheckPermissions(): void
	{
		$page = new class () {
			public function checkCreatePermissions(): bool
			{
				return false;
			}

			public function checkPermissions(): bool
			{
				return true;
			} // should NOT be called

			public function create(): JsonResponse
			{
				return new JsonResponse(['ok']);
			}
		};

		$this->bootPage($page, action: 'create', method: 'POST');

		$this->postJson('/test')->assertForbidden();
	}

	public function testValidatePassesOnPlainPage(): void
	{
		$page = new class () {
			public function validate(): bool
			{
				return true;
			}

			public function index(): JsonResponse
			{
				return new JsonResponse(['ok']);
			}
		};

		$this->bootPage($page);

		$this->get('/test')->assertOk()->assertExactJson(['ok']);
	}

	public function testValidateFailsWithErrorHandlerOnPlainPage(): void
	{
		$page = new class () {
			public function validate(): bool
			{
				return false;
			}

			public function handleError(): ViewResult
			{
				return new ViewResult('error', ['msg' => 'bad']);
			}

			public function errorView(ViewResult $result): HtmlResponse
			{
				return new HtmlResponse('Error: ' . $result->get('msg'));
			}
		};

		$this->bootPage($page);

		$this->get('/test')->assertOk()->assertSee('Error: bad');
	}

	public function testActionSpecificValidateOnPlainPage(): void
	{
		$page = new class () {
			public function createValidate(): bool
			{
				return true;
			}

			public function validate(): bool
			{
				return false;
			} // should NOT be called

			public function create(): JsonResponse
			{
				return new JsonResponse(['created']);
			}
		};

		$this->bootPage($page, action: 'create', method: 'POST');

		$this->postJson('/test')->assertOk()->assertExactJson(['created']);
	}

	/** @param non-empty-string $path */
	private function bootPage(
		object $page,
		string $action = 'index',
		string $path = '/test',
		string $method = 'GET',
		bool $login = false,
	): void {
		$this->bootApp(static function (TestApplicationBuilder $builder) use ($page, $action, $path, $method, $login): void {
			$builder->fake($page::class, $page)
				->withRoutes(static function (RouterExtension $router) use ($page, $action, $path, $method, $login): void {
					$router->route($path, $page::class . '::' . $action, [$method]);
					if ($login) {
						$router->get('/login', static fn (): HtmlResponse => new HtmlResponse('login page'));
					}
				});

			if ($login) {
				$builder->withConfig(static function (ConfigExtension $config): void {
					$config->get(AppConfig::class)->set('controllers.login', '/login');
				});
			}
		});
	}
}
