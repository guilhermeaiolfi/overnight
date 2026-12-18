<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL;

use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use InvalidArgumentException;
use ON\Data\Behavior\SoftDeletePermission;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Registry;
use ON\GraphQL\CachedGraphQLRegistryGenerator;
use ON\GraphQL\GraphQLOverrides;
use ON\GraphQL\GraphQLRegistryGenerator;
use PHPUnit\Framework\TestCase;

final class CachedGraphQLRegistryGeneratorTest extends TestCase
{
	private Definitions $definitions;

	protected function setUp(): void
	{
		$this->definitions = new Definitions();
	}

	public function testReturnsSameSchemaOnMultipleCalls(): void
	{
		$this->definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('name', 'string')->type('string')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->definitions->build());

		$schema1 = $generator->generate();
		$schema2 = $generator->generate();

		$this->assertSame($schema1, $schema2);
	}

	public function testIsCachedReturnsFalseBeforeGenerate(): void
	{
		$generator = new CachedGraphQLRegistryGenerator($this->definitions->build());

		$this->assertFalse($generator->isCached());
	}

	public function testIsCachedReturnsTrueAfterGenerate(): void
	{
		$this->definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->definitions->build());
		$generator->generate();

		$this->assertTrue($generator->isCached());
	}

	public function testInvalidateClearsCache(): void
	{
		$this->definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->definitions->build());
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
		$generator = new CachedGraphQLRegistryGenerator($this->definitions->build());

		$this->assertInstanceOf(GraphQLRegistryGenerator::class, $generator);
	}

	public function testGeneratedSchemaIsValid(): void
	{
		$this->definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->type('int')->end()
			->field('title', 'string')->type('string')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->definitions->build());
		$schema = $generator->generate();

		$this->assertInstanceOf(Schema::class, $schema);
		$this->assertNotNull($schema->getQueryType());
	}

	public function testFieldVisibilityChangesInvalidateTheCachedSchema(): void
	{
		$collection = $this->definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end();

		$generator = new SwappableCachedGraphQLRegistryGenerator($this->definitions->build());
		$firstSchema = $generator->generate();
		$this->assertArrayHasKey('title', $firstSchema->getType('Post')->getFields());

		$collection->field('title')->hidden(true);
		$generator->replaceRegistry($this->definitions->build());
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
		$collection = $this->definitions->collection('post')->primaryKey('id')
			->field('id', 'int')->end()
			->field('rating', 'string')->metadata('gql::type', 'rating.int')->end();

		$generator = new SwappableCachedGraphQLRegistryGenerator($this->definitions->build(), overrides: $overrides);

		$first = $generator->generate();
		$this->assertSame($first, $generator->generate());

		$collection->field('rating')->metadata('gql::type', 'rating.float');
		$generator->replaceRegistry($this->definitions->build());
		$second = $generator->generate();
		$this->assertNotSame($first, $second);
		// Deliberately defer the first schema's lookup until after regeneration.
		$this->assertSame(Type::int(), $first->getType('Post')->getField('rating')->getType());
		$this->assertSame(Type::float(), $second->getType('Post')->getField('rating')->getType());
	}

	public function testPermissionOperationsInvalidateTheCachedSchema(): void
	{
		$this->definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->end();

		$generator = new CachedGraphQLRegistryGenerator($this->definitions->build());

		$first = $generator->generate();
		$this->assertSame($first, $generator->generate());

		$generator->addPermissionOperation('trashed', SoftDeletePermission::ViewTrashed);
		$second = $generator->generate();
		$this->assertNotSame($first, $second);
	}

	public function testRegistryAndCollectionBehaviorMetadataInvalidateTheCachedSchema(): void
	{
		$this->definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->end();

		$basePayload = $this->definitions->build()->toArray();
		$generator = new SwappableCachedGraphQLRegistryGenerator(Registry::fromArray($basePayload));
		$first = $generator->generate();
		$this->assertSame($first, $generator->generate());

		$withRegistryBehavior = $basePayload;
		$withRegistryBehavior['metadata']['data']['registryBehaviors'] = ['App\\AuditAll' => ['enabled' => true]];
		$generator->replaceRegistry(Registry::fromArray($withRegistryBehavior));
		$second = $generator->generate();
		$this->assertNotSame($first, $second);

		$withUpdatedRegistryBehavior = $basePayload;
		$withUpdatedRegistryBehavior['metadata']['data']['registryBehaviors'] = ['App\\AuditAll' => ['enabled' => false]];
		$generator->replaceRegistry(Registry::fromArray($withUpdatedRegistryBehavior));
		$third = $generator->generate();
		$this->assertNotSame($second, $third);

		$withCollectionBehavior = $withUpdatedRegistryBehavior;
		$withCollectionBehavior['collections']['post']['values']['metadata']['data']['behaviors'] = ['App\\Track' => ['field' => 'edited_at']];
		$restoredWithCollectionBehavior = Registry::fromArray($withCollectionBehavior);
		$this->assertSame(
			['App\\Track' => ['field' => 'edited_at']],
			$restoredWithCollectionBehavior->getCollection('post')?->getMetadata(DefinitionMetadata::BEHAVIORS),
		);
		$generator->replaceRegistry($restoredWithCollectionBehavior);
		$fourth = $generator->generate();
		$this->assertNotSame($third, $fourth);
	}

	public function testFieldAndRelationResolverOverrideIdChangesInvalidateTheCachedSchema(): void
	{
		$this->definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->nullable(true)->end()
			->end();

		$user = $this->definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->nullable(true)->metadata('gql::resolver', 'user.name.v1')->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->metadata('gql::resolver', 'user.posts.v1')->end()
			->metadata('gql::resolver::findById', 'user.findById');

		$overrides = new GraphQLOverrides(resolvers: [
			'user.findById' => static fn (): object => (object) ['id' => 1, 'name' => 'raw'],
			'user.name.v1' => static fn (): string => 'Name V1',
			'user.name.v2' => static fn (): string => 'Name V2',
			'user.posts.v1' => static fn (): array => [(object) ['id' => 1, 'title' => 'Posts V1']],
			'user.posts.v2' => static fn (): array => [(object) ['id' => 2, 'title' => 'Posts V2']],
		]);

		$generator = new SwappableCachedGraphQLRegistryGenerator($this->definitions->build(), overrides: $overrides);

		$schema1 = $generator->generate();
		$this->assertSame($schema1, $generator->generate());

		$user->field('name')->metadata('gql::resolver', 'user.name.v2');
		$generator->replaceRegistry($this->definitions->build());
		$schema2 = $generator->generate();
		$this->assertNotSame($schema1, $schema2);

		$user->hasMany('posts')->metadata('gql::resolver', 'user.posts.v2');
		$generator->replaceRegistry($this->definitions->build());
		$schema3 = $generator->generate();
		$this->assertNotSame($schema2, $schema3);
	}

	public function testCollectionResolverOverrideIdChangesInvalidateTheCachedSchema(): void
	{
		$user = $this->definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->nullable(true)->end();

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

		$generator = new SwappableCachedGraphQLRegistryGenerator($this->definitions->build(), overrides: $overrides);

		$cases = [
			['gql::resolver::findAll', 'user.findAll.v1', 'user.findAll.v2'],
			['gql::resolver::findById', 'user.findById.v1', 'user.findById.v2'],
			['gql::resolver::create', 'user.create.v1', 'user.create.v2'],
			['gql::resolver::update', 'user.update.v1', 'user.update.v2'],
			['gql::resolver::delete', 'user.delete.v1', 'user.delete.v2'],
		];

		foreach ($cases as [$metadataKey, $v1, $v2]) {
			$user->metadata($metadataKey, $v1);
			$generator->replaceRegistry($this->definitions->build());
			$schema1 = $generator->generate();
			$this->assertSame($schema1, $generator->generate(), "Stable {$metadataKey} must hit cache.");

			$user->metadata($metadataKey, $v2);
			$generator->replaceRegistry($this->definitions->build());
			$schema2 = $generator->generate();
			$this->assertNotSame($schema1, $schema2, "Changing {$metadataKey} must invalidate cache.");
		}
	}

	public function testUpdatingRuntimeOverridesInvalidatesTheCachedSchema(): void
	{
		$this->definitions->collection('post')->primaryKey('id')
			->field('id', 'int')->end()
			->field('rating', 'string')->metadata('gql::type', 'post.rating')->end();

		$generator = (new CachedGraphQLRegistryGenerator($this->definitions->build()))
			->registerType('post.rating', Type::int());

		$first = $generator->generate();

		$generator->registerType('post.rating', Type::float());
		$second = $generator->generate();
		$this->assertNotSame($first, $second);
		// Deliberately defer the first schema's lookup until after regeneration.
		$this->assertSame(Type::int(), $first->getType('Post')->getField('rating')->getType());
		$this->assertSame(Type::float(), $second->getType('Post')->getField('rating')->getType());
	}

	public function testWarmRestoredRegistryPreservesCacheableGraphQLOverrides(): void
	{
		$this->definitions->collection('account')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')
				->metadata('gql::type', 'Email!')
				->metadata('gql::inputType', 'Email')
				->end()
			->field('display_name', 'string')->nullable(true)
				->metadata('gql::resolver', 'account.display_name')
				->end()
			->metadata('gql::resolver::findAll', 'account.findAll')
			->end();

		$warmRegistry = Registry::fromArray($this->definitions->build()->toArray());
		$overrides = (new GraphQLOverrides())
			->registerType('Email', Type::string())
			->registerResolver('account.display_name', static fn (object $source): string => (string) $source->email)
			->registerResolver('account.findAll', static fn (): array => ['items' => [], 'totalCount' => 0]);

		$generator = new CachedGraphQLRegistryGenerator($warmRegistry, overrides: $overrides);
		$schema = $generator->generate();
		$schema->assertValid();

		$this->assertSame($schema, $generator->generate());
		$this->assertSame('Email', $warmRegistry->getCollection('account')?->getField('email')?->getMetadata('gql::inputType'));
		$this->assertSame('account.findAll', $warmRegistry->getCollection('account')?->getMetadata('gql::resolver::findAll'));
	}

	public function testInvalidMetadataOverrideFailsClearlyBeforeSerialization(): void
	{
		$this->definitions->collection('post')->primaryKey('id')
			->field('id', 'int')->end()
			->field('rating', 'string')->metadata('gql::type', 123)->end();

		$generator = new CachedGraphQLRegistryGenerator($this->definitions->build());

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("GraphQL metadata 'gql::type' on field 'post.rating' must be a non-empty string override identifier");
		$generator->generate();
	}

	public function testClosureMetadataOverrideIsRejected(): void
	{
		$this->expectException(InvalidDefinitionDataException::class);

		$this->definitions->collection('post')->primaryKey('id')
			->field('id', 'int')->end()
			->field('rating', 'string')->metadata('gql::type', static fn (): Type => Type::int())->end();
	}
}

final class SwappableCachedGraphQLRegistryGenerator extends CachedGraphQLRegistryGenerator
{
	public function replaceRegistry(Registry $registry): void
	{
		$this->ormRegistry = $registry;
	}
}
