<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL;

use GraphQL\GraphQL;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use InvalidArgumentException;
use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\DataIntegration\Behavior\Clock;
use ON\DataIntegration\Behavior\SoftDeletePermission;
use ON\DataIntegration\Behavior\SoftDeletes;
use ON\DataIntegration\BehaviorResolver;
use ON\DataIntegration\Definition\Registry;
use ON\GraphQL\CachedGraphQLRegistryGenerator;
use ON\GraphQL\GraphQLOverrides;
use ON\GraphQL\GraphQLRegistryGenerator;
use PHPUnit\Framework\TestCase;
use Tests\ON\GraphQL\Support\GraphQLTestFixtures;

final class CachedGraphQLRegistryGeneratorTest extends TestCase
{
	use GraphQLTestFixtures;
	private Registry $registry;

	protected function setUp(): void
	{
		$this->registry = new Registry();
	}

	public function testReturnsSameSchemaOnMultipleCalls(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('name', 'string')->type('string')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->registry);

		$schema1 = $generator->generate();
		$schema2 = $generator->generate();

		$this->assertSame($schema1, $schema2);
	}

	public function testIsCachedReturnsFalseBeforeGenerate(): void
	{
		$generator = new CachedGraphQLRegistryGenerator($this->registry);

		$this->assertFalse($generator->isCached());
	}

	public function testIsCachedReturnsTrueAfterGenerate(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->registry);
		$generator->generate();

		$this->assertTrue($generator->isCached());
	}

	public function testInvalidateClearsCache(): void
	{
		$this->registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->registry);
		$schema1 = $generator->generate();

		$this->assertTrue($generator->isCached());

		$generator->invalidate();

		$this->assertFalse($generator->isCached());

		$schema2 = $generator->generate();

		// After invalidation, a new schema is generated (not the same instance)
		$this->assertNotSame($schema1, $schema2);
	}

	public function testIsDropInReplacementForGenerator(): void
	{
		$generator = new CachedGraphQLRegistryGenerator($this->registry);

		$this->assertInstanceOf(GraphQLRegistryGenerator::class, $generator);
	}

	public function testGeneratedSchemaIsValid(): void
	{
		$this->registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('title', 'string')->type('string')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->registry);
		$schema = $generator->generate();

		$this->assertInstanceOf(Schema::class, $schema);
		$this->assertNotNull($schema->getQueryType());
	}

	public function testFieldVisibilityChangesInvalidateTheCachedSchema(): void
	{
		$collection = $this->registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end();
		$generator = new CachedGraphQLRegistryGenerator($this->registry);
		$firstSchema = $generator->generate();
		$this->assertArrayHasKey('title', $firstSchema->getType('Post')->getFields());

		$collection->getFields()->get('title')->hidden(true);
		$nextSchema = $generator->generate();

		$this->assertNotSame($firstSchema, $nextSchema);
		$this->assertArrayNotHasKey('title', $nextSchema->getType('Post')->getFields());
	}

	public function testLazyTypeOverridesAreCachedAndChangesRegenerateTheSchema(): void
	{
		$overrides = new GraphQLOverrides(types: [
			'rating.int' => static fn (): Type => Type::int(),
			'rating.float' => static fn (): Type => Type::float(),
		]);
		$collection = $this->registry->collection('post')->primaryKey('id')
			->field('id', 'int')->end()
			->field('rating', 'string')->metadata('gql::type', 'rating.int')->end();
		$generator = new CachedGraphQLRegistryGenerator($this->registry, overrides: $overrides);

		$first = $generator->generate();
		$this->assertSame($first, $generator->generate());

		$collection->getFields()->get('rating')->metadata('gql::type', 'rating.float');
		$second = $generator->generate();
		$this->assertNotSame($first, $second);
		// Deliberately defer the first schema's lookup until after regeneration.
		$this->assertSame(Type::int(), $first->getType('Post')->getField('rating')->getType());
		$this->assertSame(Type::float(), $second->getType('Post')->getField('rating')->getType());
	}

	public function testPermissionOperationsInvalidateTheCachedSchema(): void
	{
		$this->registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->end();

		$clock = new Clock();
		$container = $this->createTestContainer([
			Clock::class => $clock,
			SoftDeletes::class => new SoftDeletes($clock),
		]);
		$this->registry->collection('post')->use(SoftDeletes::class);
		$this->registry->compile($container);

		$behaviors = new BehaviorResolver($container);
		$generator = new CachedGraphQLRegistryGenerator($this->registry, behaviors: $behaviors);

		$first = $generator->generate();
		$this->assertArrayNotHasKey('trashed_post', $first->getQueryType()->getFields());

		$generator->addPermissionOperation('trashed', SoftDeletePermission::ViewTrashed);
		$second = $generator->generate();
		$this->assertNotSame($first, $second);
		$this->assertArrayHasKey('trashed_post', $second->getQueryType()->getFields());
	}

	public function testRegistryBehaviorMetadataInvalidatesTheCachedSchema(): void
	{
		$this->registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->registry);
		$first = $generator->generate();
		$this->assertSame($first, $generator->generate());

		$this->registry->metadata('overnight.registryBehaviors', ['App\\AuditAll' => ['enabled' => true]]);
		$second = $generator->generate();
		$this->assertNotSame($first, $second);

		$this->registry->metadata('overnight.registryBehaviors', ['App\\AuditAll' => ['enabled' => false]]);
		$third = $generator->generate();
		$this->assertNotSame($second, $third);
	}

	public function testFieldAndRelationResolverOverrideIdChangesInvalidateTheCachedSchema(): void
	{
		$this->createUserWithPostsRelation($this->registry);
		$user = $this->registry->getCollection('user');
		$user->metadata('gql::resolver::findById', 'user.findById');
		$user->getField('name')->metadata('gql::resolver', 'user.name.v1');
		$user->getRelation('posts')->metadata('gql::resolver', 'user.posts.v1');

		$overrides = new GraphQLOverrides(resolvers: [
			'user.findById' => static fn (): object => (object) ['id' => 1, 'name' => 'raw'],
			'user.name.v1' => static fn (): string => 'Name V1',
			'user.name.v2' => static fn (): string => 'Name V2',
			'user.posts.v1' => static fn (): array => [(object) ['id' => 1, 'title' => 'Posts V1']],
			'user.posts.v2' => static fn (): array => [(object) ['id' => 2, 'title' => 'Posts V2']],
		]);

		$this->allowAllCollections($this->registry);
		$policies = new PolicyResolver($this->createTestContainer());
		$generator = new CachedGraphQLRegistryGenerator(
			$this->registry,
			authorization: new PolicyGate($policies),
			policies: $policies,
			overrides: $overrides,
		);

		$schema1 = $generator->generate();
		$res1 = GraphQL::executeQuery($schema1, '{ user_by_id(id: "1") { name posts { title } } }')->toArray();
		$this->assertSame(['data' => ['user_by_id' => ['name' => 'Name V1', 'posts' => [['title' => 'Posts V1']]]]], $res1);
		$this->assertSame($schema1, $generator->generate());

		$user->getField('name')->metadata('gql::resolver', 'user.name.v2');
		$schema2 = $generator->generate();
		$this->assertNotSame($schema1, $schema2);
		$res2 = GraphQL::executeQuery($schema2, '{ user_by_id(id: "1") { name posts { title } } }')->toArray();
		$this->assertSame(['data' => ['user_by_id' => ['name' => 'Name V2', 'posts' => [['title' => 'Posts V1']]]]], $res2);

		$user->getRelation('posts')->metadata('gql::resolver', 'user.posts.v2');
		$schema3 = $generator->generate();
		$this->assertNotSame($schema2, $schema3);
		$res3 = GraphQL::executeQuery($schema3, '{ user_by_id(id: "1") { name posts { title } } }')->toArray();
		$this->assertSame(['data' => ['user_by_id' => ['name' => 'Name V2', 'posts' => [['title' => 'Posts V2']]]]], $res3);
	}

	public function testCollectionResolverOverrideIdChangesInvalidateTheCachedSchema(): void
	{
		$this->createUserCollection($this->registry);
		$user = $this->registry->getCollection('user');
		$overrides = new GraphQLOverrides(resolvers: [
			'user.findAll.v1' => static fn (): array => ['items' => [(object) ['id' => 1, 'name' => 'All V1']], 'totalCount' => 1],
			'user.findAll.v2' => static fn (): array => ['items' => [(object) ['id' => 1, 'name' => 'All V2']], 'totalCount' => 1],
			'user.findById.v1' => static fn (): object => (object) ['id' => 1, 'name' => 'ById V1'],
			'user.findById.v2' => static fn (): object => (object) ['id' => 1, 'name' => 'ById V2'],
			'user.create.v1' => static fn (): object => (object) ['id' => 1, 'name' => 'Create V1'],
			'user.create.v2' => static fn (): object => (object) ['id' => 1, 'name' => 'Create V2'],
			'user.update.v1' => static fn (): object => (object) ['id' => 1, 'name' => 'Update V1'],
			'user.update.v2' => static fn (): object => (object) ['id' => 1, 'name' => 'Update V2'],
			'user.delete.v1' => static fn (): object => (object) ['id' => 1, 'name' => 'Delete V1'],
			'user.delete.v2' => static fn (): object => (object) ['id' => 1, 'name' => 'Delete V2'],
		]);

		$this->allowAllCollections($this->registry);
		$policies = new PolicyResolver($this->createTestContainer());
		$generator = new CachedGraphQLRegistryGenerator(
			$this->registry,
			authorization: new PolicyGate($policies),
			policies: $policies,
			overrides: $overrides,
		);

		$cases = [
			['gql::resolver::findAll', 'user.findAll.v1', 'user.findAll.v2', '{ user { items { name } } }', 'user.items.0.name', 'All V1', 'All V2'],
			['gql::resolver::findById', 'user.findById.v1', 'user.findById.v2', '{ user_by_id(id: "1") { name } }', 'user_by_id.name', 'ById V1', 'ById V2'],
			['gql::resolver::create', 'user.create.v1', 'user.create.v2', 'mutation { create_user(input: { name: "x" }) { name } }', 'create_user.name', 'Create V1', 'Create V2'],
			['gql::resolver::update', 'user.update.v1', 'user.update.v2', 'mutation { update_user(id: "1", input: { name: "x" }) { name } }', 'update_user.name', 'Update V1', 'Update V2'],
			['gql::resolver::delete', 'user.delete.v1', 'user.delete.v2', 'mutation { delete_user(id: "1") { name } }', 'delete_user.name', 'Delete V1', 'Delete V2'],
		];

		foreach ($cases as [$metadataKey, $v1, $v2, $query, $path, $expectedV1, $expectedV2]) {
			$user->metadata($metadataKey, $v1);
			$schema1 = $generator->generate();
			$result1 = GraphQL::executeQuery($schema1, $query)->toArray();
			$this->assertSame($expectedV1, $this->extractPath($result1['data'], $path), $metadataKey);

			$user->metadata($metadataKey, $v2);
			$schema2 = $generator->generate();
			$this->assertNotSame($schema1, $schema2, "Changing {$metadataKey} must invalidate cache.");
			$result2 = GraphQL::executeQuery($schema2, $query)->toArray();
			$this->assertSame($expectedV2, $this->extractPath($result2['data'], $path), $metadataKey);
		}
	}

	public function testUpdatingRuntimeOverridesInvalidatesTheCachedSchema(): void
	{
		$this->registry->collection('post')->primaryKey('id')
			->field('id', 'int')->end()
			->field('rating', 'string')->metadata('gql::type', 'post.rating')->end();

		$generator = (new CachedGraphQLRegistryGenerator($this->registry))
			->registerType('post.rating', Type::int());

		$first = $generator->generate();

		$generator->registerType('post.rating', Type::float());
		$second = $generator->generate();
		$this->assertNotSame($first, $second);
		// Deliberately defer the first schema's lookup until after regeneration.
		$this->assertSame(Type::int(), $first->getType('Post')->getField('rating')->getType());
		$this->assertSame(Type::float(), $second->getType('Post')->getField('rating')->getType());
	}

	public function testInvalidMetadataOverrideFailsClearlyBeforeSerialization(): void
	{
		$this->registry->collection('post')->primaryKey('id')
			->field('id', 'int')->end()
			->field('rating', 'string')->metadata('gql::type', 123)->end();

		$generator = new CachedGraphQLRegistryGenerator($this->registry);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("GraphQL metadata 'gql::type' on field 'post.rating' must be a non-empty string override identifier");
		$generator->generate();
	}

	public function testClosureMetadataOverrideIsRejected(): void
	{
		$this->expectException(InvalidArgumentException::class);

		$this->registry->collection('post')->primaryKey('id')
			->field('id', 'int')->end()
			->field('rating', 'string')->metadata('gql::type', static fn (): Type => Type::int())->end();

		(new CachedGraphQLRegistryGenerator($this->registry))->generate();
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function extractPath(array $data, string $path): mixed
	{
		$current = $data;
		foreach (explode('.', $path) as $segment) {
			$current = is_array($current) ? ($current[$segment] ?? null) : null;
		}

		return $current;
	}
}
