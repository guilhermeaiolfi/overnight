# ON\Data Definition Architecture

Overnight uses **`ON\Data\Definition\Registry`** as the sole entity-definition registry. Legacy `ON\ORM\Definition` has been removed. Cycle ORM schema, RestApi, GraphQL, and Mapper all read collection/field/relation metadata from ON\Data.

## Sole registry

| Concern | Location |
|---------|----------|
| Definition API | `guilhermeaiolfi/overnight-data` → `ON\Data\Definition\Definitions` (authoring), `ON\Data\Definition\Registry` (sealed runtime) |
| Framework wiring | `ON\DataIntegration\DataExtension` |
| Container bindings | `Registry::class` → `DefinitionRegistryProvider`, `ServiceResolverInterface::class` → `ContainerServiceResolver`, `ON\Data\DataRuntimeProvider::class` → `DataRuntimeProviderFactory` |
| Cycle schema compile | `ON\DB\Cycle\Schema\CycleRegistryGenerator` |

There is no parallel ORM definition registry and no adapter layer between ON\Data and consumers.

## Registration

Modules and extensions register collections by listening to the init event:

```php
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Init;

final class BlogDefinitionsExtension extends AbstractExtension
{
    public function register(Init $init): void
    {
        $init->on(DataDefinitionConfigureEvent::class, function (DataDefinitionConfigureEvent $event): void {
            $event->definitions
                ->collection('post')
                ->primaryKey('id')
                ->field('id', 'int')->autoIncrement(true)->end()
                ->field('title', 'string')->validation('required|max:255')->end()
                ->end();
        });
    }
}
```

- Event class: `ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent`
- Payload: public `Definitions $definitions` (`ON\Data\Definition\Definitions`)
- Do **not** use deleted APIs: `OrmConfigureEvent`, `ON\ORM\Container\RegistryFactory`, `ON\ORM\Definition\*`, `ON\DataIntegration\Definition\Registry`, or `ON\DataIntegration\Definition\Collection`

Primary keys are declared at **collection** level: `->primaryKey('id')` or `->primaryKey('tenant_id', 'slug')`. Field-level `primaryKey(true)` is not part of the ON\Data API.

## Cold / warm definition cache

`DefinitionRegistryProvider` resolves `ON\Data\Definition\Registry` as follows:

1. **Warm (cache hit)** — if `data-definitions.php` exists and the app is **not** in debug mode, `DefinitionCache::load()` validates the versioned framework envelope (`DefinitionCache::CACHE_VERSION`, currently `2`) and canonical `Registry` envelope (`kind: 'registry'`, `version: 1`) and restores a sealed runtime registry via `Registry::fromArray()`. Stale, legacy unversioned, or malformed cache files are rejected and automatically rebuilt via the cold path.
2. **Cold boot** starts with `ON\Data\Definition\Definitions` and emits `DataDefinitionConfigureEvent`. The provider calls `$definitions->build($services)` with the container resolver and returns the sealed registry. Outside debug mode it also writes `$registry->toArray()` atomically to the cache. A lazy `ON\Data\DataRuntimeProvider` keeps offline builds and `definitions:warmup` independent of the database.

Default cache path: `{project}/var/cache/data-definitions.php` (overridable via DataExtension options `cache_file` / `cache_path`).

Because `DefinitionCache` exports `$registry->toArray()` with `var_export()`, all collection, field, and relation metadata must remain plain cacheable data (no closures or object instances). GraphQL `gql::*` overrides store stable string identifiers resolved at runtime via `ON\GraphQL\GraphQLOverrides` (see [GraphQL cacheable overrides upgrade notes](extensions/graphql-overrides-upgrade.md)).

CLI helpers:

- `definitions:warmup` — force a cold build and write the cache
- `definitions:clear` — delete the cache file
- Cache clearer name `data-definitions` (via `CacheClearersConfigureEvent`)

## Cycle schema wiring

```
DataExtension binds Registry
        ↓
DefinitionRegistryProvider (cold/warm)
        ↓
CycleDatabaseFactory / CycleRegistryGeneratorFactory
        ↓
CycleRegistryGenerator(Registry) → Cycle\Schema\Compiler
```

- Generator: `ON\DB\Cycle\Schema\CycleRegistryGenerator`
- Factory: `ON\DB\Container\CycleRegistryGeneratorFactory`
- Consumes `ON\Data\Definition\Registry` and Mapper `ConversionGateway` for field-type resolution

### Generated-field semantics

`CycleRegistryGenerator` marks a field as Cycle `GeneratedField::ON_INSERT` only when:

- the field `isAutoIncrement()`, **or**
- the resolved Cycle type is one of: `primary`, `bigprimary`, `serial`, `bigserial`, `smallserial`

It does **not** mark every primary-key field as generated. A plain `int` (or other non-serial) PK is primary but not insert-generated unless `autoIncrement(true)` is set.

### FirstOfMany

`FirstOfManyRelation` is a query-only ON\Data relation (`persistencePlanner` is `null`). `CycleRegistryGenerator` skips any relation without a persistence planner so a shared registry can keep FirstOfMany for RestApi/query loading without failing Cycle compile.

Do not approximate FirstOfMany as `hasMany` in the Cycle generator — mutate the underlying has-many / child rows instead.

## RestApi and ONData queries

RestApi list/get/aggregate flows now build ONData **`SelectQuery`** objects directly. Collection, field, and relation metadata also come from ON\Data (`Registry` / `CollectionInterface`).

Primary-key helpers for RestApi identity parsing / URL encoding:

| Class | Role |
|-------|------|
| `ON\Data\Key` | Concrete collection identity (canonical ON\Data value object) |
| `ON\RestApi\Support\PrimaryKey` | Field/column names, extract from input/row, URL encode/decode |

`PrimaryKey` is a RestApi helper over `Key`; identity criteria are just `$key->getValues()`.

## Related docs

- [ORM Entity Definition](orm-entity-definition.md) — fluent ON\Data API
- `ON\Data\Mapper` (`guilhermeaiolfi/overnight-data`) — Storage / PHP / Wire conversion (`map()->to()`, `ConversionGateway`, wired by `ON\DataIntegration\DataExtension`)
