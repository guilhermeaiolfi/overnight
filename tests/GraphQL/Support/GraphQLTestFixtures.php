<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL\Support;

use ON\Auth\AllowAllPolicy;
use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Mapper\ConversionGateway;
use ON\DataIntegration\BehaviorCompiler;
use ON\DataIntegration\BehaviorResolver;
use ON\DataIntegration\Container\DataRuntimeFactory;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DataIntegration\QueryScopePlanner;
use ON\GraphQL\GraphQLRegistryGenerator;
use ON\GraphQL\Resolver\SqlResolver;
use ON\Validation\CollectionValidator;
use Psr\Container\ContainerInterface;
use RuntimeException;

trait GraphQLTestFixtures
{
	protected function createUserCollection(Registry $registry): void
	{
		$registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('name', 'string')->type('string')->nullable(true)->end()
			->field('email', 'string')->type('string')->nullable(true)->end()
			->end();
	}

	protected function createPostCollection(Registry $registry): void
	{
		$registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('user_id', 'int')->type('int')->nullable(false)->end()
			->field('title', 'string')->type('string')->nullable(true)->end()
			->end();
	}

	protected function createUserWithPostsRelation(Registry $registry): void
	{
		$this->createPostCollection($registry);

		$userCollection = $registry->collection('user');
		$userCollection->primaryKey('id');
		$userCollection->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end();
		$userCollection->field('name', 'string')->type('string')->nullable(true)->end();
		$userCollection->relation('posts', HasManyRelation::class)
			->collection('post')
			->innerKey('id')
			->outerKey('user_id')
			->end();
	}

	protected function createFullSchema(Registry $registry): void
	{
		$registry->collection('comment')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('post_id', 'int')->type('int')->nullable(false)->end()
			->field('body', 'string')->type('string')->nullable(true)->end()
			->field('author', 'string')->type('string')->nullable(true)->end()
			->end();

		$postCollection = $registry->collection('post');
		$postCollection->primaryKey('id');
		$postCollection->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end();
		$postCollection->field('user_id', 'int')->type('int')->nullable(false)->end();
		$postCollection->field('title', 'string')->type('string')->nullable(true)->end();
		$postCollection->field('status', 'string')->type('string')->nullable(true)->end();
		$postCollection->relation('comments', HasManyRelation::class)
			->collection('comment')
			->innerKey('id')
			->outerKey('post_id')
			->end();

		$userCollection = $registry->collection('user');
		$userCollection->primaryKey('id');
		$userCollection->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end();
		$userCollection->field('name', 'string')->type('string')->nullable(true)->end();
		$userCollection->field('email', 'string')->type('string')->nullable(true)->end();
		$userCollection->relation('posts', HasManyRelation::class)
			->collection('post')
			->innerKey('id')
			->outerKey('user_id')
			->end();
	}

	protected function createFullDatabase(): SqliteTestDatabase
	{
		return new SqliteTestDatabase([
			'user' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT', 'email' => 'TEXT'],
				'rows' => [
					['id' => 1, 'name' => 'John', 'email' => 'john@test.com'],
					['id' => 2, 'name' => 'Jane', 'email' => 'jane@test.com'],
					['id' => 3, 'name' => 'Bob', 'email' => 'bob@test.com'],
				],
			],
			'post' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'user_id' => 'INTEGER NOT NULL', 'title' => 'TEXT', 'status' => 'TEXT'],
				'rows' => [
					['id' => 1, 'user_id' => 1, 'title' => 'PHP Tips', 'status' => 'published'],
					['id' => 2, 'user_id' => 1, 'title' => 'Draft Post', 'status' => 'draft'],
					['id' => 3, 'user_id' => 2, 'title' => 'GraphQL Guide', 'status' => 'published'],
					['id' => 4, 'user_id' => 3, 'title' => 'Hello World', 'status' => 'published'],
				],
			],
			'comment' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'post_id' => 'INTEGER NOT NULL', 'body' => 'TEXT', 'author' => 'TEXT'],
				'rows' => [
					['id' => 1, 'post_id' => 1, 'body' => 'Great tips!', 'author' => 'Alice'],
					['id' => 2, 'post_id' => 1, 'body' => 'Very helpful', 'author' => 'Bob'],
					['id' => 3, 'post_id' => 3, 'body' => 'Nice guide', 'author' => 'John'],
					['id' => 4, 'post_id' => 4, 'body' => 'Welcome!', 'author' => 'Jane'],
					['id' => 5, 'post_id' => 4, 'body' => 'Good start', 'author' => 'Alice'],
				],
			],
		]);
	}

	protected function createTestDatabase(): SqliteTestDatabase
	{
		return new SqliteTestDatabase([
			'user' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT', 'email' => 'TEXT'],
				'rows' => [
					['id' => 1, 'name' => 'John', 'email' => 'john@test.com'],
					['id' => 2, 'name' => 'Jane', 'email' => 'jane@test.com'],
				],
			],
			'post' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'user_id' => 'INTEGER NOT NULL', 'title' => 'TEXT', 'content' => 'TEXT'],
				'rows' => [
					['id' => 1, 'user_id' => 1, 'title' => 'Post 1', 'content' => 'Content 1'],
					['id' => 2, 'user_id' => 1, 'title' => 'Post 2', 'content' => 'Content 2'],
					['id' => 3, 'user_id' => 2, 'title' => 'Post 3', 'content' => 'Content 3'],
				],
			],
		]);
	}

	protected function allowAllCollections(Registry $registry, ?ContainerInterface $container = null): void
	{
		$hooks = new BehaviorCompiler();
		foreach ($registry->getCollections() as $collection) {
			if ($collection->metadata('overnight.policy') === null) {
				$hooks->collection($collection->getName())->policy(AllowAllPolicy::class);
			}
		}
		$hooks->compile($registry, $container ?? $this->createTestContainer());
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function createTestContainer(array $services = []): ContainerInterface
	{
		return new class ($services) implements ContainerInterface {
			/** @param array<string, object> $services */
			public function __construct(private array $services)
			{
			}

			public function get(string $id): mixed
			{
				if (isset($this->services[$id])) {
					return $this->services[$id];
				}
				if (class_exists($id)) {
					return $this->services[$id] = new $id();
				}

				throw new RuntimeException("Service '{$id}' not found in test container.");
			}

			public function has(string $id): bool
			{
				return isset($this->services[$id]) || class_exists($id);
			}
		};
	}

	protected function createDataRuntime(SqliteTestDatabase $database): DataRuntime
	{
		return (new SqlRuntimeFactory())->create(
			DataRuntimeFactory::connectionFromDatabase($database),
			ConversionGateway::createDefault(),
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function createSqlResolver(
		Registry $registry,
		SqliteTestDatabase $database,
		?CollectionValidator $validator = null,
		array $services = [],
		bool $allowAllByDefault = true,
	): SqlResolver {
		if ($allowAllByDefault) {
			$this->allowAllCollections($registry);
		}
		$runtime = $this->createDataRuntime($database);
		$container = $this->createTestContainer($services + [DataRuntime::class => $runtime]);
		$policies = new PolicyResolver($container);
		$behaviors = new BehaviorResolver($container);

		return new SqlResolver(
			$registry,
			$runtime,
			new PolicyGate($policies),
			$policies,
			$behaviors,
			new QueryScopePlanner($behaviors, $policies),
			new ExecutedWriteValidator($validator ?? new CollectionValidator()),
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function createGenerator(
		Registry $registry,
		?SqliteTestDatabase $database = null,
		?CollectionValidator $validator = null,
		array $services = [],
		bool $allowAllByDefault = true,
	): GraphQLRegistryGenerator {
		if ($allowAllByDefault) {
			$this->allowAllCollections($registry);
		}
		$runtime = $database !== null ? $this->createDataRuntime($database) : null;
		$container = $this->createTestContainer(
			$services + ($runtime !== null ? [DataRuntime::class => $runtime] : [])
		);
		$policies = new PolicyResolver($container);
		$authorization = new PolicyGate($policies);
		$behaviors = new BehaviorResolver($container);
		$resolver = $runtime !== null
			? new SqlResolver(
				$registry,
				$runtime,
				$authorization,
				$policies,
				$behaviors,
				new QueryScopePlanner($behaviors, $policies),
				new ExecutedWriteValidator($validator ?? new CollectionValidator()),
			)
			: null;

		return new GraphQLRegistryGenerator($registry, $resolver, $authorization, $policies, $behaviors);
	}
}
