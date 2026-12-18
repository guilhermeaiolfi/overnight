<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL;

use GraphQL\GraphQL;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Schema;
use ON\Auth\User\StandardUser;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\GraphQL\CachedGraphQLRegistryGenerator;
use ON\GraphQL\GraphQLOverrides;
use ON\GraphQL\GraphQLRegistryGenerator;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\GraphQL\Support\GraphQLTestFixtures;
use Tests\ON\GraphQL\Support\KeylessCustomManyRelation;

final class GraphQLRegistryGeneratorTest extends TestCase
{
	use GraphQLTestFixtures;

	private Definitions $registry;

	protected function setUp(): void
	{
		$this->registry = new Definitions();
	}

	public function testCanBeInstantiated(): void
	{
		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$this->assertInstanceOf(GraphQLRegistryGenerator::class, $generator);
	}

	public function testGenerateSchemaWithoutCollections(): void
	{
		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$this->assertInstanceOf(Schema::class, $schema);
	}

	public function testGenerateSchemaWithCollection(): void
	{
		$collection = $this->registry->collection('user');
		$collection->primaryKey('id');
		$collection->field('id', 'int')->type('int')->end();
		$collection->field('name', 'string')->type('string')->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$this->assertInstanceOf(Schema::class, $schema);
		$this->assertNotNull($schema->getQueryType());
		$this->assertNotNull($schema->getMutationType());
	}

	public function testGenerateSchemaWithMultipleCollections(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('name', 'string')->type('string')->end()
			->end();

		$this->registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('title', 'string')->type('string')->end()
			->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$this->assertInstanceOf(Schema::class, $schema);
	}

	public function testHiddenCollectionIsNotIncluded(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->end();

		$this->registry->collection('hidden')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->hidden(true)
			->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$this->assertInstanceOf(Schema::class, $schema);
		$this->assertArrayNotHasKey('hidden', $schema->getQueryType()->getFields());
	}

	public function testCollectionWithMetadataResolver(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->metadata('gql::resolver::findAll', 'user.findAll')
			->end();

		$overrides = (new GraphQLOverrides())
			->registerResolver('user.findAll', static fn (array $args, mixed $context): array => ['items' => [], 'totalCount' => 0]);

		$generator = new GraphQLRegistryGenerator($this->registry->build(), overrides: $overrides);
		$schema = $generator->generate();

		$this->assertInstanceOf(Schema::class, $schema);
	}

	public function testFieldWithTypeOverride(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('email', 'string')->type('string')
				->metadata('gql::type', 'EmailType!')
				->end()
			->end();

		$emailType = new CustomScalarType([
			'name' => 'EmailType',
			'serialize' => static fn (mixed $value): string => (string) $value,
			'parseValue' => static fn (mixed $value): string => (string) $value,
			'parseLiteral' => static fn ($node): string => (string) ($node->value ?? ''),
		]);
		$overrides = (new GraphQLOverrides())->registerType('EmailType', $emailType);

		$generator = new GraphQLRegistryGenerator($this->registry->build(), overrides: $overrides);
		$schema = $generator->generate();
		$schema->assertValid();

		$this->assertInstanceOf(Schema::class, $schema);
		$fieldType = $schema->getType('User')->getField('email')->getType();
		$this->assertInstanceOf(NonNull::class, $fieldType);
		$this->assertSame($emailType, $fieldType->getWrappedType());
	}

	public function testFindAllResolverNotDefinedThrowsException(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$queryType = $schema->getQueryType();
		$userField = $queryType->getField('user');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('No resolver configured');

		$resolver = $userField->resolveFn;
		$resolver(null, [], null);
	}

	public function testFindByIdResolverNotDefinedThrowsException(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$queryType = $schema->getQueryType();
		$userField = $queryType->getField('user_by_id');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('No resolver configured');

		$resolver = $userField->resolveFn;
		$resolver(null, ['id' => '1'], null);
	}

	public function testMutationTypeExistsWithDefaultResolvers(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$this->assertNotNull($schema->getMutationType());
	}

	public function testMutationTypeCreatedWithAnyResolver(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->metadata('gql::resolver::update', 'user.update')
			->end();

		$overrides = (new GraphQLOverrides())->registerResolver('user.update', static fn (): mixed => null);

		$generator = new GraphQLRegistryGenerator($this->registry->build(), overrides: $overrides);
		$schema = $generator->generate();

		$this->assertNotNull($schema->getMutationType());
		$this->assertNotNull($schema->getMutationType()->getField('update_user'));
	}

	public function testMutationFieldsCreatedForAllCollections(): void
	{
		$overrides = (new GraphQLOverrides())->registerResolver('user.create', static fn (): mixed => null);

		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->metadata('gql::resolver::create', 'user.create')
			->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build(), overrides: $overrides);
		$schema = $generator->generate();

		$mutationType = $schema->getMutationType();
		$this->assertNotNull($mutationType);
		$mutationFields = $mutationType->config['fields'] ?? [];
		$this->assertArrayHasKey('create_user', $mutationFields);
		$this->assertArrayHasKey('update_user', $mutationFields);
		$this->assertArrayHasKey('delete_user', $mutationFields);
	}

	public function testCustomResolverIsCalledWhenPolicyAllows(): void
	{
		$called = false;
		$overrides = (new GraphQLOverrides())->registerResolver('user.findAll', function ($args, $context) use (&$called) {
			$called = true;

			return ['items' => [], 'totalCount' => 0];
		});

		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->metadata('gql::resolver::findAll', 'user.findAll')
			->end();

		$schema = $this->createGenerator($this->registry, overrides: $overrides)->generate();

		$queryType = $schema->getQueryType();
		$userField = $queryType->getField('user');

		$resolver = $userField->resolveFn;
		$resolver(null, [], null);

		$this->assertTrue($called);
	}

	public function testCreateMutationWithCustomResolver(): void
	{
		$called = false;
		$overrides = (new GraphQLOverrides())->registerResolver('user.create', function ($args, $context) use (&$called) {
			$called = true;

			return new stdClass();
		});

		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->metadata('gql::resolver::create', 'user.create')
			->end();

		$schema = $this->createGenerator($this->registry, overrides: $overrides)->generate();

		$mutationType = $schema->getMutationType();
		$createField = $mutationType->getField('create_user');

		$resolver = $createField->resolveFn;
		$resolver(null, ['input' => []], null);

		$this->assertTrue($called);
	}

	public function testResolveCreateUpdateDeleteWithoutDatabaseWithCustomResolvers(): void
	{
		$overrides = new GraphQLOverrides(resolvers: [
			'user.create' => static fn (): mixed => null,
			'user.update' => static fn (): mixed => null,
			'user.delete' => static fn (): mixed => null,
		]);

		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('name', 'string')->type('string')->end()
			->metadata('gql::resolver::create', 'user.create')
			->metadata('gql::resolver::update', 'user.update')
			->metadata('gql::resolver::delete', 'user.delete')
			->end();

		$schema = $this->createGenerator($this->registry, overrides: $overrides)->generate();
		$mutationType = $schema->getMutationType();

		$this->assertNull(($mutationType->getField('create_user')->resolveFn)(null, ['input' => ['name' => 'John']], null));
		$this->assertNull(($mutationType->getField('update_user')->resolveFn)(null, ['id' => '1', 'input' => ['name' => 'John']], null));
		$this->assertNull(($mutationType->getField('delete_user')->resolveFn)(null, ['id' => '1'], null));
	}

	public function testFilterableFieldsAreAddedAsQueryArgs(): void
	{
		$this->registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('title', 'string')->type('string')->end()
			->field('status', 'string')->type('string')->end()
			->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$queryType = $schema->getQueryType();
		$postField = $queryType->getField('post');
		$postArgs = $postField->config['args'] ?? [];

		$this->assertArrayHasKey('title', $postArgs);
		$this->assertArrayHasKey('status', $postArgs);
		$this->assertArrayHasKey('sort', $postArgs);
		$this->assertArrayHasKey('order', $postArgs);
		$this->assertArrayHasKey('limit', $postArgs);
		$this->assertArrayHasKey('offset', $postArgs);
		$this->assertArrayNotHasKey('id', $postArgs);
	}

	public function testHiddenFieldIsNotInSchema(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('name', 'string')->type('string')->end()
			->field('password', 'string')->type('string')->hidden(true)->end()
			->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$queryType = $schema->getQueryType();
		$connectionType = $queryType->getField('user')->getType();
		$userType = $connectionType->getField('items')->getType()->getWrappedType();

		$fieldNames = array_keys($userType->getFields());
		$this->assertContains('name', $fieldNames);
		$this->assertNotContains('password', $fieldNames);
	}

	public function testPrimaryKeyNotFilterable(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('name', 'string')->type('string')->end()
			->end();

		$collection = $this->registry->getCollection('user');

		$fieldsArray = iterator_to_array($collection->getFields());
		$idField = $fieldsArray['id'];
		$nameField = $fieldsArray['name'];

		$this->assertTrue($idField->isPrimaryKey());
		$this->assertTrue($idField->isFilterable());
		$this->assertFalse($nameField->isPrimaryKey());
		$this->assertTrue($nameField->isFilterable());

		$schema = (new GraphQLRegistryGenerator($this->registry->build()))->generate();
		$queryType = $schema->getQueryType();
		$userArgs = $queryType->getField('user')->args;
		$argNames = array_map(static fn ($arg) => $arg->name, $userArgs);
		$this->assertNotContains('id', $argNames);
		$this->assertContains('name', $argNames);
	}

	public function testEnumFieldGeneratesEnumType(): void
	{
		$this->registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('status', 'string')->type('string')->nullable(true)
				->metadata('enum', ['draft', 'published', 'archived'])
				->end()
			->end();

		$generator = new GraphQLRegistryGenerator($this->registry->build());
		$schema = $generator->generate();

		$queryType = $schema->getQueryType();
		$connectionType = $queryType->getField('post')->getType();
		$postType = $connectionType->getField('items')->getType()->getWrappedType();

		$statusField = $postType->getField('status');
		$statusType = $statusField->getType();

		$this->assertInstanceOf(EnumType::class, $statusType);
		$this->assertSame('StatusEnum', $statusType->name);

		$enumValues = array_map(fn ($v) => $v->value, $statusType->getValues());
		$this->assertContains('draft', $enumValues);
		$this->assertContains('published', $enumValues);
		$this->assertContains('archived', $enumValues);
	}

	public function testRelationsToHiddenCollectionsAreOmittedFromInputAndOutput(): void
	{
		$this->registry->collection('profile')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->hidden(true)
			->end();
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->hasOne('profile', 'profile')->innerKey('id')->outerKey('user_id')->end()
			->end();

		$schema = (new GraphQLRegistryGenerator($this->registry->build()))->generate();
		$create = $schema->getMutationType()->getField('create_user');

		$this->assertArrayNotHasKey('profile', $create->getType()->getFields());
		$this->assertArrayNotHasKey('profile', $create->args[0]->getType()->getWrappedType()->getFields());
	}

	public function testGeneratedNestedCreateInputsExposePersistencePlannedRelationsAndExcludeDerivedOnes(): void
	{
		$this->registry->collection('post')
			->primaryKey('id')->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end()
			->end();
		$this->registry->collection('profile')
			->primaryKey('id')->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->end();
		$this->registry->collection('department')
			->primaryKey('id')->field('id', 'int')->end()
			->field('name', 'string')->end()
			->end();
		$this->registry->collection('membership')
			->primaryKey('id')->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('department_id', 'int')->end()
			->end();
		$user = $this->registry->collection('user')
			->primaryKey('id')->field('id', 'int')->end()
			->field('department_id', 'int')->nullable(true)->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->end()
			->hasOne('profile', 'profile')->innerKey('id')->outerKey('user_id')->end()
			->belongsTo('department', 'department')->innerKey('department_id')->outerKey('id')->end();
		$user->relation('latest_post', FirstOfManyRelation::class)
			->collection('post')->innerKey('id')->outerKey('user_id')->orderBy(['id' => 'desc'])->end();
		$user->relation('departments', M2MRelation::class)
			->collection('department')->innerKey('id')->outerKey('id')
			->through('membership')->innerKey('user_id')->outerKey('department_id')->end()
			->end();

		$built = $this->buildRegistry($this->registry);
		$policies = new PolicyResolver(new ContainerServiceResolver($this->createTestContainer()));
		$generator = new CachedGraphQLRegistryGenerator($built, authorization: new PolicyGate($policies), policies: $policies);
		$schema = $generator->generate();
		$create = $schema->getMutationType()->getField('create_user');
		$inputFields = $create->args[0]->getType()->getWrappedType()->getFields();
		$outputFields = $create->getType()->getFields();

		foreach (['posts', 'profile', 'department', 'departments'] as $writableRelation) {
			$this->assertArrayHasKey($writableRelation, $inputFields);
			$this->assertArrayHasKey($writableRelation, $outputFields);
		}
		// Derived FirstOfMany relation stays read-only on built-in inputs
		$this->assertArrayNotHasKey('latest_post', $inputFields);
		$this->assertArrayHasKey('latest_post', $outputFields);

		$user->metadata('gql::resolver::create', 'user.create');
		$builtWithOverride = $this->buildRegistry($this->registry);
		$overrideGenerator = new CachedGraphQLRegistryGenerator($builtWithOverride, authorization: new PolicyGate($policies), policies: $policies);
		$overrideGenerator->registerResolver('user.create', static fn (array $args) => (object) [
			'id' => 10,
			'department_id' => strlen($args['input']['department']['name']),
		]);
		$schema = $overrideGenerator->generate();
		$result = GraphQL::executeQuery(
			$schema,
			'mutation { create_user(input: { department: { name: "Sales" } }) { department_id } }'
		)->toArray();

		$this->assertSame(['data' => ['create_user' => ['department_id' => 5]]], $result);
	}

	public function testEnumsWithTheSameFieldNameKeepTheirCollectionValues(): void
	{
		$this->registry->collection('post')
			->primaryKey('id')->field('id', 'int')->end()
			->field('status', 'string')->metadata('enum', ['draft'])->end()
			->end();
		$this->registry->collection('ticket')
			->primaryKey('id')->field('id', 'int')->end()
			->field('status', 'string')->metadata('enum', ['open'])->end()
			->end();

		$schema = (new GraphQLRegistryGenerator($this->registry->build()))->generate();
		$schema->assertValid();

		$this->assertSame('draft', $schema->getType('PostStatusEnum')->getValues()[0]->value);
		$this->assertSame('open', $schema->getType('TicketStatusEnum')->getValues()[0]->value);
	}

	public function testPolicyGateRunsBeforeCustomRelationResolvers(): void
	{
		$this->registry->collection('profile')
			->primaryKey('id')->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->end();
		$resolved = false;
		$overrides = new GraphQLOverrides(resolvers: [
			'user.findById' => static fn () => (object) ['id' => 1],
			'user.profile' => static function () use (&$resolved): object {
				$resolved = true;

				return (object) ['id' => 2];
			},
		]);
		$this->registry->collection('user')
			->primaryKey('id')->field('id', 'int')->end()
			->metadata('gql::resolver::findById', 'user.findById')
			->hasOne('profile', 'profile')->innerKey('id')->outerKey('user_id')
			->metadata('gql::resolver', 'user.profile')
			->end()
			->end();

		// User has AllowAllPolicy, profile has NO policy (default-deny).
		$resolver = new ContainerServiceResolver($this->createTestContainer());
		$this->registry->collection('user')->policy(AllowAllPolicy::class);
		$built = $this->registry->build($resolver);

		$policies = new PolicyResolver($resolver);
		$generator = new GraphQLRegistryGenerator($built, authorization: new PolicyGate($policies), policies: $policies, overrides: $overrides);

		$guestResult = GraphQL::executeQuery($generator->generate(), '{ user_by_id(id: "1") { id profile { id } } }')->toArray();
		$this->assertSame(['id' => 1, 'profile' => null], $guestResult['data']['user_by_id']);
		$this->assertSame('UNAUTHENTICATED', $guestResult['errors'][0]['extensions']['code']);
		$this->assertFalse($resolved);

		$userResult = GraphQL::executeQuery(
			$generator->generate(),
			'{ user_by_id(id: "1") { id profile { id } } }',
			contextValue: ['user' => new StandardUser('u1')],
		)->toArray();
		$this->assertSame(['id' => 1, 'profile' => null], $userResult['data']['user_by_id']);
		$this->assertSame('FORBIDDEN', $userResult['errors'][0]['extensions']['code']);
		$this->assertFalse($resolved);
	}

	public function testEnumAllocationPreservesValuesAcrossGeneratedNameCollisions(): void
	{
		foreach ([
			'user' => ['status', 'active'],
			'ticket' => ['status', 'open'],
			'article' => ['userStatus', 'published'],
			'StatusEnum' => ['stage', 'live'],
			'summary' => ['flag', 'on'],
			'FlagEnum' => ['kind', 'example'],
		] as $name => [$field, $value]) {
			$this->registry->collection($name)
				->primaryKey('id')->field('id', 'int')->end()
				->field($field, 'string')->nullable(true)->metadata('enum', [$value])->end()
				->end();
		}

		$schema = (new GraphQLRegistryGenerator($this->registry->build()))->generate();
		$schema->assertValid();

		$userStatus = $schema->getType('User')->getField('status')->getType();
		$articleStatus = $schema->getType('Article')->getField('userStatus')->getType();
		$summaryFlag = $schema->getType('Summary')->getField('flag')->getType();
		$this->assertSame('active', $userStatus->getValues()[0]->value);
		$this->assertSame('published', $articleStatus->getValues()[0]->value);
		$this->assertSame('on', $summaryFlag->getValues()[0]->value);
		$this->assertNotSame($userStatus->name, $articleStatus->name);
		$this->assertNotSame('FlagEnum', $summaryFlag->name);
	}

	public function testCachedSchemaSupportsKeylessCustomRelationsAndArrayContexts(): void
	{
		$this->createUserCollection($this->registry);
		$this->createPostCollection($this->registry);
		$user = $this->registry->getCollection('user');
		$user->metadata('gql::resolver::findById', 'user.findById');
		$user->relation('posts', KeylessCustomManyRelation::class)->collection('post')->metadata('gql::resolver', 'user.posts')->end();

		$overrides = new GraphQLOverrides(resolvers: [
			'user.findById' => static fn (): object => (object) ['id' => 1],
			'user.posts' => static fn ($source, array $args, array $context): array => [(object) ['title' => $context['title']]],
		]);

		$built = $this->buildRegistry($this->registry);
		$policies = new PolicyResolver(new ContainerServiceResolver($this->createTestContainer()));
		$schema = (new CachedGraphQLRegistryGenerator($built, authorization: new PolicyGate($policies), policies: $policies, overrides: $overrides))->generate();
		$inputFields = $schema->getMutationType()->getField('create_user')->args[0]->getType()->getWrappedType()->getFields();
		$this->assertArrayNotHasKey('posts', $inputFields);
		$result = GraphQL::executeQuery(
			$schema,
			'{ user_by_id(id: "1") { posts { title } } }',
			contextValue: ['title' => 'Post from custom resolver'],
		)->toArray();
		$this->assertSame(['data' => ['user_by_id' => ['posts' => [['title' => 'Post from custom resolver']]]]], $result);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testBuiltInNestedCreateEnforcesChildPolicyAndRollsBackOnDenial(): void
	{
		$this->createUserWithPostsRelation($this->registry);
		$database = $this->createTestDatabase();
		$connection = $database->getConnection();

		$postPolicy = new class () extends AbstractPolicy {
			public function create(OperationContext $context): bool
			{
				return $context->user instanceof StandardUser && $context->user->getId() === 'allowed';
			}
		};

		$this->registry->collection('user')->policy(AllowAllPolicy::class);
		$this->registry->collection('post')->policy($postPolicy::class);
		$built = $this->buildRegistry($this->registry, services: [$postPolicy::class => $postPolicy], allowAllByDefault: false);

		$schema = $this->createGenerator(
			$built,
			$database,
			services: [$postPolicy::class => $postPolicy],
			allowAllByDefault: false,
		)->generate();
		$source = 'mutation { create_user(input: { name: "Taylor", posts: [{ title: "Note" }] }) { id } }';

		$denied = GraphQL::executeQuery($schema, $source, contextValue: ['user' => new StandardUser(['id' => 'denied'])])->toArray();
		$this->assertSame('FORBIDDEN', $denied['errors'][0]['extensions']['code']);
		$this->assertSame(2, (int) $connection->query('SELECT COUNT(*) FROM user')->fetchColumn());
		$this->assertSame(3, (int) $connection->query('SELECT COUNT(*) FROM post')->fetchColumn());

		$allowed = GraphQL::executeQuery($schema, $source, contextValue: ['user' => new StandardUser(['id' => 'allowed'])])->toArray();
		$this->assertSame(['data' => ['create_user' => ['id' => 3]]], $allowed);
		$this->assertSame(3, (int) $connection->query("SELECT user_id FROM post WHERE title = 'Note'")->fetchColumn());
	}

	public function testCustomCreateAuthorizesRequestedChildrenBeforeCallingApplicationCode(): void
	{
		$this->createUserWithPostsRelation($this->registry);
		$user = $this->registry->getCollection('user');
		$called = false;
		$overrides = (new GraphQLOverrides())->registerResolver('user.create', static function () use (&$called): object {
			$called = true;

			return (object) ['id' => 5];
		});
		$user->metadata('gql::resolver::create', 'user.create');

		$resolver = new ContainerServiceResolver($this->createTestContainer());
		$this->registry->collection('user')->policy(AllowAllPolicy::class);
		// post has no policy -> denied!
		$built = $this->registry->build($resolver);

		$policies = new PolicyResolver($resolver);
		$schema = (new GraphQLRegistryGenerator($built, authorization: new PolicyGate($policies), policies: $policies, overrides: $overrides))->generate();

		$result = GraphQL::executeQuery(
			$schema,
			'mutation { create_user(input: { name: "Taylor", posts: [{ title: "Note" }] }) { id } }',
			contextValue: ['user' => new StandardUser('u1')],
		)->toArray();
		$this->assertSame('FORBIDDEN', $result['errors'][0]['extensions']['code']);
		$this->assertFalse($called);
	}
}
