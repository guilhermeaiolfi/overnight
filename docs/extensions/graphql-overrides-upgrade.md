# GraphQL Cacheable Overrides Upgrade Notes

Store a string identifier in each GraphQL override. Register the implementation with the GraphQL extension on every boot, including when the definition cache is warm. Definition listeners only run when building the cache.

## Breaking changes

- Inline closures, invokable objects and GraphQL type instances in metadata prevent definition caching. Move them to runtime registrations before warming the cache.
- Schema generation rejects empty, malformed and unregistered identifiers on exposed fields and operations. A PHP function or class name in metadata has no special meaning.
- Clear or rebuild the definition cache after changing identifiers. A runtime implementation can change while its identifier stays the same.

## Migration Mapping

| Old metadata | New metadata | Runtime registration |
|--------------|--------------|----------------------|
| `->metadata('gql::type', Type::int())` | `->metadata('gql::type', 'Int')` | Built-in (`String`, `Int`, `Float`, `Boolean`, `ID`, `Upload`; supports `!` and `[...]`) |
| `->metadata('gql::type', static fn () => new EmailType())` | `->metadata('gql::type', 'Email!')` | `GraphQLExtension` `'types' => ['Email' => EmailType::class]` or `$overrides->registerType('Email', new EmailType())` |
| `->metadata('gql::inputType', Type::id())` | `->metadata('gql::inputType', 'ID')` | Built-in (`'Upload'` and standard scalars work without registration) |
| `->metadata('gql::resolver::findAll', fn ($args, $ctx) => ...)` | `->metadata('gql::resolver::findAll', 'user.findAll')` | `GraphQLExtension` `'resolvers' => ['user.findAll' => UserFindAllResolver::class]` or `$overrides->registerResolver(...)` |
| `->metadata('gql::resolver', fn ($src, $args, $ctx) => ...)` (field/relation) | `->metadata('gql::resolver', 'user.display_name')` | `GraphQLExtension` `'resolvers' => ['user.display_name' => ...]` or `$overrides->registerResolver(...)` |

## Example

This example assumes an application with DataIntegration enabled. It uses an unrestricted policy for demonstration. Choose a policy appropriate for your users before exposing the collection.

### 1. Define Collections with Plain String Identifiers

```php
use ON\Data\Policy\AllowAllPolicy;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\On;

final class AppDefinitionsExtension extends AbstractExtension
{
    #[On]
    public function onConfigure(DataDefinitionConfigureEvent $event): void
    {
        $event->definitions->collection('user')
            ->policy(AllowAllPolicy::class)
            ->primaryKey('id')
            ->field('id', 'int')->autoIncrement(true)->end()
            ->field('name', 'string')->validation('required')->end()
            ->field('email', 'string')
                ->metadata('gql::type', 'Email!')
                ->metadata('gql::inputType', 'Email')
                ->end()
            ->field('display_name', 'string')->nullable(true)
                ->metadata('gql::resolver', 'user.display_name')
                ->end()
            ->metadata('gql::resolver::findAll', 'user.findAll')
            ->end();
    }
}
```

### 2. Register Runtime Types and Resolvers in `GraphQLExtension`

```php
use GraphQL\Error\Error;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Type\Definition\ScalarType;
use ON\GraphQL\GraphQLExtension;

final class EmailScalarType extends ScalarType
{
    public string $name = 'Email';

    public function serialize(mixed $value): string
    {
        return strtolower((string) $value);
    }

    public function parseValue(mixed $value): string
    {
        $email = strtolower(trim((string) $value));
        if (! str_contains($email, '@')) {
            throw new Error('Invalid email address.');
        }

        return $email;
    }

    public function parseLiteral(Node $valueNode, ?array $variables = null): string
    {
        if (! $valueNode instanceof StringValueNode) {
            throw new Error('Email literal must be a string.');
        }

        return $this->parseValue($valueNode->value);
    }
}

final class FindAllUsersResolver
{
    /**
     * @param array<string, mixed> $args
     * @return array{items: list<object>, totalCount: int}
     */
    public function __invoke(array $args, mixed $context = null): array
    {
        return [
            'items' => [(object) ['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']],
            'totalCount' => 1,
        ];
    }
}

$app->install(AppDefinitionsExtension::class, []);
$app->install(GraphQLExtension::class, [
    'types' => [
        'Email' => EmailScalarType::class,
    ],
    'resolvers' => [
        'user.findAll' => FindAllUsersResolver::class,
        'user.display_name' => static fn (object $source, array $args, mixed $context): string =>
            strtoupper((string) $source->name) . ' <' . strtolower((string) $source->email) . '>',
    ],
]);
```

### 3. Direct Generator Usage (Tests or Standalone)

```php
use ON\GraphQL\CachedGraphQLRegistryGenerator;
use ON\GraphQL\GraphQLOverrides;

$overrides = (new GraphQLOverrides())
    ->registerType('Email', new EmailScalarType())
    ->registerResolver('user.findAll', new FindAllUsersResolver())
    ->registerResolver('user.display_name', static fn (object $source): string => (string) $source->name);

$generator = new CachedGraphQLRegistryGenerator(
    $registry,
    $resolver,
    $authorization,
    $policies,
    $behaviors,
    overrides: $overrides,
);

$schema = $generator->generate();
```

You can also bind `ON\GraphQL\GraphQLOverrides` directly in the DI container or call `$app->ext(GraphQLExtension::class)->registerType(...)` / `->registerResolver(...)` before `PipelineReadyEvent`.
