# Agent Guidance for Overnight Framework

## Quick Commands

```bash
# Run full local CI check (validate-composer, test, analyse, check-style)
composer check

# Run all tests
composer test

# Run specific test file
php vendor/bin/phpunit tests/GraphQL/GraphQLSQLResolverTest.php

# Run specific test method
php vendor/bin/phpunit --filter=testExecuteGraphQLQueryWithRelations

# Run tests for a module
php vendor/bin/phpunit tests/GraphQL/

# Run static analysis
composer analyse

# Check code style (PSR12 + custom rules)
composer check-style

# Fix code style
composer fix-style

# Run with coverage
php vendor/bin/phpunit --coverage-text
```

## Architecture

- **Namespace**: `ON\` for source (`src/`), `Tests\ON\` for tests (`tests/`)
- **PHP version**: 8.3+
- **Framework type**: PSR-7/PSR-15 compliant PHP library with extension-based architecture
- **Entry point**: `src/Application.php` — loads extensions, manages lifecycle

## Project Structure

```
src/
├── Application.php              # Core bootstrap, extension lifecycle
├── Auth/                        # Authentication & authorization
├── Cache/                       # Symfony Cache wrapper
├── Clockwork/                   # Debug profiler integration
├── Config/                      # Configuration system with Scanner
├── Console/                     # Symfony Console integration
├── Container/                   # PHP-DI based DI container
├── DataIntegration/             # ON\Data registry provider, definition cache & mapper wiring
├── DB/                          # Database abstraction (DatabaseManager, PdoDatabase, native migrations & CLI, optional CycleDatabase)
├── Discovery/                   # Attribute-based class discovery
├── Event/                       # League Event integration
├── Extension/                   # AbstractExtension base class
├── FileRouting/                 # File-based directory routing
├── GraphQL/                     # GraphQL schema generation & CRUD
├── Maintenance/                 # Maintenance mode
├── Middleware/                  # PSR-15 pipeline
├── RateLimit/                   # Rate limiting
├── RestApi/                     # Auto-generated Directus-style REST API endpoints
├── Router/                      # FastRoute integration
├── Validation/                  # Collection validation (somnambulist/validation)
├── View/                        # Template engines (Plates built-in, Latte extension)
└── ...
```

## Extension System

- Access extensions via `$this->app->ext('name')` or shortcuts like `$this->app->events`, `$this->app->container`
- Events extension access: `$this->app->events->dispatch($event)`

## ORM Definition Conventions

Fluent builder pattern on mutable `ON\Data\Definition\Definitions` with `->end()` to navigate back up, compiled via `$definitions->build($services)` into a sealed `ON\Data\Definition\Registry`:

```php
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->autoIncrement(true)->end()
    ->field('name', 'string')->validation('required|max:255')->end()
    ->field('password', 'string')->hidden(true)->end()
    ->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->end()
    ->belongsTo('role', 'role')->innerKey('role_id')->outerKey('id')->end()
    ->end();
```

Register collections via `DataDefinitionConfigureEvent` (`ON\DataIntegration\Init\Event`, payload `$event->definitions`). Sealed runtime registry: `ON\Data\Definition\Registry` (cached via `DefinitionCache` v2 and restored with `Registry::fromArray()`). Build/runtime services resolve through `ON\DataIntegration\Container\ContainerServiceResolver` (`ServiceResolverInterface`).

Key rules:
- `innerKey` = key on the **source** entity (the one defining the relation); `outerKey` = key on the **target** entity (Cycle ORM convention)
- For hasMany/hasOne: `innerKey` is typically the PK (`id`), `outerKey` is the FK on the target (`user_id`)
- For belongsTo: `innerKey` is the FK on the source (`user_id`), `outerKey` is the PK on the target (`id`)
- `getCardinality()` returns `RelationCardinality::SINGLE` or `RelationCardinality::MANY` (`isSingle()` / `isMany()`); `isJunction()` for M2M
- `validation('rules')` — pipe-delimited rules using `somnambulist/validation`
- Native schema DSL on collections/fields/relations: `$collection->index([...])`, `$collection->unique([...])`, `$field->decimal($precision, $scale)`, `$field->unsigned()`, `$field->default(SqlDefault::currentTimestamp())`, `$field->dataType(StorageType|string|null)`, and `$relation->foreignKey(bool)->onDelete(ForeignKeyAction::CASCADE)->onUpdate(...)` (foreign keys are derived automatically for relations unless disabled with `foreignKey(false)`)
- Access fields, relations, and M2M through metadata via getters: `$collection->getFields()`, `$collection->getField('name')`, `$collection->hasField('name')`, `$collection->getRelations()`, `$collection->getRelation('name')`, `$collection->hasRelation('name')`, and `M2MRelation::getThrough()`
- Field `->type()` for schema compilation: canonical types (`int`, `string`, `datetime`, …), built-in `FieldTypeInterface::class` handlers (mapped automatically via `ON\Data\Mapper\StorageType`), or custom `FieldTypeInterface` handlers implementing `ON\Data\Mapper\StorageTypeProviderInterface`. Unknown types fail in `RegistrySchemaBuilder` (and optional `CycleRegistryGenerator`).

## Mapper (`ON\Data\Mapper`)

- Entry point: `ON\Data\Mapper\map()`, hub: `ON\Data\Mapper\ConversionGateway`
- Representations: `StorageRepresentation`, `PhpRepresentation`, `WireRepresentation` (class constants, not strings)
- Field handlers: `FieldTypeInterface` with `getNames()`, `toPhp()`, `fromPhp()`; register via `DataMapperConfig` / `MapperManager::register()` (implement `ON\Data\Mapper\StorageTypeProviderInterface` when a custom handler needs to declare a `StorageType`)
- ORM rows: `map($row)->args($collection)->from(...)->as(...)->to([])` (lists: `->collection()->to([])`)
- RestApi uses DataIntegration's gateway (`Mapping::setDefaultGateway`); tests set the gateway the same way
- Overnight no longer ships `ON\Mapper` / `MapperExtension`

## Testing Conventions

- Test namespace: `Tests\ON\` mapped to `tests/`

## Code Style & Patterns

- **Validation**: `somnambulist/validation` with pipe syntax on field definitions, not in resolvers
- **Behavior boundaries**: Keep every action, permission, flag, and branch needed by only one behavior inside that behavior. Core code must remain independent of individual behaviors. Use the shared `ON\Data\{Operation,Policy,Behavior}` definition, scope, operation, and flush hooks. If a hook is insufficient, extend it in a behavior-independent way and demonstrate it with a test behavior.
- **Unified data runtime**: Use `ON\Data\DataRuntime::query()` and `Session` everywhere (the legacy `RepositoryManager` layer is removed). The raw `DataRuntime` is trusted; always derive `$runtime->forUser($actor)` (including `forUser(null)` for guests) at external boundaries. Register runtime-only behaviors (such as `RevisionAddon`) via `BehaviorResolver::registerForCollection()` without mutating the sealed `Registry`.

## Database Layer

- `PdoDatabase` — default PDO wrapper (`prefix`, `insert_returning`) backing `ON\Data` (`DataRuntime`, `SchemaSynchronizer`) and native migrations (`ON\DB\Migration\*`)
- `CycleDatabase` — optional Cycle ORM wrapper (`composer require cycle/orm cycle/schema-builder`)
- Native migrations: forward-only by default (`MigrationInterface` / `AbstractMigration`, opt-in `ReversibleMigrationInterface`), portable `$ctx->schema()` builders, offline `.snapshot.json` diffing, and token-normalized checksum validation
- CLI commands: `schema:push`, `schema:diff`, `db:migrate:up` (aliases `migrate`, `db:migrate:all`), `db:migrate:down`, `db:migrate:status`, `db:migrate:validate`
- Access: `$this->app->container->get(DatabaseManager::class)->getDatabase()`
