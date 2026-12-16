# Overnight Framework

A modern PHP framework with PSR-7/PSR-15 compliance, dependency injection, and powerful routing.

## Features

- **PSR-7/PSR-15 Compliant** - Full HTTP message and middleware support
- **Dependency Injection** - PHP-DI based container with autowiring
- **Powerful Routing** - FastRoute integration with route groups and file-based routing
- **Template Engines** - Support for Plates and Latte
- **Authentication** - Built-in auth with session storage
- **Data & Schema** - `ON\Data` schema diff, `schema:push`, native PHP migrations (`db:migrate:*`), and optional Cycle ORM support
- **Events** - Typed event object system with auto-ordered lifecycle
- **i18n** - Full translation support
- **CLI** - Symfony Console integration (`schema:push`, `schema:diff`, `db:migrate:up` / `migrate`, `db:migrate:down`, `db:migrate:status`)
- **Debugging** - Clockwork profiling, Whoops error pages
- **REST API** - Auto-generated Directus-style REST endpoints from entity definitions
- **GraphQL** - Auto-generated GraphQL API from entity definitions
- **Rate Limiting** - Built-in rate limit support
- **Maintenance Mode** - Built-in maintenance mode
- **Image Processing** - Image manipulation support
- **Storage** - DB-agnostic `ON\Storage` disks, `LocalStorageDriver`, and optional Flysystem v3 adapter

## Quick Start

### Installation

```bash
composer install
```

Composer installs the locked ON Data revision from GitHub. For local development,
you can either put a separate ON Data checkout in `packages/overnight-data/` and
run `composer install`, or opt in to a sibling/custom checkout via `ON_DATA_PATH`:

```bash
# POSIX
ON_DATA_PATH=../ondata composer dump-autoload

# PowerShell
$env:ON_DATA_PATH='../ondata'; composer dump-autoload
```

PHP edits in that checkout take effect immediately. CI and `composer install --no-dev`
use the locked GitHub copy.

Applications that install Overnight from GitHub can register both GitHub
repositories in their own Composer manifest. Composer reads repositories from
the application manifest when Overnight is a dependency. For example, from the
application root:

```bash
composer config repositories.overnight vcs https://github.com/guilhermeaiolfi/overnight.git
composer config repositories.overnight-data vcs https://github.com/guilhermeaiolfi/overnight-data.git
composer require guilhermeaiolfi/overnight:dev-master guilhermeaiolfi/overnight-data:1.2.x-dev
```

To develop an application and its libraries together, add the hook to the
application's root `composer.json` and ignore `/packages/` in the application
repository.

```json
{
    "scripts": {
        "pre-autoload-dump": "ON\\Composer\\LocalPackages::configure"
    }
}
```

Put the application's own Git checkouts in `packages/overnight/` and
`packages/overnight-data/`, or point `ON_OVERNIGHT_PATH` and `ON_DATA_PATH` at
paths relative to the project root or absolute paths on the same drive.
Environment variables take precedence over `packages/`, and all local package
overrides are ignored when `CI` is set or `--no-dev` is used. Each checkout is
optional. The hook selects which PHP files the application loads, while the
application's lockfile controls dependency installation. When a library changes
its Composer requirements, publish the commit and run a targeted Composer update
in the application. For example, run `composer update guilhermeaiolfi/overnight -W`
when Overnight adds a dependency.

### Basic Application

```php
<?php
require 'vendor/autoload.php';

use ON\Application;

$app = new Application([
    'debug' => true,
    'env' => 'dev',
]);

// Extensions are loaded from config/extensions.php by default
// Alternatively, add them to the options:
$app = new Application([
    'debug' => true,
    'env' => 'dev',
    'extensions' => [
        \ON\Config\ConfigExtension::class => [],
        \ON\Container\ContainerExtension::class => [],
        \ON\Router\RouterExtension::class => [],
        \ON\View\ViewExtension::class => [],
    ],
]);

$router = $app->ext('router');
$router->get('/hello/{name}', function(string $name) {
    return new JsonResponse(['message' => "Hello, $name!"]);
});

$app->run();
```

### Creating Pages (Controllers)

```php
class HelloPage
{
    public function greet(string $name): Response
    {
        return new JsonResponse(['message' => "Hello, $name!"]);
    }
}
```

## Documentation

### Getting Started
- [Architecture](architecture.md) - How the framework is structured
- [Controllers](controllers.md) - Pages with auto-injected route parameters
- [Configuration](configuration.md) - Config system and dot notation

### Core Concepts
- [Middleware](middleware.md) - PSR-15 middleware pipeline
- [Extensions](extensions.md) - Framework extension system
- [CLI](cli.md) - Console commands
- [Testing](testing.md) - Writing tests
- [Benchmarking](benchmarking.md) - Tracking bootstrap performance

### Extension Modules
- [Routing](extensions/routing.md) - Routes, parameters, and URL generation
- [Dependency Injection](extensions/di-container.md) - Container and parameter resolution
- [Views](extensions/views.md) - Template rendering with Plates/Latte
- [Authentication](extensions/auth.md) - Auth service, authenticators, guards
- [Database](extensions/database.md) - `PdoDatabase`, native schema diff, migrations, optional Cycle ORM
- [Events](extensions/events.md) - Event dispatcher system
- [Sessions](extensions/sessions.md) - Session management
- [Translation](extensions/translation.md) - i18n support
- [File Routing](extensions/file-routing.md) - File-based directory routing
- [GraphQL](extensions/graphql.md) - Auto-generated GraphQL API
- [REST API](extensions/rest-api.md) - Auto-generated REST endpoints
- [Image Processing](extensions/image.md) - Image manipulation
- [Storage](extensions/storage.md) - DB-agnostic storage disks, path safety & Flysystem adapter
- [Auto-Wiring](extensions/auto-wiring.md) - Automatic extension discovery
- [Maintenance](extensions/maintenance.md) - Maintenance mode
- [Discovery](extensions/discovery.md) - Class discovery via attributes

### Data & Entity Reference
- [Collection policies and behaviors](collection-policies.md) - Repository access, row scopes, field permissions and graph writes
- [ORM Entity Definition](orm-entity-definition.md) - Field types, relations, metadata, native & optional Cycle schema mapping
- [ON\Data Definition Architecture](ondata-cycle-schema-migration.md) - `ON\Data\Definition\Registry`, definition cache, Cycle schema & `ON\Data\Mapper` wiring
- [Action Middleware Decorator](action-middleware-decorator.md) - Dependency resolution in controllers
- [CRUD Module Guide](crud-module.md) - Building full-stack CRUD with GraphQL or REST

## Directory Structure

```
src/
├── Application.php          # Main application class
├── Auth/                    # Authentication/Authorization
├── Benchmark.php            # Benchmarking utility
├── Cache/                   # Cache management (Symfony Cache)
├── Clockwork/               # Debug profiling (Clockwork)
├── Common/                  # Shared traits (AttributesTrait)
├── Config/                  # Configuration system
├── Console/                 # CLI commands (Symfony Console)
├── Container/               # DI container and executors (PHP-DI)
├── DataIntegration/         # ON\Data registry provider, definition cache & mapper wiring
├── DB/                      # Database abstraction (PDO default, native migrations, optional Cycle ORM)
├── Discovery/               # Attribute-based class discovery
├── Event/                   # Event dispatcher (League Event)
├── Exception/               # Framework exceptions
├── Extension/               # Extension base classes & interface
├── FileRouting/             # File-based directory routing
├── FS/                      # Filesystem path management (PathRegistry, PublicAssetManager)
├── GraphQL/                 # GraphQL API schema generation & CRUD
├── Handler/                 # Request handlers (NotFoundHandler)
├── Http/                    # HTTP utilities (RequestContext)
├── Image/                   # Image processing (Intervention)
├── Init/                    # Init system and event lifecycle
├── Logging/                 # Logging (Monolog)
├── Maintenance/             # Maintenance mode
├── Middleware/              # PSR-15 middleware pipeline
├── MiddlewareContainer.php  # Middleware container
├── MiddlewareFactory.php    # Middleware factory
├── MiddlewareFactoryInterface.php
├── RateLimit/               # Rate limiting
├── RequestStack.php         # Request stack
├── RequestStackInterface.php
├── Response/                # Response utilities
├── RestApi/                 # Auto-generated REST API endpoints
├── Router/                  # Routing system (FastRoute)
├── Session/                 # Session handling
├── Storage/                 # DB-agnostic storage (StorageManager, LocalStorageDriver, optional Flysystem)
├── Swoole/                  # Swoole integration
├── Translation/             # i18n support
├── Validation/              # Collection validation (somnambulist/validation)
└── View/                    # Template engines (Plates, Latte)
```

## Requirements

- PHP 8.3+
- PSR-7 (HTTP messages)
- PSR-11 (Container)
- PSR-15 (Middleware)

## License

MIT
