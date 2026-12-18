# ORM Entity Definition

This document describes how to define entities (collections) in the Overnight framework using the ON\Data fluent builder. The sole registry is `ON\Data\Definition\Registry` (package `guilhermeaiolfi/overnight-data`).

## Table of Contents

1. [Registry - Entry Point](#registry---entry-point)
2. [Collection Definition](#collection-definition)
3. [Field Definition](#field-definition)
4. [Field Type Handlers and Cycle Schema](#field-type-handlers-and-cycle-schema)
5. [Relation Definition](#relation-definition)
6. [The ->end() Rule](#the---end---rule)
7. [Metadata System](#metadata-system)
8. [Complete Example](#complete-example)
9. [Converting to Other Schemas](#converting-to-other-schemas)

---

## Definitions & Registry - Entry Points

`ON\Data` separates **mutable schema authoring** (`ON\Data\Definition\Definitions`) from **sealed runtime consumption** (`ON\Data\Definition\Registry`). In a running application, resolve the sealed `Registry` from the container (`Registry::class`). It is provided by `DefinitionRegistryProvider`, which emits `DataDefinitionConfigureEvent` with a `Definitions` instance on a cold cache miss (or whenever the app is in debug mode or the cached file is stale), compiles it via `$definitions->build($services)`, and otherwise restores `data-definitions.php` via `Registry::fromArray()`.

### Event-Based Registration (Recommended)

Listen to `DataDefinitionConfigureEvent` from an extension's `register()` method:

```php
<?php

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
                ->primaryKey('id')
                ->field('id', 'int')->autoIncrement(true)->end()
                ->field('name', 'string')->end()
                ->end();
        });
    }
}
```

See [ON\Data Definition Architecture](ondata-cycle-schema-migration.md) for cold/warm cache details.

### Manual Initialization

If you are authoring definitions in a standalone script or test:

```php
use ON\Data\Definition\Definitions;

$definitions = new Definitions();
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->end();

$registry = $definitions->build();
```

### Getting a Collection

```php
// Returns ?CollectionInterface (read-only sealed runtime contract; null if not found)
$collection = $registry->getCollection('user');
```

---

## Collection Definition

A Collection represents a database table/entity:

```php
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->autoIncrement(true)->end()
    ->field('name', 'string')->end()
    ->field('email', 'string')->end()
    ->table('users')                    // custom table name (optional)
    ->extend(\ON\Data\Definition\Plugin\CyclePlugin::class)
        ->entity(EntityClass::class)
        ->end()
    ->database('default')               // database name (optional)
    ->hidden(false)                     // hide from schema generation
    ->end();
```

### Collection Properties

| Method | Description | Default |
|--------|-------------|---------|
| `name(string)` | Collection name (used as role) | Required |
| `primaryKey(string ...$fields)` | Declare primary key field name(s) | Required for most consumers |
| `table(string)` | Database table name | Same as name |
| `database(string)` | Database name | `"default"` |
| `source(?string)` | Source class | `null` |
| `hidden(bool)` | Hide from schema generation | `false` |

Cycle-specific settings belong to `CyclePlugin`, entered with `extend()` and closed with `end()`. It provides `entity()`, `mapper()`, `repository()`, and `scope()`. The schema generator reads the plugin through `getPlugin()` and preserves it across registry export and restoration. With no plugin, the generated entity uses `stdClass` and `Cycle\ORM\Mapper\StdMapper`, with no custom repository or scope. Reading schema metadata does not attach a plugin to the collection.

Composite keys:

```php
$definitions->collection('user_role')
    ->primaryKey('user_id', 'role_id')
    ->field('user_id', 'int')->end()
    ->field('role_id', 'int')->end()
    ->end();
```

Access fields, relations, and many-to-many junction metadata through getters:

```php
$collection->getFields();          // FieldMap
$collection->getField('name');     // ?FieldInterface
$collection->hasField('name');     // bool
$collection->getRelations();       // RelationMap
$collection->getRelation('posts'); // ?RelationInterface
$collection->hasRelation('posts'); // bool
```

---

## Field Definition

A Field represents a database column. Primary-key membership is declared on the **collection** via `primaryKey(...)`, not on the field.

```php
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')
        ->autoIncrement(true)
        ->end()
    ->field('name', 'string')
        ->maxLength(255)
        ->nullable(false)
        ->default('john')
        ->unique(false)
        ->indexed(false)
        ->type('varchar')
        ->comment("User's full name")
        ->hidden(false)
        ->end();
```

### Field Methods

| Method | Description |
|--------|-------------|
| `autoIncrement(bool)` | Enable auto-increment (also marks Cycle ON_INSERT generated) |
| `nullable(bool)` | Allow NULL values |
| `default(mixed)` | Set default value |
| `castDefault(bool)` | Typecast default value |
| `unique(bool)` | Add unique constraint |
| `indexed(bool)` | Add index |
| `maxLength(int)` | Set maximum length |
| `dataType(string\|StorageType\|null)` | Set explicit database data type |
| `numericPrecision(?int)` | Set numeric precision (`DECIMAL(p, s)`) |
| `numericScale(?int)` | Set numeric scale (`DECIMAL(p, s)`) |
| `decimal(int $precision, int $scale = 0)` | Shorthand to set precision and scale together |
| `unsigned(bool = true)` | Mark numeric column unsigned |
| `default(mixed\|SqlDefault)` | Set static default or SQL expression (`SqlDefault::currentTimestamp()`) |
| `comment(string)` | Set column comment |
| `hidden(bool)` | Hide from output |
| `sensible(bool)` | Mark sensitive data; `true` also hides the field from output |
| `typecast(string\|callable)` | Set typecast handler |
| `validation(string)` | Set validation rules (pipe syntax) |

`isPrimaryKey()` on a field reflects whether that field is listed in the collection's `primaryKey(...)`.

### Field Validation

Fields support validation rules using `somnambulist/validation` pipe syntax:

```php
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('name', 'string')->validation('required|max:255')->end()
    ->field('email', 'string')->validation('required|email|max:255')->end()
    ->field('age', 'int')->validation('min:0|max:150')->end()
    ->end();
```

Validation is used by the [GraphQL extension](extensions/graphql.md) to validate mutation input.

### Field Type Shorthand

The `field()` method accepts an optional type as the second argument:

```php
// These are equivalent:
->field('name', 'string')
->field('name')->type('string')
```

---

## Field Type Handlers and Cycle Schema

ORM field `->type()` serves two roles:

1. **Mapper resolution** — which `ON\Data\Mapper\FieldTypeInterface` handler converts values between Storage, PHP, and Wire representations.
2. **Cycle schema** — which physical column type `CycleRegistryGenerator` emits when compiling the ORM schema.

### Builtin string types

Most fields use Cycle-compatible string types directly:

```php
->primaryKey('id')
->field('id', 'int')->type('int')->end()
->field('name', 'string')->type('string')->maxLength(128)->end()
->field('created_at', 'datetime')->type('datetime')->end()
->field('payload', 'json')->type('json')->end()
```

`CycleRegistryGenerator` accepts known Cycle column types (`int`, `string`, `datetime`, `text`, `json`, `serial`, `primary`, etc.). Unknown types throw `FieldException` at schema compile time.

For `string` fields without an explicit length (`string(32)`), the generator applies `maxLength()` and emits `string(N)`.

### Generated on insert

A field is marked Cycle `GeneratedField::ON_INSERT` only when `autoIncrement(true)` is set, or when the Cycle type is `primary` / `bigprimary` / `serial` / `bigserial` / `smallserial`. Ordinary primary-key fields (for example `int` without auto-increment) are **not** treated as generated.

### Field type handler classes

You can set `->type()` to a class implementing `ON\Data\Mapper\FieldTypeInterface`. Built-in `ON\Data\Mapper\Field\*` handlers and custom handlers can implement `ON\Data\Mapper\StorageTypeProviderInterface` (`getStorageType()`) to declare their canonical `ON\Data\Mapper\StorageType` column type:

```php
use ON\Data\Mapper\Field\DateTimeFieldType;

$definitions->collection('event')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('starts_at', 'datetime')->type(DateTimeFieldType::class)->end()
    ->end();
// Cycle column type: datetime
```

Handler-resolved `string` still respects `maxLength()`:

```php
use ON\Data\Mapper\Field\StringFieldType;

->field('code', 'string')->type(StringFieldType::class)->maxLength(64)->end()
// Cycle column type: string(64)
```

`StorageTypeProviderInterface::getStorageType()` describes **DB encoding only** (returning canonical `StorageType` instances such as `StorageType::string()`, `StorageType::int()`, `StorageType::datetime()`). Register handlers via DataIntegration `DataMapperConfig` / `MapperManager::register()`.

### Enums and custom PHP types

For backed enums and custom PHP classes, keep the ORM `->type()` as a Cycle column type (usually `'string'` or `'int'`) and register a Mapper field type for the PHP class:

```php
// ORM definition
->field('status', 'string')->type('string')->maxLength(32)->end()

// DataMapperConfig (ConfigConfigureEvent)
->register(StatusEnumFieldType::class)
```

Do not use the enum class name as `->type()` unless it is a PHP `BackedEnum` or also a `FieldTypeInterface` handler class implementing `StorageTypeProviderInterface` (or exposing a known Cycle column name via `getNames()`) — otherwise schema compilation fails.

### Cycle schema conversion

`CycleRegistryGenerator` resolves each field type as follows:

1. If `dataType()` is explicitly set to a Cycle column string → use it directly.
2. If the type is a `DateTimeInterface` class → map to `'datetime'`.
3. If the type contains parameters (`string(32)`, `datetime(6)`) → validate the base type and pass through unchanged.
4. If the type is a known Cycle column name → use it (`string` becomes `string(maxLength)`).
5. If `ConversionGateway::resolveStorageType($field)` returns a `StorageType` (from `StorageTypeProviderInterface`, built-in handlers, or `BackedEnum`) → map it to its Cycle column type.
6. If the resolved `FieldTypeInterface` handler exposes a known Cycle column name in `getNames()` → use it (`string` becomes `string(maxLength)`).
7. Otherwise → throw `FieldException`.

See [Converting to Other Schemas](#converting-to-other-schemas) for running the generator.

---

## Relation Definition

### Key Convention (Cycle ORM)

All relations follow the Cycle ORM key convention:

- **`innerKey`** — the key column on the **source** entity (the one defining the relation)
- **`outerKey`** — the key column on the **target** entity (the related entity)

Use database column names for relation keys. Overnight may resolve field names for compatibility when a field maps to a different column, but column names are the canonical relation definition.

Think of it from the perspective of the entity you're writing the definition on:
- "inner" = my table (the source)
- "outer" = the other table (the target)

| Relation | Source | Target | innerKey (source column) | outerKey (target column) |
|----------|--------|--------|--------------------------|--------------------------|
| User hasMany posts | `user` | `post` | `id` | `user_id` |
| Post belongsTo user | `post` | `user` | `user_id` | `id` |
| User hasOne profile | `user` | `profile` | `id` | `user_id` |
| Post M2M tags | `post` | `tag` | `id` | `id` (via pivot) |

### Convenience Relation Methods

The `Collection` class provides shorthand methods for defining relations without importing relation classes:

```php
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->hasMany('posts', 'post')       // HasManyRelation
    ->hasOne('profile', 'profile')   // HasOneRelation
    ->end();

$definitions->collection('post')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->belongsTo('author', 'user')    // BelongsToRelation
    ->end();
```

Each method takes the relation name and target collection name, and returns the relation object for further configuration.

### HasMany

A user has many posts. The FK (`user_id`) lives on the **target** (post), so it's the `outerKey`:

```php
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->hasMany('posts', 'post')
        ->load('eager')           // load strategy: 'lazy' or 'eager'
        ->cascade(true)           // cascade operations
        ->innerKey('id')          // source key: user.id
        ->outerKey('user_id')     // target key: post.user_id
        ->end();
```

### HasOne

A user has one profile. The FK (`user_id`) lives on the **target** (profile), so it's the `outerKey`:

```php
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->hasOne('profile', 'profile')
        ->nullable(true)
        ->cascade(true)
        ->innerKey('id')          // source key: user.id
        ->outerKey('user_id')     // target key: profile.user_id
        ->end();
```

### BelongsTo

A post belongs to a user. The FK (`user_id`) lives on the **source** (post), so it's the `innerKey`:

```php
$definitions->collection('post')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('user_id', 'int')->end()
    ->belongsTo('author', 'user')
        ->nullable(true)
        ->innerKey('user_id')     // source key: post.user_id
        ->outerKey('id')          // target key: user.id
        ->end();
```

### ManyToMany (M2M)

A post has many tags through a pivot table. The `through()` defines the junction table with its own inner/outer keys:

```php
$definitions->collection('post')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->manyToMany('tags', 'tag')
        ->innerKey('id')              // source key: post.id
        ->outerKey('id')              // target key: tag.id
        ->through('post_tags')        // pivot table
            ->innerKey('post_id')     // pivot FK to source: post_tags.post_id
            ->outerKey('tag_id')      // pivot FK to target: post_tags.tag_id
            ->end()
        ->end();
```

### FirstOfMany

`FirstOfManyRelation` is query-only in ON\Data (`persistencePlanner` is `null`). `CycleRegistryGenerator` skips relations without a persistence planner and does not approximate FirstOfMany as `hasMany`. RestApi/query loading still uses first-of-many semantics. See [ON\Data Definition Architecture](ondata-cycle-schema-migration.md#firstofmany).

### Relation Methods

| Method | Description | Default |
|--------|-------------|---------|
| `load(string)` | Load strategy (`lazy` or `eager`) | `"lazy"` |
| `cascade(bool)` | Cascade operations | `true` |
| `nullable(bool)` | Allow nullable relation | `false` |
| `innerKey(string)` | Key column on the **source** entity (the one defining the relation) | Generated |
| `outerKey(string)` | Key column on the **target** entity (the related entity) | Generated |
| `exclusive(bool)` | Exclusive relation: remove from membership deletes the target row | `false` |
| `getCardinality()` | Returns `'single'` or `'many'` | Varies by type |
| `isJunction()` | Whether this is a M2M pivot relation | `false` |

---

## The ->end() Rule

**Critical Concept:** Methods return child objects. Use `->end()` to return to the parent.

The fluent builder follows this pattern:
- `->field()` returns `Field` object
- `->hasMany()`, `->hasOne()`, etc. return `Relation` object
- Call `->end()` to return to the parent `Collection`
- Call `Collection->end()` to return to the `Registry`

```php
// CORRECT - use ->end() to navigate back
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->end()                     // returns to Collection
    ->field('name', 'string')->end()                // returns to Collection
    ->hasMany('posts', 'post')                      // returns to Relation
        ->cascade(true)->end()                       // returns to Collection
    ->end();                                         // returns to Registry

// WRONG - missing ->end() leaves you in wrong context
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')  // stuck in Field!
```

### ->end() Return Chain

- `Field.end()` → `Collection`
- `Relation.end()` → `Collection`
- `Collection.end()` → `Registry`

---

## Metadata System

The Metadata system allows storing custom data on Collection, Field, or Relation objects. This is useful for adding framework-specific information (like GraphQL resolvers) without modifying the core definition classes.

### API

Use `metadata()` / `removeMetadata()` during authoring (`Definitions`), and `getMetadata()` / `hasMetadata()` on both authoring nodes and sealed runtime nodes (`Registry`, `CollectionInterface`, `FieldInterface`, `RelationInterface`):

```php
// Set metadata during authoring (returns $this for chaining)
$object->metadata('key', 'value');

// Get metadata (with optional default)
$value = $object->getMetadata('key');
$value = $object->getMetadata('key', 'default_value');

// Check existence (distinguishes explicit null from absent keys)
$exists = $object->hasMetadata('key');
```

### Usage with GraphQL

GraphQL override metadata stores **plain cacheable string identifiers** (never closures or objects). Register the runtime implementations via `GraphQLExtension` options (`'types'` / `'resolvers'`) or `ON\GraphQL\GraphQLOverrides` (see [GraphQL Extension](extensions/graphql.md#custom-resolvers--type-overrides) and [Upgrade Notes](extensions/graphql-overrides-upgrade.md)):

```php
// 1. Plain cacheable metadata in DataDefinitionConfigureEvent
$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('email', 'string')
        ->metadata('gql::type', 'Email!')
        ->metadata('gql::inputType', 'Email')
        ->metadata('gql::resolver', 'user.email')
        ->end()
    ->hasMany('posts', 'post')
        ->innerKey('id')->outerKey('user_id')
        ->metadata('gql::resolver', 'user.posts')
        ->end()
    ->metadata('gql::resolver::findAll', 'user.findAll')
    ->metadata('gql::resolver::findById', 'user.findById')
    ->end();

// 2. Runtime registrations in GraphQLExtension (or GraphQLOverrides)
$app->install(\ON\GraphQL\GraphQLExtension::class, [
    'types' => [
        'Email' => App\GraphQL\Type\EmailScalarType::class,
    ],
    'resolvers' => [
        'user.findAll' => App\GraphQL\Resolver\FindAllUsersResolver::class,
        'user.findById' => App\GraphQL\Resolver\FindUserByIdResolver::class,
        'user.email' => static fn (object $source, array $args, mixed $context): ?string =>
            $context->getUser()?->isAdmin() ? $source->email : null,
        'user.posts' => App\GraphQL\Resolver\UserPostsResolver::class,
    ],
]);
```

### Reserved Metadata Keys (GraphQL)

| Key | Target | Value | Description |
|-----|--------|-------|-------------|
| `gql::resolver::findAll` | Collection | String ID | Collection query resolver |
| `gql::resolver::findById` | Collection | String ID | Single item query resolver |
| `gql::resolver::create` | Collection | String ID | Create mutation resolver |
| `gql::resolver::update` | Collection | String ID | Update mutation resolver |
| `gql::resolver::delete` | Collection | String ID | Delete mutation resolver |
| `gql::resolver` | Field/Relation | String ID | Field or relation resolver |
| `gql::type` | Field | String type / ID | Override inferred output GraphQL type |
| `gql::inputType` | Field | String type / ID | Override inferred input GraphQL type (e.g. `'Upload'`, `'ID'`, `'Email'`) |

### Resolver Signature

Collection/Query/Mutation resolvers:
```php
function (array $args, mixed $context): mixed
```

Field/Relation resolvers:
```php
function (mixed $source, array $args, mixed $context): mixed
```

---

## Complete Example

Register definitions from an extension listener (or build a `Registry` manually in tests):

```php
<?php

use ON\Data\Definition\Definitions;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;

// Inside DataDefinitionConfigureEvent listener:
$definitions = $event->definitions; // or: new Definitions() in tests

$definitions->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->autoIncrement(true)->end()
    ->field('name', 'string')->maxLength(255)->validation('required|max:255')->end()
    ->field('email', 'string')->maxLength(255)->unique(true)->validation('required|email|max:255')->end()
    ->field('password', 'string')->hidden(true)->end()
    ->field('created_at', 'datetime')->end()
    ->hasMany('posts', 'post')
        ->innerKey('id')->outerKey('user_id')
        ->cascade(true)->load('lazy')->end()
    ->hasOne('profile', 'profile')
        ->innerKey('id')->outerKey('user_id')
        ->nullable(true)->cascade(true)->end()
    ->end();

$definitions->collection('post')
    ->primaryKey('id')
    ->field('id', 'int')->autoIncrement(true)->end()
    ->field('title', 'string')->maxLength(255)->validation('required|max:255')->end()
    ->field('content', 'text')->end()
    ->field('user_id', 'int')->end()
    ->field('created_at', 'datetime')->end()
    ->belongsTo('author', 'user')
        ->innerKey('user_id')->outerKey('id')->end()
    ->end();
```

---

## Converting to Other Schemas

The Registry can be converted to other schema formats (like Cycle ORM) using generators:

```php
// Schema compilation to Cycle ORM (optional — requires cycle/orm and cycle/schema-builder)
use Cycle\Schema\Compiler;
use Cycle\Schema\Registry as CycleRegistry;
use ON\DB\Cycle\Schema\CycleRegistryGenerator;

$cycleRegistry = new CycleRegistry($dbal);
$schema = (new Compiler())->compile($cycleRegistry, [
    new CycleRegistryGenerator($registry),
    // ... other generators
]);

// Native ON\Data schema sync (no Cycle required)
use ON\Data\Database\Schema\SchemaSynchronizer;

$result = (new SchemaSynchronizer())->push($registry, $connection);

// Convert to GraphQL Schema
use ON\GraphQL\GraphQLRegistryGenerator;
use ON\GraphQL\Resolver\SqlResolver;

$resolver = new SqlResolver($registry, $database);
$graphqlGenerator = new GraphQLRegistryGenerator($registry, $resolver);
$graphqlSchema = $graphqlGenerator->generate();
```

### Adding New Generators

To create a new generator (e.g., for REST, JSON:API), follow this pattern:

```php
use ON\Data\Definition\Registry;
use ON\Data\Definition\Collection\Collection;

class MySchemaGenerator
{
    public function __construct(
        protected Registry $registry
    ) {
    }

    public function generate(): mixed
    {
        $schema = [];

        foreach ($this->registry->getCollections() as $collection) {
            $schema[$collection->getName()] = $this->convertCollection($collection);
        }

        return $schema;
    }

    protected function convertCollection(Collection $collection): array
    {
        return [
            'name' => $collection->getName(),
            'table' => $collection->getTable(),
            'fields' => $this->convertFields($collection),
            'relations' => $this->convertRelations($collection),
            'metadata' => $collection->allMetadata(),
        ];
    }
}
```

---

## See Also

- [ON\Data Definition Architecture](ondata-cycle-schema-migration.md)
- [GraphQL Extension Documentation](extensions/graphql.md)
- [Testing Guide](./testing.md)
- [Cycle ORM Documentation](https://cycle-orm.dev/)
- [GraphQL PHP Library](https://webonyx.github.io/graphql-php/)
