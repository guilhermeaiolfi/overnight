# Authentication & Authorization

Overnight provides a complete authentication system with extensible authenticators.

## Configuration

```php
use ON\Auth\AuthExtension;

$app->install(new AuthExtension());
```

## Authentication Service

```php
$auth = $app->ext('auth');

// Check if user is logged in
if ($auth->hasIdentity()) {
    $user = $auth->getIdentity();
}

// Get authenticator
$authenticator = $auth->getAuthenticator();
```

## Creating an Authenticator

```php
use ON\Auth\AuthenticatorInterface;
use ON\Auth\Result;

class LoginAuthenticator implements AuthenticatorInterface
{
    public function __construct(
        private UserRepository $users,
        private PasswordHasher $hasher
    ) {}

    public function authenticate(array $credentials): Result
    {
        $email = $credentials['email'] ?? '';
        $password = $credentials['password'] ?? '';

        $user = $this->users->findByEmail($email);

        if (!$user) {
            return new Result(Result::FAILURE_IDENTITY_NOT_FOUND, null, [
                'User not found'
            ]);
        }

        if (!$this->hasher->verify($password, $user->password)) {
            return new Result(Result::FAILURE_CREDENTIAL_INVALID, null, [
                'Invalid password'
            ]);
        }

        return new Result(Result::SUCCESS, $user->id, [
            'Logged in successfully'
        ]);
    }
}
```

## Login Flow

```php
class AuthPage
{
    public function login(): Response
    {
        $data = $this->request->getParsedBody();

        $auth = $this->container->get(AuthenticationService::class);

        $result = $auth->authenticate(
            new LoginAuthenticator($this->users, $this->hasher),
            $data
        );

        if ($result->isValid()) {
            return new RedirectResponse('/dashboard');
        }

        return $this->render('auth/login', [
            'errors' => $result->getMessages(),
        ]);
    }

    public function logout(): Response
    {
        $auth = $this->container->get(AuthenticationService::class);
        $auth->logout();

        return new RedirectResponse('/');
    }
}
```

## Result Codes

```php
Result::FAILURE                       // General failure
Result::FAILURE_IDENTITY_NOT_FOUND    // User doesn't exist
Result::FAILURE_IDENTITY_AMBIGUOUS    // Multiple users found
Result::FAILURE_CREDENTIAL_INVALID    // Wrong password
Result::FAILURE_UNCATEGORIZED         // Other failure
Result::SUCCESS                       // Login successful
```

## User Interface

`AuthenticationServiceInterface::getIdentity()` returns the application's identity. This may be an object, an array of claims, or another value. `null` denotes a guest. `UserInterface` is an optional marker. The ID and roles below belong to this example.

```php
use ON\Auth\User\UserInterface;

class User implements UserInterface
{
    public function __construct(
        public int $id,
        public string $email,
        public array $roles = []
    ) {}

    public function getId(): int|string
    {
        return $this->id;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }
}
```

### Built-in User Classes

```php
// StandardUser - Simple data container
use ON\Auth\User\StandardUser;

$user = new StandardUser(['id' => 123, 'roles' => ['admin', 'editor']]);

// AclUser - Role-based access control
use ON\Auth\User\AclUser;

$user = new AclUser([
    'id' => 123,
    'roles' => ['admin'],
    'permissions' => ['users.read', 'users.write'],
]);
```

## Storage

### Session Storage (default)

```php
use ON\Auth\Storage\SessionStorage;

$storage = new SessionStorage();
```

### Custom Storage

```php
use ON\Auth\StorageInterface;

class CookieStorage implements StorageInterface
{
    public function isEmpty(): bool
    {
        return !isset($_COOKIE['auth_token']);
    }

    public function read(): mixed
    {
        return $_COOKIE['auth_token'] ?? null;
    }

    public function write(mixed $contents): void
    {
        setcookie('auth_token', $contents, time() + 86400, '/');
    }

    public function clear(): void
    {
        setcookie('auth_token', '', time() - 3600, '/');
    }
}
```

## Security Middleware

Protect routes that require authentication:

```php
$pipeline = $app->ext('pipeline');

// Protect all routes under /admin
$pipeline->pipe(new SecurityMiddleware(), 50);
```

### SecurityMiddleware

```php
use ON\Auth\Middleware\SecurityMiddleware;

$middleware = new SecurityMiddleware([
    'login_route' => 'login',
    'allowed_routes' => ['login', 'register'],
]);
```

### Route-Level Security

Mark pages as secure by adding an `isSecure()` method (detected automatically by `SecurityMiddleware`):

```php
class AdminPage
{
    public function isSecure(): bool
    {
        return true;
    }
}
```

## Authorization

Keep authentication in `isSecure()` and permission checks in `checkPermissions()` or the action-specific hook.

`ON\Auth\AuthorizationServiceInterface` is a marker. An application can keep its own API, including role checks or an existing `isAllowed($userId, $resource, $action)` method with a cached ACL. The optional `AuthorizationService` base class has no policy or database dependencies.

Inject `ON\Auth\PermissionAuthorizationInterface` when you need `can($permission)` for a boolean result or `authorize($permission)` to throw on denial. The repository requires this interface for root and nested operations. Its default implementation, `PolicyAuthorizationService`, uses `PolicyGate` for typed operations. You can extend it or implement the interface directly and call `$policies->check($operation, $this)` to reuse the policy and field checks.

If you register only the permission interface, the marker resolves to that same instance. If you already bind the marker to an application service, Overnight leaves that binding alone and installs no parallel permission service. To use the repository, explicitly bind the permission interface to your implementation. Existing Pages using only your own API need no changes.

### Permission names in controllers

A Page can ask for a permission without knowing the collection name, the current user or the REST event that would trigger the same check.

```php
use ON\Auth\PermissionAuthorizationInterface;

class NewsPage
{
    public function checkPermissions(PermissionAuthorizationInterface $authorization): bool
    {
        return $authorization->can('news::read');
    }
}
```

Define the translation in the application's authorization service. Here the news index requires permission to list articles. A detail page can require a separate `Action::Get` check with the article key, even if both actions map to the same ACL permission.

```php
use ON\Auth\Action;
use ON\Auth\AuthenticationServiceInterface;
use ON\Auth\PolicyAuthorizationService;
use ON\Auth\PolicyGate;
use ON\Data\Definition\Registry;
use ON\DataIntegration\OperationContext;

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
}
```

Bind the application service in a `ContainerConfigureEvent` listener.

```php
$event->containerConfig->addAlias(PermissionAuthorizationInterface::class, NewsAuthorization::class);
```

The default service denies unknown names. A translation may also return a `ResourceOperation` for a permission unrelated to a collection. Inside a collection policy, call the application's underlying ACL method, such as `isAllowed($userId, 'module:news', 'read')`. Calling `can('news::read')` from that same list policy would re-enter the policy.

### Named resources

A Page or service can check a named resource without a registry or database.

```php
use ON\Auth\ResourceOperation;

$publish = new ResourceOperation('module:news', 'publish', $user);
$canPublish = $authorization->can($publish);
$authorization->authorize($publish);
```

`can()` returns a boolean. Use `authorize()` to throw `AccessDeniedException` on denial, with code 401 for guests or 403 for an authenticated user. Pass the identity explicitly on each call. Omitting it requests guest access.

Implement `ResourcePolicyInterface` to connect your application's rules to the service. Resource names are strings and actions can be strings or enum cases. This example uses an application role service and an array of claims.

```php
use ON\Auth\ResourceOperation;
use ON\Auth\ResourcePolicyInterface;

final class ApplicationPermissions implements ResourcePolicyInterface
{
    public function __construct(private RolePermissions $roles) {}

    public function can(ResourceOperation $operation): bool
    {
        return match ([$operation->resource, $operation->action]) {
            ['module:news', 'read'] => true,
            ['module:news', 'publish'] => is_array($operation->user)
                && $this->roles->isAllowed($operation->user, 'news.publish'),
            default => false,
        };
    }
}
```

Register the policy in your extension's `ContainerConfigureEvent` listener.

```php
$event->containerConfig->addAlias(ResourcePolicyInterface::class, ApplicationPermissions::class);
```

Without a registered resource policy the default service denies all named resources. A resource and a collection may share a name. Each uses its own policy, so permission to open a module never implicitly grants access to its rows.

### Collection operations

With the data extension installed, a Page can pass a typed operation to the same service used by the [collection repository](../collection-policies.md).

```php
use ON\Auth\Action;
use ON\Auth\AuthenticationServiceInterface;
use ON\Auth\PermissionAuthorizationInterface;
use ON\Data\Definition\Registry;
use ON\DataIntegration\OperationContext;

class PostsPage
{
    public function isSecure(): bool
    {
        return true;
    }

    public function checkPermissions(
        AuthenticationServiceInterface $auth,
        PermissionAuthorizationInterface $authorization,
        Registry $registry,
    ): bool {
        $user = $auth->getIdentity();
        $posts = $registry->getCollection('posts');

        return $user !== null && $posts !== null
            && $authorization->can(new OperationContext($posts, Action::List, $user));
    }
}
```

The default service checks the requested action and fields. Use the repository for the actual operation so row predicates and nested permissions apply. Collection rules can extend `AbstractPolicy`.

## Complete Example

### Login Page

```php
class LoginPage
{
    public function index(): Response
    {
        return $this->render('auth/login');
    }

    public function handleLogin(ServerRequestInterface $request): Response
    {
        $data = $request->getParsedBody();

        $auth = $this->container->get(AuthenticationService::class);

        $result = $auth->authenticate(
            new EmailPasswordAuthenticator(
                $this->container->get(UserRepository::class)
            ),
            [
                'email' => $data['email'],
                'password' => $data['password'],
            ]
        );

        if (!$result->isValid()) {
            return $this->render('auth/login', [
                'errors' => $result->getMessages(),
            ]);
        }

        return new RedirectResponse('/dashboard');
    }
}
```

### Protected Dashboard

```php
class DashboardPage
{
    public function isSecure(): bool
    {
        return true;
    }

    public function index(): string
    {
        return 'Success';
    }

    public function indexSuccess(): Response
    {
        return new HtmlResponse('<h1>Dashboard</h1>');
    }
}
```

## Auth Extension Configuration

```php
use ON\Auth\AuthExtension;

$extension = new AuthExtension([
    'storage' => SessionStorage::class,
    'session_namespace' => 'auth',
]);

$app->install($extension);
```
