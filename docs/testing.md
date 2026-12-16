# Testing

## Running Checks & Tests

```bash
# Run full local CI check (composer validation, PHPUnit, PHPStan, and code style)
composer check

# Run individual checks
composer test
composer analyse
composer check-style

# Fix code style issues automatically
composer fix-style

# Run specific test file
./vendor/bin/phpunit tests/Testing/HttpAndPagePipelineTest.php

# Run with coverage
./vendor/bin/phpunit --coverage-html coverage
```

## Static analysis

Run `composer analyse` (or `composer check`) after installing development
dependencies with Composer. By default, `composer install` and CI use the locked
`guilhermeaiolfi/overnight-data` revision recorded in `composer.lock`. For local
co-development against a sibling `ondata` checkout, opt in via `ON_DATA_PATH`:

```bash
# POSIX
ON_DATA_PATH=../ondata composer dump-autoload

# PowerShell
$env:ON_DATA_PATH='../ondata'; composer dump-autoload
```

PHPStan checks `src/` at level 5 against PHP 8.3, the minimum supported version.
The optional Image and Swoole integrations are excluded because they require
dependencies outside the default install. Tests and benchmarks are outside the
analysis scope.

## Integration & Pipeline Testing (`ON\Testing`)

Use `ON\Testing\TestCase` (or the `ON\Testing\InteractsWithTestApplication` trait on your own PHPUnit `TestCase`) to boot an isolated, zero-disk-artifact application that executes real PSR-15 middleware, routing, validation, auth, `ON\Data`, REST, GraphQL, and Console pipelines.

### Booting a Test Application

```php
use ON\Auth\AllowAllPolicy;
use ON\DataIntegration\Definition\Registry;
use ON\Router\RouterExtension;
use ON\Testing\Preset\GraphQLPreset;
use ON\Testing\Preset\RestApiPreset;
use ON\Testing\TestCase;

final class PostPipelineTest extends TestCase
{
    public function testCreateAndListPosts(): void
    {
        $this->bootApp(static function ($builder): void {
            $builder
                ->with(RestApiPreset::class)
                ->with(GraphQLPreset::class)
                ->withCollections(static function (Registry $registry): void {
                    $registry->collection('post')
                        ->policy(AllowAllPolicy::class)
                        ->primaryKey('id')
                        ->field('id', 'int')->autoIncrement(true)->end()
                        ->field('title', 'string')->validation('required')->end()
                        ->end();
                })
                ->withRoutes(static function (RouterExtension $router): void {
                    $router->get('/health', HealthPage::class . '::index');
                });
        });

        // ...
    }
}
```

You can also boot directly without the trait via `TestApplication::boot(...)` or `TestApplication::builder()`:

```php
$app = TestApplication::boot([
    'presets' => [RestApiPreset::class => []],
    'collections' => static function (Registry $registry): void { /* ... */ },
]);
try {
    $app->getJson('/items/post')->assertOk();
} finally {
    $app->tearDown();
}
```

When using `ON\Testing\TestCase` or `InteractsWithTestApplication`, `tearDown()` runs automatically via PHPUnit's `#[After]` hook and restores `Application::$instance`, `$_ENV`, error-reporting settings, `Mapping::resetDefaultGateway()`, and any open transactions.

### Composing Test Presets

Pass options as the second argument to `with()`. REST options configure `RestApiConfig`, and GraphQL options configure `GraphQLExtension`.

```php
$builder
    ->with(RestApiPreset::class, ['endpointUri' => '/api'])
    ->with(GraphQLPreset::class, ['path' => '/query']);
```

To share setup for your own extension, implement `ON\Testing\Preset\TestPresetInterface` with a static `configure(TestApplicationBuilder $builder, array $options): void` method. It runs when `with()` is called. Use the regular builder methods to add extensions, config, routes, collections, or service fakes.

### In-Memory SQLite & Transaction Rollbacks

`withCollections()`, `withData()`, `withSqlite()`, and the REST and GraphQL presets enable SQLite by default. `withoutDatabase()` disables the automatic database setup. With SQLite enabled, `TestApplication`:

1. Configures an in-memory `sqlite::memory:` `PdoDatabase` wrapped in `DebugPDO` with `PRAGMA foreign_keys = ON`.
2. Keeps the database instance open across multiple HTTP requests via `PersistentDatabaseStore` (bypassing `DatabaseScopeMiddleware` cleanup between requests).
3. Runs `SchemaSynchronizer::push()` from `Registry`. Each application gets a fresh database. The connection closes at teardown, and writes use the application's ordinary transaction boundaries.

Choose `withTransactions()` before boot when a test needs to roll back changes within the same application. This opens an outer rollback transaction after schema setup and runs application transactions inside SQLite savepoints. Use `resetDatabase()` to roll back and start a fresh transaction mid-test.

When testing schema or migration console commands (`schema:push`, `db:migrate:*`), use `withoutSchemaSync()` so the command controls schema setup:

```php
$this->bootApp(static function ($builder): void {
    $builder
        ->withSqlite()
        ->withoutSchemaSync()
        ->withConsole()
        ->withCollections(/* ... */);
});

$this->console('schema:push', ['--dry-run' => true])
    ->assertSuccessful()
    ->assertOutputContains('CREATE TABLE');
```

### Auth, HTTP, REST, GraphQL & Console Assertions

`TestingExtension` swaps `ON\Auth\Storage\StorageInterface` to `ArrayStorage` so `actingAs()` and `actingAsGuest()` work without touching PHP sessions:

```php
use ON\Auth\User\StandardUser;

$this->actingAs(new StandardUser(['id' => 1, 'role' => 'admin']))
    ->get('/admin')
    ->assertOk()
    ->assertSee('Dashboard');

$this->actingAsGuest()
    ->get('/admin')
    ->assertUnauthorized();
```

HTTP and JSON helpers:

- `$this->get()`, `post()`, `put()`, `patch()`, `delete()`
- `$this->getJson()`, `postJson()`, `putJson()`, `patchJson()`, `deleteJson()`
- `TestResponse`: `assertStatus()`, `assertOk()`, `assertCreated()`, `assertNoContent()`, `assertRedirect()`, `assertBadRequest()`, `assertUnauthorized()`, `assertForbidden()`, `assertNotFound()`, `assertUnprocessable()`, `assertHeader()`, `assertSee()`, `assertJson()`, `assertExactJson()`, `assertJsonPath()`, `assertJsonCount()`, `assertJsonStructure()`
- Note for `RestApi` & `GraphQL`: Collections default-deny (`401`/`403`) until a policy is registered (for example `$registry->collection('post')->policy(AllowAllPolicy::class)`). Register policy and `Behavior` / `RegistryBehavior` class names or plain option arrays on `$registry` rather than closures so `Registry::all()` cache export succeeds.

GraphQL helper:

```php
$this->graphql('{ post(limit: 10) { totalCount items { id title } } }')
    ->assertGraphQLNoErrors()
    ->assertGraphQLData('post.totalCount', 1);
```

### Schema-Driven Fixtures (`RegistryFixture`)

Build attribute arrays or persist rows using deterministic placeholders from field metadata. Supply domain values and foreign keys explicitly or through a fixture factory.

```php
$author = $this->fixtures()->create('author', ['name' => 'Ada']);
$posts = $this->fixtures()->createMany('post', 3, ['author_id' => $author['id']]);

// Or build an unpersisted attribute array:
$draft = $this->fixtures()->make('post', ['author_id' => $author['id']]);
```

`RegistryFixture` uses field types, nullability, and literal defaults, and runs configured PHP field generators. SQLite supplies database-generated values and SQL defaults on insert. Use `define()` for defaults that satisfy your application's validation rules or relationships. Per-record overrides take precedence over the factory.

### Query-Count & N+1 Assertions

Every `TestResponse` records only the SQL statements executed during that request (`QueryLog` slices around the pipeline handle call and filters transaction control statements by default):

```php
$this->getJson('/items/post?fields=id,title,author.name')
    ->assertOk()
    ->assertQueryCountLessThan(4)
    ->assertNoDuplicateQueries();

$log = $this->measureQueries(function (): void {
    // Run arbitrary code under query measurement
});
$log->assertCountAtMost(2)->assertExecuted('FROM post');
```

### Event Recording & Container Fakes

```php
// Record events dispatched through EventDispatcher (GraphQL, RestMiddleware RequestComplete, NamedEvent, etc.)
$this->events()
    ->assertDispatched(RequestComplete::class)
    ->assertNotDispatched(LogoutEvent::class);

// Suppress listeners (supports exact names, classes, interfaces, or wildcards) while still recording events
$this->events()->fake([OrderPlaced::class, 'audit.*']);

// Swap container services before or after boot
$builder->fake(MailerInterface::class, $fakeMailer); // pre-boot
$this->fake(MailerInterface::class, $fakeMailer);    // post-boot
```

---

## Low-Level Unit Testing Controllers/Pages (Without Booting an App)

When testing an isolated middleware or page class directly without booting `TestApplication`, you can wire `Executor` and `ActionMiddlewareDecorator` manually:

```php
use Invoker\ParameterResolver\AssociativeArrayResolver;
use Invoker\ParameterResolver\DefaultValueResolver;
use Invoker\ParameterResolver\NumericArrayResolver;
use Invoker\ParameterResolver\ResolverChain;
use Invoker\ParameterResolver\TypeHintResolver;
use ON\Application;
use ON\Container\Executor\Executor;
use ON\Container\Executor\ExecutorInterface;
use ON\Container\Executor\TypeHintContainerResolver;
use ON\Router\ActionMiddlewareDecorator;
use ON\Router\Route;
use ON\Router\RouteResult;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class MyControllerTest extends TestCase
{
    private ContainerInterface $container;
    private Executor $executor;
    private MyPage $page;

    protected function setUp(): void
    {
        $this->page = new MyPage();
        $this->container = $this->createMock(ContainerInterface::class);

        $parameterResolver = new ResolverChain([
            new TypeHintResolver(),
            new NumericArrayResolver(),
            new AssociativeArrayResolver(),
            new DefaultValueResolver(),
            new TypeHintContainerResolver($this->container),
        ]);
        $this->executor = new Executor($parameterResolver, $this->container);

        $this->container->method('get')
            ->willReturnCallback(function (string $class) {
                return match ($class) {
                    Application::class => $this->createMock(Application::class),
                    Executor::class, ExecutorInterface::class => $this->executor,
                    MyPage::class => $this->page,
                    default => null,
                };
            });
    }
}
```
