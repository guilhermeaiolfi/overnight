# GraphQL Extension

The GraphQL extension provides GraphQL API support for the Overnight framework. It automatically generates a full GraphQL schema — types, queries, and mutations — from your ORM entity definitions. No boilerplate resolvers needed.

## Table of Contents

1. [Installation](#installation)
2. [Quick Start](#quick-start)
3. [Resolver Architecture](#resolver-architecture)
4. [Policies, Behaviors & Permission Operations](#policies-behaviors--permission-operations)
5. [Queries](#queries)
6. [Mutations](#mutations)
7. [File Uploads](#file-uploads)
8. [Lifecycle Events](#lifecycle-events)
9. [Enum Fields](#enum-fields)
10. [Validation](#validation)
11. [Error Handling](#error-handling)
12. [Schema Caching](#schema-caching)
13. [Custom Resolvers](#custom-resolvers)
14. [Configuration](#configuration)
15. [API Reference](#api-reference)

---

## Installation

`webonyx/graphql-php` is already included in Overnight's `composer.json` dependencies.

Install the extension in your application:

```php
// config/extensions.php

use ON\GraphQL\GraphQLExtension;

$app->install(GraphQLExtension::class);

// Or with options
$app->install(GraphQLExtension::class, [
    'path' => '/graphql',
    'enabled' => true,
]);
```

---

## Quick Start

### Step 1: Define Your Entities

```php
// config/orm.php

use ON\Data\Definition\Registry;

$registry = new Registry();

$registry->collection("user")
    ->primaryKey('id')
    ->field("id", "int")->end()
    ->field("name", "string")->end()
    ->field("email", "string")->validation('required|email|max:255')->end()
    ->hasMany("posts", "post")
        ->end()
    ->end();

$registry->collection("post")
    ->primaryKey('id')
    ->field("id", "int")->end()
    ->field("title", "string")->validation('required|max:255')->end()
    ->field("content", "text")->end()
    ->field("user_id", "int")->end()
    ->belongsTo("author", "user")
        ->innerKey('user_id')->outerKey('id')->end()
        ->end()
    ->end();
```

### Step 2: Register Policies & Build the Schema

Collections are **default-deny** in GraphQL. Register a collection policy (see [Collection Policies and Behaviors](../collection-policies.md)) and let `GraphQLExtension` wire `SqlResolver` onto `DataRuntime`, `PolicyGate`, `PolicyResolver`, `BehaviorResolver`, `QueryScopePlanner`, and `ExecutedWriteValidator`:

```php
use ON\Auth\AllowAllPolicy;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\Init\Attribute\On;

#[On]
public function configure(DataDefinitionConfigureEvent $event): void
{
    $event->hooks->collection('user')->policy(AllowAllPolicy::class);
    $event->hooks->collection('post')->policy(AllowAllPolicy::class);
}
```

### Step 3: Query Your API

All non-hidden collections automatically get queries and mutations.

```graphql
# List users with pagination
{
  user(limit: 10, offset: 0) {
    items {
      id
      name
      email
      posts {
        id
        title
      }
    }
    totalCount
  }
}

# Get a single user by ID
{
  user_by_id(id: "1") {
    id
    name
  }
}
```

---

## Resolver Architecture

The generator accepts an optional `GraphQLResolverInterface` that handles all data operations. You don't need to write per-collection resolvers — the built-in resolvers handle everything.

### Constructor

```php
new GraphQLRegistryGenerator(
    Registry $ormRegistry,
    ?GraphQLResolverInterface $resolver = null,
    ?PolicyGate $authorization = null,
    ?PolicyResolver $policies = null,
    ?BehaviorResolver $behaviors = null,
    array $permissionOperations = [],
);
```

### Built-in Resolver

| Resolver | Backend | Use Case |
|----------|---------|----------|
| `SqlResolver` | `ON\Data\DataRuntime` + `Session` | Default policy-enforcing, behavior-aware SQL query & mutation resolution |

### SqlResolver

Executes queries and single-session graph writes through `ON\DataIntegration`'s shared `CollectionReader`, `CollectionWriter`, `AuthorizedSelection`, and `WriteGraph` over `ON\Data\DataRuntime`, enforcing `PolicyGate`, `PolicyResolver` (`readableFields`/`writableFields`), `QueryScopePlanner` (`policy.*` and behavior `scope.*` predicates), `BehaviorResolver` / `FlushHooks`, `ExecutedWriteValidator` (`beforeCommit`), and native batched `SelectQuery` relation loading (`GenericDataLoader` remains available on `GraphQLContext` for custom resolvers).

### Custom Resolver

Implement `GraphQLResolverInterface` for full control:

```php
use GraphQL\Type\Definition\ResolveInfo;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\GraphQL\Resolver\GraphQLResolverInterface;
use UnitEnum;

class MyResolver implements GraphQLResolverInterface
{
    public function resolveCollection(CollectionInterface $collection, array $args = [], mixed $context = null, ?ResolveInfo $info = null): array;
    public function resolveById(CollectionInterface $collection, string $id, mixed $context = null, ?ResolveInfo $info = null): ?object;
    public function resolveCreate(CollectionInterface $collection, array $input, mixed $context = null, ?ResolveInfo $info = null): ?object;
    public function resolveUpdate(CollectionInterface $collection, string $id, array $input, mixed $context = null, ?ResolveInfo $info = null): ?object;
    public function resolveDelete(CollectionInterface $collection, string $id, mixed $context = null, ?ResolveInfo $info = null): ?object;
    public function resolvePerform(CollectionInterface $collection, UnitEnum $permission, array $args = [], mixed $context = null, ?ResolveInfo $info = null): mixed;
    public function resolveRelation(mixed $source, RelationInterface $relation, mixed $context = null, ?ResolveInfo $info = null): mixed;
    public function clearCache(): void;
}
```

---

## Policies, Behaviors & Permission Operations

GraphQL uses the shared `ON\Auth\PolicyGate` and `ON\DataIntegration\Behavior` pipeline documented in [Collection Policies and Behaviors](../collection-policies.md):

- Collections without a policy fail closed (`UNAUTHENTICATED` for guests, `FORBIDDEN` for authenticated users).
- `GraphQLMiddleware` resolves the current identity from `AuthenticationServiceInterface` into an operation-local `GraphQLContext`.
- `readableFields()` and `writableFields()` are enforced across selections (including `@skip`/`@include` directives, fragments, and aliases), filter arguments, `sort` fields, and mutation inputs.
- All registered behaviors (`Timestamps`, `Blameable`, `TenantScoped`, `SoftDeletes`, `Slug`, `Auditable`, `RevisionAddon`, and custom behaviors) run automatically.
- Expose behavior-owned permissions via `permissionOperations` (or `$generator->addPermissionOperation()`):

```php
use ON\DataIntegration\Behavior\SoftDeletePermission;
use ON\GraphQL\GraphQLExtension;

$app->install(GraphQLExtension::class, [
    'permissionOperations' => [
        'trashed' => SoftDeletePermission::ViewTrashed,
        'restore' => SoftDeletePermission::Restore,
        'force_delete' => SoftDeletePermission::ForceDelete,
    ],
]);
```

---

## Queries

### List Queries (Connection Types)

List queries return a connection type with `items` and `totalCount`:

```graphql
{
  post(limit: 20, offset: 0, sort: "title", order: "ASC") {
    items {
      id
      title
      content
    }
    totalCount
  }
}
```

Response:

```json
{
  "data": {
    "post": {
      "items": [
        { "id": "1", "title": "Hello World", "content": "..." }
      ],
      "totalCount": 42
    }
  }
}
```

### Pagination

All list queries accept `limit` and `offset` arguments:

| Argument | Type | Description |
|----------|------|-------------|
| `limit` | `Int` | Maximum number of items to return |
| `offset` | `Int` | Number of items to skip |

### Sorting

| Argument | Type | Description |
|----------|------|-------------|
| `sort` | `String` | Field name to sort by |
| `order` | `String` | `ASC` or `DESC` (default: `ASC`) |

The sort field must exist on the collection. If the field doesn't exist, the sort is silently ignored.

### Filtering

Filterable fields are exposed as query arguments. Pass a value to filter by exact match:

```graphql
{
  user(name: "Alice") {
    items { id name }
    totalCount
  }
}
```

### LIKE Filtering

String filter values containing `%` automatically use `LIKE` instead of `=`:

```graphql
{
  user(name: "%ali%") {
    items { id name }
    totalCount
  }
}
```

### Find By ID

Each collection gets a `<name>_by_id` query:

```graphql
{
  user_by_id(id: "1") {
    id
    name
    email
  }
}
```

---

## Mutations

All non-hidden collections automatically get `create`, `update`, and `delete` mutations. No custom resolvers needed.

### Create

Create mutations use a `FooInput` input type (with nullable fields so behavior-populated fields, defaults, field generators, and `CollectionValidator` rules run cleanly):

```graphql
mutation {
  create_user(input: { name: "Alice", email: "alice@example.com" }) {
    id
    name
    email
  }
}
```

### Update

Update mutations use a `FooUpdateInput` input type where all fields are nullable (you only send what changed):

```graphql
mutation {
  update_user(id: "1", input: { name: "Alice Updated" }) {
    id
    name
  }
}
```

### Delete

```graphql
mutation {
  delete_user(id: "1") {
    id
    name
  }
}
```

Returns an authorized snapshot of the deleted record, or `null` if not found, out of scope, or the caller lacks `Action::Get` permission.

### Nested Mutations

Create and update mutations accept nested relation creates (`HasOne`, `HasMany`, `BelongsTo`, and `M2M`) staged in a single `ON\Data\ORM\Session` flush. Derived relations (`FirstOfMany`) stay read-only, occupied `HasOne` replacements on updates are rejected, and conflicting scalar `BelongsTo` FKs + nested relation objects are rejected:

```graphql
mutation {
  create_user(input: {
    name: "Alice",
    email: "alice@example.com",
    posts: [
      { title: "First Post", content: "Hello!" },
      { title: "Second Post", content: "World!" }
    ]
  }) {
    id
    name
    posts {
      id
      title
    }
  }
}
```

Nested input types (`FooNestedInput`) have all scalar fields nullable since relation keys and behavior-managed fields resolve during flush.

### Input Types Summary

| Type | Used By | Field Nullability |
|------|---------|-------------------|
| `FooInput` | `create_foo` | All fields nullable (validated by `ExecutedWriteValidator`) |
| `FooUpdateInput` | `update_foo` | All fields nullable |
| `FooNestedInput` | Nested creates | All scalar fields nullable |

---

## File Uploads

The GraphQL extension supports file uploads via the [GraphQL multipart request specification](https://github.com/jaydenseric/graphql-multipart-request-spec).

### Defining File Fields

Use the `file`, `image`, or `upload` type on a field. These map to the custom `Upload` scalar:

```php
$registry->collection('document')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('name', 'string')->end()
    ->field('attachment', 'file')->end()
    ->end();

$registry->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('name', 'string')->end()
    ->field('avatar', 'image')->end()
    ->end();
```

### Client Request

File uploads use `multipart/form-data` with three parts:

- `operations` — the GraphQL query/mutation as JSON, with `null` placeholders for file variables
- `map` — maps file keys to their variable paths
- File parts — the actual binary files

```
POST /graphql
Content-Type: multipart/form-data

operations: {
  "query": "mutation($file: Upload!) { create_document(input: { name: \"Report\", attachment: $file }) { id name } }",
  "variables": { "file": null }
}
map: { "0": ["variables.file"] }
0: (binary file data)
```

### JavaScript Example

```javascript
const formData = new FormData();

formData.append('operations', JSON.stringify({
  query: `mutation($file: Upload!) {
    create_document(input: { name: "Report", attachment: $file }) {
      id
      name
    }
  }`,
  variables: { file: null }
}));

formData.append('map', JSON.stringify({ '0': ['variables.file'] }));
formData.append('0', fileInput.files[0]);

fetch('/graphql', { method: 'POST', body: formData });
```

### Multiple Files

```
operations: {
  "query": "mutation($avatar: Upload!, $cover: Upload!) { ... }",
  "variables": { "avatar": null, "cover": null }
}
map: { "0": ["variables.avatar"], "1": ["variables.cover"] }
0: (avatar file)
1: (cover file)
```

### Handling Uploads with `FileUpload` & Input/Output Split

`UploadType` and multipart request parsing deliver PSR-7 `UploadedFileInterface` values directly through `ON\DataIntegration\Behavior\FileUpload` (all three modes: direct key, metadata columns, and `targetCollection` / `FilesCollection`) as well as custom `gql::resolver::*` handlers:

- **Input types (`*Input`, `*UpdateInput`, `*NestedInput`):** Fields marked with `->metadata('upload', true)` (set automatically by `FileUpload::define()`), `->metadata('gql::inputType', 'Upload')` (or a GraphQL `Type` instance), or legacy types `'file'`, `'image'`, `'upload'` expose the `Upload` input scalar (nullable on inputs so `null` can clear an upload and omitted fields stay optional on updates).
- **Output types and Query filters:** Never expose `Upload`. They use the field's underlying scalar type (`String`, `Int`, `ID`, etc.) or `mapStorageTypeToGraphQL($field->getDataType())` for legacy `'file'|'image'|'upload'` fields. Mode 3 collections can additionally select the `belongsTo` file relation (`cover { id filename_disk filename_download type filesize }`).

```php
use ON\DataIntegration\Behavior\FilesCollection;
use ON\DataIntegration\Behavior\FileUpload;

FilesCollection::define($registry, $hooks, policy: AllowAllPolicy::class);

$registry->collection('article')
    ->primaryKey('id')
    ->field('id', 'int')->autoIncrement(true)->end()
    ->field('title', 'string')->validation('required')->end()
    ->field('cover_id', 'int')->nullable(true)->end()
    ->belongsTo('cover', 'files')->innerKey('cover_id')->outerKey('id')->end();

$hooks->collection('article')
    ->policy(AllowAllPolicy::class)
    ->use(FileUpload::class, ['field' => 'cover_id', 'targetCollection' => 'files']);
```

```graphql
mutation CreateArticle($title: String!, $cover: Upload) {
  create_article(input: { title: $title, cover_id: $cover }) {
    id
    cover_id
    cover {
      id
      filename_disk
      filename_download
      type
      filesize
    }
  }
}
```

### Upload Scalar

The `Upload` scalar is strictly input-only — it cannot be serialized in query responses or used in query literals (use GraphQL variables with multipart requests). Unhandled `UploadedFileInterface` values (when no `FileUpload` behavior handles the field) are translated to a `VALIDATION_ERROR` GraphQL user error.

---

## Lifecycle Events

For domain mutation hooks (timestamps, auditing, slugs, revisions, custom workflows), register collection `Behavior` handlers via `DataDefinitionConfigureEvent::$hooks` (see [Collection Policies and Behaviors](../collection-policies.md)).

### Available Events

| Event Name | Class | When |
|------------|-------|------|
| `graphql.query.complete` | `QueryComplete` | After every query/batch HTTP execution (clears fallback caches) |

See [Events Extension](events.md) for how to register listeners and use `EventSubscriberInterface`.

---

## Enum Fields

Fields with a fixed set of allowed values can use the `enum` metadata to auto-generate a GraphQL `EnumType`:

```php
$registry->collection('post')
    ->field('status', 'string')
        ->metadata('enum', ['draft', 'published', 'archived'])
        ->end()
    ->end();
```

This generates a `StatusEnum` type in the schema:

```graphql
enum StatusEnum {
  DRAFT
  PUBLISHED
  ARCHIVED
}
```

Enum values are uppercased with spaces/hyphens converted to underscores. The underlying values remain as defined (`'draft'`, `'published'`, etc.).

Enum fields work in both queries (filtering) and mutations (input validation by GraphQL itself):

```graphql
# Query with enum filter
{ post(status: PUBLISHED) { items { id title status } totalCount } }

# Create with enum value
mutation { create_post(input: { title: "New Post", status: DRAFT }) { id status } }
```

---

## Validation

Fields can have validation rules using `somnambulist/validation` pipe syntax:

```php
$registry->collection("user")
    ->field("name", "string")->validation('required|max:255')->end()
    ->field("email", "string")->validation('required|email|max:255')->end()
    ->field("age", "int")->validation('min:0|max:150')->end()
    ->end();
```

Validation runs on create and update mutations. All errors are returned at once in the response extensions:

```json
{
  "errors": [
    {
      "message": "The Email is not valid email",
      "extensions": {
        "code": "VALIDATION_ERROR",
        "field": "email",
        "validationErrors": {
          "email": ["The Email is not valid email"],
          "name": ["The Name is required"]
        }
      }
    }
  ]
}
```

### Available Validation Rules

Uses `somnambulist/validation` — common rules include:

| Rule | Example |
|------|---------|
| `required` | Field must be present and non-empty |
| `email` | Must be a valid email |
| `max:N` | Maximum length (string) or value (number) |
| `min:N` | Minimum length or value |
| `numeric` | Must be numeric |
| `url` | Must be a valid URL |
| `alpha` | Alphabetic characters only |
| `alpha_num` | Alphanumeric characters only |

---

## Error Handling

The extension uses `GraphQLUserError` for structured, client-safe errors with extensions.

### Error Structure

```json
{
  "errors": [
    {
      "message": "A record with this email already exists.",
      "extensions": {
        "code": "DUPLICATE",
        "field": "email"
      }
    }
  ]
}
```

### Error Codes

| Code | Meaning |
|------|---------|
| `UNAUTHENTICATED` | Guest caller denied by collection policy |
| `FORBIDDEN` | Authenticated caller denied by collection policy or behavior guard |
| `INVALID_INPUT` | Unsupported nested relation, occupied `HasOne` update, or conflicting input |
| `INVALID_OPERATION` | Unsupported traversal (e.g., self-referencing M2M from a custom-permission root) |
| `VALIDATION_ERROR` | Input or `beforeCommit` `ExecutedWriteValidator` validation failed (includes `validationErrors` map) |
| `DUPLICATE` | Unique constraint violation |
| `REQUIRED_FIELD` | NOT NULL constraint violation |
| `FOREIGN_KEY_VIOLATION` | Referenced record does not exist |
| `DATABASE_ERROR` | General database error |
| `INTERNAL_ERROR` | Unexpected server error |

Database errors from PDO exceptions are automatically detected and converted to the appropriate error code.

### GraphQLUserError

```php
use ON\GraphQL\Error\GraphQLUserError;

// Simple error
throw new GraphQLUserError('Something went wrong', 'CUSTOM_CODE', 'fieldName');

// Validation error with all field errors
throw GraphQLUserError::validationFailed([
    'email' => ['The Email is not valid email'],
    'name' => ['The Name is required'],
]);
```

---

## Schema Caching

Use `CachedGraphQLRegistryGenerator` to memoize the generated schema. It detects registry changes via a hash of collection names, fields, and relations:

```php
use ON\GraphQL\CachedGraphQLRegistryGenerator;

$generator = new CachedGraphQLRegistryGenerator($registry, $resolver);

// First call generates the schema
$schema = $generator->generate();

// Subsequent calls return the cached schema (if registry hasn't changed)
$schema = $generator->generate();

// Force regeneration
$generator->invalidate();

// Check cache status
$generator->isCached(); // true/false
```

The cache is invalidated automatically when the registry hash changes (e.g., collections added/removed, fields changed).

---

## Custom Resolvers

While the built-in resolvers handle most cases, you can override individual collection resolvers via metadata:

### Collection-Level Overrides

```php
$registry->collection("user")
    ->metadata('gql::resolver::findAll', function($args, $container) {
        // Custom list logic
        $repo = $container->get(UserRepository::class);
        return [
            'items' => $repo->search($args),
            'totalCount' => $repo->count($args),
        ];
    })
    ->metadata('gql::resolver::findById', function($args, $container) {
        return $container->get(UserRepository::class)->find($args['id']);
    })
    ->end();
```

For a custom create resolver, GraphQL applies the configured policy to the parent and each requested child before invoking application code. If the resolver changes a relationship or writes additional records, it must authorize and validate the final values before saving them. The built-in SQL and Cycle resolvers check each child after assigning its parent key, within the write transaction.

### Field-Level Overrides

```php
$registry->collection("user")
    ->field("email", "string")
        ->metadata('gql::resolver', function($source, $args, $container) {
            // Only show email to admins
            $currentUser = $container->get('current_user');
            return $currentUser->isAdmin() ? $source->email : null;
        })
        ->end()
    ->end();
```

### Relation-Level Overrides

```php
$registry->collection("user")
    ->hasMany("posts", "post")
        ->metadata('gql::resolver', function($user, $args, $container) {
            // Custom relation loading
            return $container->get(PostRepository::class)
                ->findByUser($user->id);
        })
        ->end()
    ->end();
```

### Field Type Overrides

Override the inferred GraphQL type:

```php
$registry->collection("user")
    ->field("email", "string")
        ->metadata('gql::type', 'String!')
        ->end()
    ->end();
```

### Metadata Keys Reference

| Key | Target | Description |
|-----|--------|-------------|
| `gql::resolver::findAll` | Collection | Override list query resolver |
| `gql::resolver::findById` | Collection | Override find-by-ID resolver |
| `gql::resolver::create` | Collection | Override create mutation resolver |
| `gql::resolver::update` | Collection | Override update mutation resolver |
| `gql::resolver::delete` | Collection | Override delete mutation resolver |
| `gql::resolver` | Field/Relation | Override field or relation resolver |
| `gql::type` | Field | Override inferred GraphQL type |
| `enum` | Field | Array of allowed values — generates EnumType |

---

## Configuration

### Extension Options

```php
$app->install(\ON\GraphQL\GraphQLExtension::class, [
    'path' => '/graphql',             // GraphQL endpoint path (default: '/graphql')
    'enabled' => true,                // Enable/disable extension
    'permissionOperations' => [],     // Map of prefix => behavior permission UnitEnum
    'validationMessages' => [],       // Custom validation messages
    'validationLang' => 'en',         // Validation language
]);
```

### Middleware

The `GraphQLMiddleware` handles both GET and POST requests:

- `GET` requests: `?query=...&variables=...&operationName=...`
- `POST` requests: `{"query": "...", "variables": {...}, "operationName": "..."}`

Responses are returned as `JsonResponse`. In debug mode, error messages include debug info and stack traces.

```php
use ON\GraphQL\Middleware\GraphQLMiddleware;

$middleware = new GraphQLMiddleware($schema, debug: true);
```

---

## API Reference

### GraphQLRegistryGenerator

```php
use ON\GraphQL\GraphQLRegistryGenerator;

$generator = new GraphQLRegistryGenerator($registry, $resolver);
$schema = $generator->generate();
```

### CachedGraphQLRegistryGenerator

```php
use ON\GraphQL\CachedGraphQLRegistryGenerator;

$generator = new CachedGraphQLRegistryGenerator($registry, $resolver);
$schema = $generator->generate();
$generator->invalidate();
$generator->isCached();
```

### GraphQLResolverInterface

```php
interface GraphQLResolverInterface
{
    public function resolveCollection(CollectionInterface $collection, array $args = [], mixed $context = null, ?ResolveInfo $info = null): array;
    public function resolveById(CollectionInterface $collection, string $id, mixed $context = null, ?ResolveInfo $info = null): ?object;
    public function resolveCreate(CollectionInterface $collection, array $input, mixed $context = null, ?ResolveInfo $info = null): ?object;
    public function resolveUpdate(CollectionInterface $collection, string $id, array $input, mixed $context = null, ?ResolveInfo $info = null): ?object;
    public function resolveDelete(CollectionInterface $collection, string $id, mixed $context = null, ?ResolveInfo $info = null): ?object;
    public function resolvePerform(CollectionInterface $collection, UnitEnum $permission, array $args = [], mixed $context = null, ?ResolveInfo $info = null): mixed;
    public function resolveRelation(mixed $source, RelationInterface $relation, mixed $context = null, ?ResolveInfo $info = null): mixed;
    public function clearCache(): void;
}
```

---

## See Also

- [ORM Entity Definition](../orm-entity-definition.md) - How to define entities
- [DataLoader](graphql-dataloader.md) - Solving the N+1 problem
- [GraphQL PHP Library](https://webonyx.github.io/graphql-php/) - Reference documentation
- [GraphQL Specification](https://graphql.org/) - Official GraphQL spec
