# Generic DataLoader

A generic, reusable DataLoader for batching and caching to solve the N+1 problem in GraphQL resolvers.

## Overview

The `GenericDataLoader` handles only **batching** and **caching** - it does not know how to load data from the database. Your resolver provides the loading function, and the DataLoader ensures efficient batch loading.

### Constructor

```php
new GenericDataLoader(
    Registry $registry,
    int $maxCacheSize = 10000  // LRU eviction when exceeded
);
```

The `$maxCacheSize` parameter controls the maximum number of cached entries. When the cache exceeds this limit, the oldest 10% of entries are evicted (LRU strategy).

### Why Use It?

Without DataLoader (N+1 problem):

```
Query: { users { posts { id } } }

SQL: SELECT * FROM users                        -- 1 query
SQL: SELECT * FROM posts WHERE user_id = 1       -- N queries (one per user)
SQL: SELECT * FROM posts WHERE user_id = 2
SQL: SELECT * FROM posts WHERE user_id = 3
...
```

With DataLoader:

```
Query: { users { posts { id } }

SQL: SELECT * FROM users                    -- 1 query
SQL: SELECT * FROM posts WHERE user_id IN (1, 2, 3, ...)  -- 1 batch query
```

---

## Setup

### Register in Container

```php
// config/container.php

use ON\GraphQL\DataLoader\GenericDataLoader;

$container->define(GenericDataLoader::class, function($c) {
    return new GenericDataLoader(
        $c->get(\ON\Data\Definition\Registry::class),
        maxCacheSize: 10000  // default, LRU eviction when exceeded
    );
});
```

### Clear After Each Request

```php
// In your GraphQL middleware or request handler

$loader = $container->get(GenericDataLoader::class);
$loader->clear();
```

---

## API Reference

### Methods

| Method | Description |
|--------|------------|
| `load($entity, $keys, $loaderFn)` | Load single entity; cached or batched |
| `loadMany($entity, $keys, $loaderFn)` | Load multiple entities batched |
| `results($entity)` | Get all cached results for entity |
| `has($entity, $key)` | Check if key is cached (uses `array_key_exists`, handles `null` values) |
| `get($entity, $key)` | Get cached value |
| `set($entity, $key, $value)` | Set cache value manually |
| `clear()` | Clear entire cache |
| `clearEntity($entity)` | Clear cache for specific entity |
| `getPendingKeys($entity)` | Get pending keys for entity |

---

## Usage Examples

Register plain string resolver identifiers in definition metadata (`gql::resolver` / `gql::resolver::*`) and bind the runtime resolver callables or invokable services via `GraphQLExtension` `'resolvers'` (or `ON\GraphQL\GraphQLOverrides`).

Keep registrations outside the definition listener so they also run on a cache hit. The examples assume application repositories that enforce the caller's permissions. Each batch function must return one result per key in the same order, including a null or an empty list for any missing match.

### 1. Simple Collection Query

```php
// Definition metadata (cacheable)
$registry->collection('user')
    ->metadata('gql::resolver::findAll', 'user.findAll')
    ->end();

// Runtime resolver registration (e.g. GraphQLExtension 'resolvers' or GraphQLOverrides)
$overrides->registerResolver('user.findAll', function (array $args) use ($userRepository) {
    $items = $userRepository->findAll($args['filter'] ?? []);

    return ['items' => $items, 'totalCount' => count($items)];
});
```

### 2. Find By ID

```php
$registry->collection('user')
    ->metadata('gql::resolver::findById', 'user.findById')
    ->end();

$overrides->registerResolver('user.findById', function (array $args, \ON\GraphQL\GraphQLContext $context) use ($registry, $userRepository) {
    $loader = $context->getDataLoader($registry);

    return $loader->load('user', ['id' => $args['id']], static function (array $keys) use ($userRepository) {
        $ids = array_column($keys, 'id');

        return $userRepository->findByIds($ids);
    });
});
```

### 3. HasMany Relation

```php
$registry->collection('user')
    ->hasMany('posts', 'post')
        ->innerKey('id')->outerKey('user_id')
        ->metadata('gql::resolver', 'user.posts')
        ->end()
    ->end();

$overrides->registerResolver('user.posts', function (object $user, array $args, \ON\GraphQL\GraphQLContext $context) use ($registry, $postRepository) {
    $loader = $context->getDataLoader($registry);

    return $loader->load('post', ['user_id' => $user->id], static function (array $keys) use ($postRepository) {
        $userIds = array_column($keys, 'user_id');

        return $postRepository->findByUserIds($userIds);
    });
});
```

### 4. BelongsTo Relation

```php
$registry->collection('post')
    ->belongsTo('author', 'user')
        ->innerKey('user_id')->outerKey('id')
        ->metadata('gql::resolver', 'post.author')
        ->end()
    ->end();

$overrides->registerResolver('post.author', function (object $post, array $args, \ON\GraphQL\GraphQLContext $context) use ($registry, $userRepository) {
    $loader = $context->getDataLoader($registry);

    return $loader->load('user', ['id' => $post->user_id], static function (array $keys) use ($userRepository) {
        $ids = array_column($keys, 'id');

        return $userRepository->findByIds($ids);
    });
});
```

### 5. Composite Key Relation (Junction Table)

```php
$registry->collection('user')
    ->hasMany('user_roles', 'user_role')
        ->innerKey('id')->outerKey('user_id')
        ->metadata('gql::resolver', 'user.user_roles')
        ->end()
    ->end();

$overrides->registerResolver('user.user_roles', function (object $user, array $args, \ON\GraphQL\GraphQLContext $context) use ($registry, $userRoleRepository) {
    $loader = $context->getDataLoader($registry);

    // Composite key: user_id + role_id
    return $loader->load('user_role', ['user_id' => $user->id], static function (array $keys) use ($userRoleRepository) {
        $userIds = array_column($keys, 'user_id');

        return $userRoleRepository->findByUserIds($userIds);
    });
});
```

### 6. Batch With Pre-loading

For maximum efficiency, pre-load relations when fetching the collection:

```php
$registry->collection('post')
    ->metadata('gql::resolver::findAll', 'post.findAll')
    ->belongsTo('author', 'user')
        ->innerKey('user_id')->outerKey('id')
        ->metadata('gql::resolver', 'post.author.cached')
        ->end()
    ->end();

$overrides->registerResolver('post.findAll', function (array $args, \ON\GraphQL\GraphQLContext $context) use ($registry, $postRepository, $userRepository) {
    $loader = $context->getDataLoader($registry);
    $posts = $postRepository->findAll($args['filter'] ?? []);

    $ids = array_values(array_unique(array_filter(array_column($posts, 'user_id'), static fn ($id) => $id !== null)));
    if ($ids !== []) {
        foreach ($userRepository->findByIds($ids) as $user) {
            $loader->set('user', $user->id, $user);
        }
    }

    return [
        'items' => $posts,
        'totalCount' => count($posts),
    ];
});

$overrides->registerResolver('post.author.cached', function (object $post, array $args, \ON\GraphQL\GraphQLContext $context) use ($registry) {
    return $post->user_id === null ? null : $context->getDataLoader($registry)->get('user', $post->user_id);
});
```

---

## Primary Key Handling

The DataLoader automatically detects primary keys from your Collection definition:

```php
$registry->collection("user")
    ->primaryKey('id')
    ->field("id", "int")->end()
    ->field("name", "string")->end()
    ->end();

// Key format: "user:id:5"
```

### Composite Keys

For tables with composite primary keys:

```php
$registry->collection("user_role")
    ->primaryKey('user_id', 'role_id')
    ->field("user_id", "int")->end()
    ->field("role_id", "int")->end()
    ->end();

// Key format: "user_role:role_id:2:user_id:1" (sorted alphabetically)
```

### Falls Back to `id`

If no Collection is defined, defaults to `id`:

```php
// No collection definition → uses "id"
$loader->load('unknown_entity', 5);
// Key: "unknown_entity:id:5"
```

---

## Async/Deferred

All `load` methods return a `GraphQL\Deferred` automatically:

```php
$result = $loader->load('user', 5, $loaderFn);

// $result is a Deferred - use like:
return $result->then(function($user) {
    return $user;
});
```

The Deferred ensures batch loading happens efficiently after all fields are resolved.

---

## Request Lifecycle

### 1. Before Query

```php
// Create fresh loader instance or clear existing
$loader = $container->get(GenericDataLoader::class);
$loader->clear();
```

### 2. During Query

The loader batches and caches automatically.

### 3. After Query

```php
// Clear to prevent stale data in next request
$loader->clear();
```

---

## Best Practices

1. **Always clear after each request** - Prevents memory leaks and stale data

2. **Use in conjunction with findAll** - Pre-load collection then use cached for relations

3. **Keep loaders request-scoped** - Create new instance per request or clear existing

4. **Return Deferred directly** - Don't await in resolver; let GraphQL handle it

5. **Batch similar requests** - Loading users from posts will batch into single query

---

## Blog API registration example

Configure your read policies for both collections and bind the application resolver services before running this query.

```php
<?php
// 1. Cacheable definitions inside DataDefinitionConfigureEvent

$registry->collection('user')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('name', 'string')->end()
    ->field('email', 'string')->end()
    ->hasMany('posts', 'post')
        ->innerKey('id')->outerKey('user_id')
        ->metadata('gql::resolver', 'user.posts')
        ->end()
    ->metadata('gql::resolver::findAll', 'user.findAll')
    ->metadata('gql::resolver::findById', 'user.findById')
    ->end();

$registry->collection('post')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('title', 'string')->end()
    ->field('content', 'text')->end()
    ->field('user_id', 'int')->end()
    ->belongsTo('author', 'user')
        ->innerKey('user_id')->outerKey('id')
        ->metadata('gql::resolver', 'post.author')
        ->end()
    ->metadata('gql::resolver::findAll', 'post.findAll')
    ->end();

// 2. Runtime resolver registrations in GraphQLExtension
$app->install(\ON\GraphQL\GraphQLExtension::class, [
    'resolvers' => [
        'user.findAll' => App\GraphQL\Resolver\UserFindAllResolver::class,
        'user.findById' => App\GraphQL\Resolver\UserFindByIdResolver::class,
        'user.posts' => App\GraphQL\Resolver\UserPostsResolver::class,
        'post.findAll' => App\GraphQL\Resolver\PostFindAllResolver::class,
        'post.author' => App\GraphQL\Resolver\PostAuthorResolver::class,
    ],
]);
```

Then query:

```graphql
{
  post {
    items {
      id
      title
      author { id name }
    }
  }
}
```

When the list resolver fetches all posts in one query and the author resolver batches the user IDs, the SQL can look like this.
1. `SELECT * FROM posts`
2. `SELECT * FROM users WHERE id IN (1, 2, 3, ...)`

---

## See Also

- [GraphQL Extension](graphql.md) - Integration with ORM
- [ORM Entity Definition](../orm-entity-definition.md) - Defining collections
- [webonyx/graphql-php Deferred](https://webonyx.github.io/graphql-php/data-fetching/) - Deferred resolution