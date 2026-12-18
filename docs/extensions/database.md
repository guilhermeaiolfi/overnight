# Database, Schema & Migrations

Overnight uses `PdoDatabase` + `ON\Data` (`DataRuntime`, `SchemaSynchronizer`) and native PHP migrations (`ON\DB\Migration\*`) by default. SQLite, MySQL/MariaDB, and PostgreSQL are supported out of the box. Cycle ORM (`ON\DB\Cycle\CycleDatabase`) is optional and requires installing `cycle/orm` and `cycle/schema-builder`.

## Configuration

Register `ON\DB\DatabaseExtension` in `config/extensions.php` (or via `$app->install(DatabaseExtension::class, [])`) and configure connections on `ON\DB\DatabaseConfig`:

```php
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseExtension;
use ON\DB\Migration\MigrationConfig;

// Register the extension (typically in config/extensions.php)
$app->install(DatabaseExtension::class, []);

// Configure databases via DatabaseConfig (signature: $name, $dsn, $attributes = [], $username = '', $password = '', ..., $prefix = '', $insert_returning = null)
$config = new DatabaseConfig();

// MySQL
$config->addDatabase('default', 'mysql:host=localhost;dbname=myapp', [], 'root', 'password');

// PostgreSQL
$config->addDatabase('default', 'pgsql:host=localhost;dbname=myapp', [], 'user', 'pass');

// SQLite with optional table prefix and insert_returning override
$config->addDatabase(
    name: 'default',
    dsn: 'sqlite:' . __DIR__ . '/database.db',
    prefix: 'app_',
    insert_returning: true,
);

// Multiple databases (named arguments also work)
$config->addDatabase(
    name: 'users',
    dsn: 'mysql:host=localhost;dbname=users',
    username: 'root',
    password: '',
);
$config->addDatabase(
    name: 'analytics',
    dsn: 'mysql:host=localhost;dbname=analytics',
    username: 'root',
    password: '',
);

$config->setDefault('default');

// Native migration storage configuration (relative directories resolve against project path)
$config->setMigrationConfig(new MigrationConfig(
    directory: 'migrations',
    table: 'migrations',
));
```

## Schema Definition & Querying (`ON\Data`)

Overnight authors collections on mutable `ON\Data\Definition\Definitions` (via `DataDefinitionConfigureEvent::$definitions`) and compiles them into a sealed `ON\Data\Definition\Registry`. `ON\Data\DataRuntime` and `ON\Data\Database\Schema\SchemaSynchronizer` drive queries, ORM sessions, REST/GraphQL resolution, schema introspection, diffs, and DDL generation without Cycle. If you install optional `cycle/orm` + `cycle/schema-builder` and configure a `CycleDatabase`, `ON\DB\Cycle\Schema\CycleRegistryGenerator` also compiles the same registry into Cycle ORM schema.

```php
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Init;

final class AppDefinitionsExtension extends AbstractExtension
{
    public function register(Init $init): void
    {
        $init->on(DataDefinitionConfigureEvent::class, function (DataDefinitionConfigureEvent $event): void {
            $event->definitions
                ->collection('user')
                ->table('users')
                ->primaryKey('id')
                ->field('id', 'int')->autoIncrement(true)->end()
                ->field('name', 'string')->validation('required|max:255')->end()
                ->field('email', 'string')->unique(true)->validation('required|email')->end()
                ->field('password', 'string')->nullable(true)->hidden(true)->end()
                ->field('created_at', 'datetime')->end()
                ->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->end()
                ->end();
        });
    }
}
```

See [ORM Entity Definition](../orm-entity-definition.md) for the full fluent API (indexes, composite constraints, `decimal()`, `unsigned()`, `SqlDefault`, foreign-key actions, and caching).

### Repository Pattern

```php
class UserRepository
{
    public function __construct(
        private Database $db
    ) {}

    public function find(int $id): ?User
    {
        return $this->db->users->find($id);
    }

    public function findByEmail(string $email): ?User
    {
        return $this->db->users->select()->where('email', $email)->fetchOne();
    }

    public function all(): array
    {
        return $this->db->users->select()->fetchAll();
    }

    public function create(array $data): User
    {
        $user = new User();
        $user->name = $data['name'];
        $user->email = $data['email'];
        $user->createdAt = new \DateTime();

        $this->db->users->insert($user);
        return $user;
    }

    public function update(int $id, array $data): bool
    {
        return $this->db->users->update($id, $data);
    }

    public function delete(int $id): bool
    {
        return $this->db->users->delete($id);
    }
}
```

### Relations

Define relations on collections using the ON\Data fluent builder (`innerKey` on the source collection, `outerKey` on the target collection):

```php
$event->definitions
    ->collection('post')
    ->table('posts')
    ->primaryKey('id')
    ->field('id', 'int')->autoIncrement(true)->end()
    ->field('title', 'string')->end()
    ->field('content', 'text')->end()
    ->field('user_id', 'int')->end()
    ->belongsTo('user', 'user')->innerKey('user_id')->outerKey('id')->end()
    ->end();
```

## Queries

### Select Queries

```php
// Basic select
$users = $db->users->select()->fetchAll();

// Where conditions
$users = $db->users
    ->select()
    ->where('active', true)
    ->where('role', 'admin')
    ->fetchAll();

// Find one
$user = $db->users->select()->where('id', 1)->fetchOne();

// Ordering
$posts = $db->posts
    ->select()
    ->orderBy('createdAt', 'DESC')
    ->fetchAll();

// Limit & Offset
$page = $db->users->select()->limit(10)->offset(20)->fetchAll();

// Aggregation
$count = $db->users->count();
$count = $db->users->count()->where('active', true)->fetchOne();
```

### Insert

```php
$db->users->insert([
    'name' => 'John Doe',
    'email' => 'john@example.com',
    'createdAt' => new \DateTime(),
]);
```

### Update

```php
$db->users->update(1, [
    'name' => 'Jane Doe',
    'email' => 'jane@example.com',
]);

// Or with where
$db->users
    ->update(['active' => true])
    ->where('id', '>', 10)
    ->run();
```

### Delete

```php
$db->users->delete(1);

// Or with where
$db->users->delete()->where('active', false)->run();
```

## Transactions

```php
$db = $app->ext('db');

// Auto transaction
$db->transaction(function($db) {
    $user = $db->users->insert(['name' => 'John']);
    $db->profiles->insert(['userId' => $user->id, 'bio' => 'Test']);
});

// Manual transaction
$db->begin();
try {
    $db->users->insert(['name' => 'John']);
    $db->profiles->insert(['userId' => 1, 'bio' => 'Test']);
    $db->commit();
} catch (\Exception $e) {
    $db->rollback();
    throw $e;
}
```

## Migrations

### Generate Migration

By default, `schema:diff` compares `ON\Data\Definition\Registry` offline against `.snapshot.json` in your migrations directory and generates a forward-only portable PHP migration using `$ctx->schema()` builders:

```bash
# Generate a forward-only portable migration offline and update .snapshot.json
php bin/console schema:diff create_users_table

# Preview generated PHP without writing migration files or updating .snapshot.json
php bin/console schema:diff create_users_table --dry-run

# Opt in to generating a down() rollback method (ReversibleMigrationInterface)
php bin/console schema:diff create_users_table --reversible

# Diff against the live database instead of .snapshot.json
php bin/console schema:diff sync_live --from-db

# Emit dialect-specific raw SQL statements (offline with --dialect or inferred from connection)
php bin/console schema:diff create_users_table --sql --dialect=pgsql

# Create a blank migration for custom SQL or PHP data backfills
php bin/console schema:diff backfill_user_roles --empty
```

### Migration File

Generated and custom migrations are anonymous PHP classes in `YYYYMMDD_HHMMSS_<slug>.php` extending `ON\DB\Migration\AbstractMigration`. Forward-only is the default (`MigrationInterface` only requires `up()`), keeping migrations focused and avoiding lossy or broken automatic rollbacks. To support `db:migrate:down`, implement `ON\DB\Migration\ReversibleMigrationInterface`:

```php
<?php

declare(strict_types=1);

use ON\Data\Database\Schema\Builder\TableBuilder;
use ON\DB\Migration\AbstractMigration;
use ON\DB\Migration\MigrationContext;

return new class () extends AbstractMigration {
    public function description(): string
    {
        return 'Create users table';
    }

    public function up(MigrationContext $ctx): void
    {
        $ctx->schema()->createTable('users', static function (TableBuilder $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
        });
    }
};
```

`MigrationContext` provides `$ctx->schema()` (`ON\Data\Database\Schema\Builder\SchemaBuilder` with `createTable()`, `alterTable()`, `dropTable()`, and `hasTable()`), `$ctx->sql($sql, $params)`, `$ctx->fetchAll(...)`, `$ctx->fetchOne(...)`, `$ctx->pdo()`, `$ctx->connection()`, `$ctx->family()`, and `$ctx->tablePrefix()`. Migrations requiring SQLite table rebuilds automatically override `requiresForeignKeysDisabled(): bool` to `true`, so `MigrationRunner` disables `PRAGMA foreign_keys` outside the transaction, executes the rebuild, verifies `PRAGMA foreign_key_check`, and restores `PRAGMA foreign_keys = ON`.

### Run & Validate Migrations

`MigrationRunner` records a comment- and whitespace-normalized SHA-256 checksum for every executed migration and validates previously executed files before running pending ones:

```bash
# Validate executed migrations and run pending ones (auto-creates tracking table)
php bin/console db:migrate:up
php bin/console migrate
php bin/console db:migrate:all

# Limit number of migrations executed, or bypass checksum validation for one run
php bin/console db:migrate:up --step=1
php bin/console db:migrate:up --no-validate

# Explicitly verify checksums or update stored hashes after an intentional edit
php bin/console db:migrate:validate
php bin/console db:migrate:validate --rehash

# Rollback last reversible migration (or --step=N / entire latest --batch)
php bin/console db:migrate:down
php bin/console db:migrate:down --batch

# Show executed/pending migrations, checksum warnings, and Registry schema drift
php bin/console db:migrate:status
```

## Schema Synchronization (`schema:push`)

During local development, push `ON\Data\Definition\Registry` changes directly without writing migration files:

```bash
# Apply non-destructive changes directly (requires debug mode or --force)
php bin/console schema:push

# Preview planned DDL statements without executing
php bin/console schema:push --dry-run

# Allow destructive changes (dropping columns/tables) and non-debug execution
php bin/console schema:push --accept-data-loss --force
```

Clear definition cache with:

```bash
php bin/console cache:clear
```

## Optional Cycle ORM Integration

Cycle ORM support (`ON\DB\Cycle\CycleDatabase`, `ON\DB\Cycle\Schema\CycleRegistryGenerator`) is optional. To enable it in an application:

```bash
composer require cycle/orm cycle/schema-builder
```

When configured in `DatabaseConfig` via `CycleDatabase::class`, `DatabaseExtension` registers Cycle factories and cache clearers automatically.

## Raw SQL

```php
// Query builder
$users = $db->query(
    'SELECT * FROM users WHERE active = ? AND role = ?',
    [true, 'admin']
)->fetchAll();

// Execute
$db->execute('UPDATE users SET active = 0 WHERE id > ?', [100]);
```

## Database Manager

```php
use ON\DB\DatabaseManager;

$manager = $app->container->get(DatabaseManager::class);

// Get default database
$db = $manager->getDatabase();

// Get named database
$usersDb = $manager->getDatabase('users');

// Get underlying connection (Cycle DatabaseManager or PDO)
$connection = $manager->getDatabaseConnection();
```

### Long-running workers

Overnight scopes managed database instances per outer HTTP dispatch, including
successive requests in the same coroutine and sequential requests outside a
coroutine. `DatabaseManager` creates each named instance on first lookup and
caches it in `ON\DB\DatabaseStoreInterface`. `DatabaseScopeMiddleware` runs each
outer dispatch through `DatabaseStoreInterface::scoped()`, which isolates the
dispatch from any pre-existing startup instances, lets nested dispatches and
forwards in the same execution context reuse the active scope, and closes only
the instances opened during that dispatch in `finally`. Outside HTTP (such as
queue workers or loops), call `$manager->close()` to release the current scope
explicitly.

Both built-in databases implement `ClosableDatabaseInterface`:

- `CycleDatabase::close()` clears the ORM identity map and disconnects the
  connected DBAL drivers.
- `PdoDatabase::close()` drops the wrapper's references to the PDO handle and,
  for dedicated (non-persistent) connections, rolls back any uncommitted
  transaction left open on the underlying PDO handle (including when wrapped by
  a custom `wrapper_class`). Persistent PDO handles share underlying
  connections across handles in the same PHP process and are therefore not
  rolled back on close; avoid `persistent => true` when isolating concurrent
  Swoole coroutines.

Custom `DatabaseInterface` implementations remain backward-compatible without
implementing `ClosableDatabaseInterface`; their references are dropped when the
scope closes, and they can opt into deterministic teardown by implementing
`ClosableDatabaseInterface`.

The default `ON\Swoole\SwooleDatabaseStore` keeps one `ON\DB\DatabaseStore` per
active Swoole coroutine and closes it via `Coroutine::defer()` when the
coroutine exits. Outside a coroutine, it uses a single fallback store.
Container-managed `DatabaseManager` instances share the container's
`DatabaseStoreInterface`; for another runtime, override
`ON\DB\DatabaseStoreInterface` via container services, factories, or aliases
(single-request-at-a-time workers can bind `ON\DB\DatabaseStore` directly). A
database factory must return a fresh instance for each lookup after a scope
closes.

Container-managed ON Data `DataRuntime` resolves the active `DatabaseInterface` lazily per query via `ON\DataIntegration\Database\DatabaseManagerConnection`, so singleton services built around `DataRuntime` automatically follow per-request `DatabaseScopeMiddleware` scopes. Any custom service that caches raw PDO handles, Cycle ORM instances, or GraphQL resolvers built directly against a connection still requires resolving through `DatabaseManager`.

The regression tests use simulated coroutine IDs and an alternative runtime
store with real SQLite connections and Cycle heaps. They cover overlapping
dispatches, forwarding, nested dispatches and redispatched requests, startup
instance preservation, exception cleanup, dedicated and persistent PDO teardown,
custom `wrapper_class` rollback, driver disconnect, custom closable and
non-closable databases, factory-bound stores, and successive requests in a
reused context. Native Swoole scheduling and driver hooks require verification
under Swoole.

## Best Practices

1. **Use repositories** - Encapsulate data access logic
2. **Define entities clearly** - Register collections on `ON\Data\Definition\Definitions` via `DataDefinitionConfigureEvent`
3. **Run migrations** - Never modify schema directly in production
4. **Use transactions** - Wrap multi-table operations
5. **Index wisely** - Add indexes for frequent queries
6. **Avoid N+1** - Use eager loading for relations
