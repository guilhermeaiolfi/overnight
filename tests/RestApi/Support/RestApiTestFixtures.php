<?php

declare(strict_types=1);

namespace Tests\ON\RestApi\Support;

use InvalidArgumentException;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway as DataConversionGateway;
use ON\Data\Mapper\Exception\ConversionException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Mapping;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\RestApi\Action\Directus\BatchDeleteAction;
use ON\RestApi\Action\Directus\BatchUpdateAction;
use ON\RestApi\Action\Directus\CreateAction;
use ON\RestApi\Action\Directus\DeleteAction;
use ON\RestApi\Action\Directus\FilesAction;
use ON\RestApi\Action\Directus\GetAction;
use ON\RestApi\Action\Directus\ListAction;
use ON\RestApi\Action\Directus\PerformAction;
use ON\RestApi\Action\Directus\UpdateAction;
use ON\RestApi\Action\RestActionRouter;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\Middleware\RestMiddleware;
use ON\RestApi\Mutation\DirectusMutationBinder;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\Mutation\MutationSchemaFactory;
use ON\RestApi\Mutation\Payload\DirectusPayloadParser;
use ON\RestApi\Query\Parser\DirectusQueryParser;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\PrimaryKey;
use ON\RestApi\Support\RegistrySupportTrait;
use ON\RestApi\Support\RestIdentityResolver;
use ON\Validation\CollectionValidator;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

trait RestApiTestFixtures
{
	protected ?DataConversionGateway $conversionGateway = null;

	protected function noopEventDispatcher(): EventDispatcherInterface
	{
		return new class () implements EventDispatcherInterface {
			public function dispatch(object $event): object
			{
				return $event;
			}
		};
	}

	protected function allowAllCollections(Definitions $definitions): void
	{
		foreach ($definitions->getCollections() as $collection) {
			$raw = $collection->exportDefinition();
			if (($raw['values']['pendingPolicy'] ?? null) === null && $collection->getMetadata(DefinitionMetadata::POLICY) === null) {
				$collection->policy(AllowAllPolicy::class);
			}
		}
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function buildRegistry(Definitions $definitions, array $services = [], bool $allowAll = true): Registry
	{
		if ($allowAll) {
			$this->allowAllCollections($definitions);
		}

		return $definitions->build(new ContainerServiceResolver($this->createServiceContainer($services)));
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function resolveRegistry(Registry|Definitions $registry, array $services = [], bool $allowAll = true): Registry
	{
		return $registry instanceof Definitions
			? $this->buildRegistry($registry, $services, $allowAll)
			: $registry;
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function createServiceContainer(array $services = []): ContainerInterface
	{
		return new class ($services) implements ContainerInterface {
			/** @var array<string, object> */
			private array $instances;

			/** @param array<string, object> $services */
			public function __construct(array $services)
			{
				$this->instances = $services;
			}

			public function get(string $id): mixed
			{
				if (isset($this->instances[$id])) {
					return $this->instances[$id];
				}
				if (class_exists($id)) {
					return $this->instances[$id] = new $id();
				}

				throw new RuntimeException("Unknown service {$id}.");
			}

			public function has(string $id): bool
			{
				return isset($this->instances[$id]) || class_exists($id);
			}
		};
	}

	protected function createUserCollection(Definitions $definitions): void
	{
		$definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('name', 'string')->type('string')->nullable(true)->end()
			->field('email', 'string')->type('string')->nullable(true)->end()
			->field('password', 'string')->type('string')->hidden(true)->nullable(true)->end()
			->end();
	}

	protected function createPostCollection(Definitions $definitions): void
	{
		$definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('user_id', 'int')->type('int')->nullable(false)->end()
			->field('title', 'string')->type('string')->nullable(true)->end()
			->field('content', 'text')->type('text')->nullable(true)->end()
			->field('status', 'string')->type('string')->nullable(true)->end()
			->field('created_at', 'datetime')->type('datetime')->nullable(true)->end()
			->end();
	}

	protected function createCommentCollection(Definitions $definitions): void
	{
		$definitions->collection('comment')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('post_id', 'int')->type('int')->nullable(false)->end()
			->field('body', 'string')->type('string')->nullable(true)->end()
			->field('author', 'string')->type('string')->nullable(true)->end()
			->end();
	}

	protected function createTagCollection(Definitions $definitions): void
	{
		$definitions->collection('tag')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('name', 'string')->type('string')->nullable(true)->end()
			->end();
	}

	protected function createProfileCollection(Definitions $definitions): void
	{
		$definitions->collection('profile')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('displayName', 'string')->type('string')->column('display_name')->nullable(true)->end()
			->end();
	}

	protected function createFullSchema(Definitions $definitions): void
	{
		$this->createTagCollection($definitions);

		$definitions->collection('post_tag')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->type('int')->nullable(false)->end()
			->field('tag_id', 'int')->type('int')->nullable(false)->end()
			->end();

		$this->createCommentCollection($definitions);

		$postCollection = $definitions->collection('post');
		$postCollection->primaryKey('id');
		$postCollection->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end();
		$postCollection->field('user_id', 'int')->type('int')->nullable(false)->end();
		$postCollection->field('title', 'string')->type('string')->nullable(true)->end();
		$postCollection->field('content', 'text')->type('text')->nullable(true)->end();
		$postCollection->field('status', 'string')->type('string')->nullable(true)->end();
		$postCollection->field('created_at', 'datetime')->type('datetime')->nullable(true)->end();

		$postCollection->hasMany('comments', 'comment')
			->innerKey('id')
			->outerKey('post_id')
			->end();

		$postCollection->belongsTo('author', 'user')
			->innerKey('user_id')
			->outerKey('id');

		$postCollection->relation('tags', M2MRelation::class)
			->collection('tag')
			->innerKey('id')
			->outerKey('id')
			->through('post_tag')
				->innerKey('post_id')
				->outerKey('tag_id')
				->end()
			->end();

		$userCollection = $definitions->collection('user');
		$userCollection->primaryKey('id');
		$userCollection->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end();
		$userCollection->field('name', 'string')->type('string')->nullable(true)->end();
		$userCollection->field('email', 'string')->type('string')->nullable(true)->end();
		$userCollection->field('password', 'string')->type('string')->hidden(true)->nullable(true)->end();

		$userCollection->hasMany('posts', 'post')
			->innerKey('id')
			->outerKey('user_id')
			->end();
	}

	protected function createTestDatabase(): PdoSqliteTestDatabase
	{
		return new PdoSqliteTestDatabase([
			'user' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'name' => 'TEXT',
					'email' => 'TEXT',
					'password' => 'TEXT',
				],
				'rows' => [
					['id' => 1, 'name' => 'John', 'email' => 'john@test.com', 'password' => 'secret1'],
					['id' => 2, 'name' => 'Jane', 'email' => 'jane@test.com', 'password' => 'secret2'],
				],
			],
			'post' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'user_id' => 'INTEGER NOT NULL',
					'title' => 'TEXT',
					'content' => 'TEXT',
					'status' => 'TEXT',
					'created_at' => 'TEXT',
				],
				'rows' => [
					['id' => 1, 'user_id' => 1, 'title' => 'PHP Tips', 'content' => 'Learn PHP', 'status' => 'published', 'created_at' => '2025-01-10 10:00:00'],
					['id' => 2, 'user_id' => 1, 'title' => 'Draft Post', 'content' => 'WIP', 'status' => 'draft', 'created_at' => '2025-02-11 10:00:00'],
					['id' => 3, 'user_id' => 2, 'title' => 'GraphQL Guide', 'content' => 'Learn GraphQL', 'status' => 'published', 'created_at' => '2026-01-12 10:00:00'],
				],
			],
		]);
	}

	protected function createFullDatabase(): PdoSqliteTestDatabase
	{
		return new PdoSqliteTestDatabase([
			'user' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'name' => 'TEXT',
					'email' => 'TEXT',
					'password' => 'TEXT',
				],
				'rows' => [
					['id' => 1, 'name' => 'John', 'email' => 'john@test.com', 'password' => 'secret1'],
					['id' => 2, 'name' => 'Jane', 'email' => 'jane@test.com', 'password' => 'secret2'],
					['id' => 3, 'name' => 'Bob', 'email' => 'bob@test.com', 'password' => 'secret3'],
				],
			],
			'post' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'user_id' => 'INTEGER NOT NULL',
					'title' => 'TEXT',
					'content' => 'TEXT',
					'status' => 'TEXT',
					'created_at' => 'TEXT',
				],
				'rows' => [
					['id' => 1, 'user_id' => 1, 'title' => 'PHP Tips', 'content' => 'Learn PHP', 'status' => 'published', 'created_at' => '2025-01-10 10:00:00'],
					['id' => 2, 'user_id' => 1, 'title' => 'Draft Post', 'content' => 'WIP', 'status' => 'draft', 'created_at' => '2025-02-11 10:00:00'],
					['id' => 3, 'user_id' => 2, 'title' => 'GraphQL Guide', 'content' => 'Learn GraphQL', 'status' => 'published', 'created_at' => '2026-01-12 10:00:00'],
				],
			],
			'comment' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'post_id' => 'INTEGER NOT NULL',
					'body' => 'TEXT',
					'author' => 'TEXT',
				],
				'rows' => [
					['id' => 1, 'post_id' => 1, 'body' => 'Great tips!', 'author' => 'Alice'],
					['id' => 2, 'post_id' => 1, 'body' => 'Very helpful', 'author' => 'Bob'],
					['id' => 3, 'post_id' => 3, 'body' => 'Nice guide', 'author' => 'John'],
				],
			],
			'tag' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'name' => 'TEXT',
				],
				'rows' => [
					['id' => 1, 'name' => 'PHP'],
					['id' => 2, 'name' => 'GraphQL'],
					['id' => 3, 'name' => 'REST'],
				],
			],
			'post_tag' => [
				'columns' => [
					'post_id' => 'INTEGER NOT NULL',
					'tag_id' => 'INTEGER NOT NULL',
				],
				'rows' => [
					['post_id' => 1, 'tag_id' => 1],
					['post_id' => 1, 'tag_id' => 2],
					['post_id' => 3, 'tag_id' => 2],
					['post_id' => 3, 'tag_id' => 3],
				],
			],
		]);
	}

	protected function createProfileDatabase(): PdoSqliteTestDatabase
	{
		return new PdoSqliteTestDatabase([
			'profile' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'display_name' => 'TEXT',
				],
				'rows' => [
					['id' => 1, 'display_name' => 'Alice'],
					['id' => 2, 'display_name' => 'Bob'],
				],
			],
		]);
	}

	protected function createItems(Registry|Definitions $registry, PdoSqliteTestDatabase $db): DataRuntime
	{
		return $this->createDataRuntime($db);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function findRow(DataRuntime $runtime, CollectionInterface $collection, Key|int|string $identity): ?array
	{
		$key = $identity instanceof Key ? $identity : PrimaryKey::of($collection)->getValue($identity);

		return (new MutationSchemaFactory($runtime))->findByIdentity($collection, $key);
	}

	protected function createQueryParser(?PdoSqliteTestDatabase $db = null): DirectusQueryParser
	{
		$db ??= new PdoSqliteTestDatabase();

		return new DirectusQueryParser($this->createDataRuntime($db));
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function createDataRuntime(PdoSqliteTestDatabase $db, array $services = [], ?BehaviorResolver $behaviors = null): DataRuntime
	{
		$gateway = DataConversionGateway::createDefault();
		$this->conversionGateway = $gateway;
		Mapping::setDefaultGateway($gateway);
		$resolver = new ContainerServiceResolver($this->createServiceContainer($services));
		$behaviors ??= new BehaviorResolver($resolver);

		return (new SqlRuntimeFactory())->create(
			$db->connection(),
			$gateway,
		)->withServices($resolver)->withBehaviors($behaviors);
	}

	protected function ensureConversionGateway(): void
	{
		$gateway = $this->conversionGateway ?? DataConversionGateway::createDefault();
		$this->conversionGateway = $gateway;
		Mapping::setDefaultGateway($gateway);
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function createMutationCoordinator(
		Registry|Definitions $registry,
		DataRuntime $runtime,
		?RestApiConfig $config = null,
		array $services = [],
		bool $allowAll = true,
	): MutationCoordinator {
		$this->resolveRegistry($registry, $services, $allowAll);
		$config ??= new RestApiConfig(['databaseType' => 'sqlite']);
		$resolver = new ContainerServiceResolver($this->createServiceContainer($services));
		$runtime = $runtime->withServices($resolver);
		$policies = new PolicyResolver($resolver);
		$validator = new CollectionValidator(
			$config->get('validationMessages', []),
			$config->get('validationLang', 'en'),
		);

		return new MutationCoordinator(
			new DirectusMutationBinder($runtime),
			new DirectusPayloadParser(),
			$runtime,
			new PolicyGate($policies),
			$policies,
			new ExecutedWriteValidator($validator),
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function createDirectusReadActions(
		Registry|Definitions $registry,
		PdoSqliteTestDatabase $db,
		?RestApiConfig $config = null,
		array $services = [],
		bool $allowAll = true,
	): object {
		$registry = $this->resolveRegistry($registry, $services, $allowAll);
		$config ??= new RestApiConfig(['databaseType' => 'sqlite']);
		$resolver = new ContainerServiceResolver($this->createServiceContainer($services));
		$runtime = $this->createDataRuntime($db, $services);
		$policies = new PolicyResolver($resolver);

		return new class ($registry, $runtime, $config, $policies) {
			public function __construct(
				private Registry $registry,
				private DataRuntime $runtime,
				private RestApiConfig $config,
				private PolicyResolver $policies,
			) {
			}

			public function list(CollectionInterface $collection, array $query = [], string $output = PhpRepresentation::class, mixed $user = null): array
			{
				return $this->listAction()(
					['collection' => $collection->getName()],
					['query' => $query],
					['output' => $output, 'user' => $user],
				);
			}

			public function get(
				CollectionInterface $collection,
				Key|string $identity,
				?array $query = null,
				string $output = PhpRepresentation::class,
				mixed $user = null,
			): ?array {
				try {
					$response = $this->getAction()(
						['collection' => $collection->getName(), 'id' => $identity instanceof Key ? PrimaryKey::of($collection)->toUrlId($identity) : (string) $identity],
						['query' => $query ?? []],
						['output' => $output, 'user' => $user],
					);
				} catch (RestApiError $error) {
					if ($error->getHttpStatus() === 404) {
						return null;
					}

					throw $error;
				}

				return $response['data'] ?? null;
			}

			public function aggregate(CollectionInterface $collection, array $query = [], mixed $user = null): array
			{
				$response = $this->listAction()(
					['collection' => $collection->getName()],
					['query' => $query],
					['user' => $user],
				);

				return $response['data'] ?? [];
			}

			private function listAction(): ListAction
			{
				return new ListAction(
					$this->registry,
					$this->runtime,
					$this->config,
					$this->policies,
					new RestIdentityResolver(),
				);
			}

			private function getAction(): GetAction
			{
				return new GetAction(
					$this->registry,
					$this->runtime,
					$this->config,
					$this->policies,
					new RestIdentityResolver(),
				);
			}
		};
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function createDirectusOperations(
		Registry|Definitions $registry,
		DataRuntime $runtime,
		?EventDispatcherInterface $eventDispatcher = null,
		?RestApiConfig $config = null,
		array $services = [],
		bool $allowAll = true,
	): object {
		$registry = $this->resolveRegistry($registry, $services, $allowAll);
		$config ??= new RestApiConfig(['databaseType' => 'sqlite']);
		$this->ensureConversionGateway();
		$resolver = new ContainerServiceResolver($this->createServiceContainer($services));
		$runtime = $runtime->withServices($resolver);
		$policies = new PolicyResolver($resolver);
		$authorization = new PolicyGate($policies);

		return new class (
			$registry,
			$runtime,
			$config,
			$authorization,
			$policies,
		) {
			use RegistrySupportTrait;

			public function __construct(
				private Registry $registry,
				private DataRuntime $runtime,
				private RestApiConfig $config,
				private PolicyGate $authorization,
				private PolicyResolver $policies,
			) {
			}

			public function getCollection(string|CollectionInterface $collectionName): CollectionInterface
			{
				return $this->getCollectionOrThrow($this->registry, $collectionName);
			}

			public function getCollections(): array
			{
				return $this->registry->getCollections();
			}

			public function list(string|CollectionInterface $collection, array $query = [], array $options = []): array
			{
				$collection = $this->getCollection($collection);
				$options = $options + ['output' => PhpRepresentation::class];

				return $this->listAction()(
					['collection' => $collection->getName()],
					['query' => $query],
					$options,
				);
			}

			public function get(
				string|CollectionInterface $collection,
				Key|string $identity,
				?array $query = null,
				array $options = [],
			): ?array {
				$collection = $this->getCollection($collection);
				$identity = PrimaryKey::of($collection)->getValue($identity);
				$options = $options + ['output' => PhpRepresentation::class];

				try {
					$response = $this->getAction()(
						[
							'collection' => $collection->getName(),
							'id' => PrimaryKey::of($collection)->toUrlId($identity),
						],
						['query' => $query ?? []],
						$options,
					);
				} catch (RestApiError $error) {
					if ($error->getHttpStatus() === 404) {
						return null;
					}

					throw $error;
				}

				return $response['data'] ?? null;
			}

			public function aggregate(string|CollectionInterface $collection, array $query = [], array $options = []): array
			{
				$collection = $this->getCollection($collection);
				$options = $options + ['output' => PhpRepresentation::class];
				$response = $this->listAction()(
					['collection' => $collection->getName()],
					['query' => $query],
					$options,
				);

				return $response['data'] ?? [];
			}

			/**
			 * @param array<string, mixed> $input
			 */
			public function create(string|CollectionInterface $collection, array $input, array $options = []): ?array
			{
				$collection = $this->getCollection($collection);
				$options = $options + ['output' => PhpRepresentation::class, 'user' => null];

				return $this->mutations()->create(
					$collection,
					$input,
					[],
					$options['user'],
					$options['output'],
				);
			}

			/**
			 * @param array<string, mixed> $input
			 */
			public function update(
				string|CollectionInterface $collection,
				Key|string $identity,
				array $input,
				array $options = [],
			): ?array {
				$collection = $this->getCollection($collection);
				$identity = PrimaryKey::of($collection)->getValue($identity);
				$options = $options + ['output' => PhpRepresentation::class, 'user' => null];

				return $this->mutations()->update(
					$collection,
					$identity,
					$input,
					[],
					$options['user'],
					$options['output'],
				);
			}

			/**
			 * @param list<array<string, mixed>> $items
			 * @return list<array<string, mixed>|null>
			 */
			public function batchUpdate(
				string|CollectionInterface $collection,
				array $items,
				array $options = [],
			): array {
				$collection = $this->getCollection($collection);
				$primaryKey = PrimaryKey::of($collection);
				$options = $options + ['output' => PhpRepresentation::class, 'user' => null];
				$batch = [];
				foreach ($items as $item) {
					$identity = $primaryKey->extractFromInput($item);
					$batch[] = [
						'identity' => $identity ?? throw new InvalidArgumentException('Batch update item requires primary key.'),
						'input' => $primaryKey->withoutFields($item),
					];
				}

				return $this->mutations()->batchUpdate(
					$collection,
					$batch,
					$options['user'],
					$options['output'],
				);
			}

			public function delete(
				string|CollectionInterface $collection,
				Key|string $identity,
				array $options = [],
			): bool {
				$collection = $this->getCollection($collection);
				$identity = PrimaryKey::of($collection)->getValue($identity);
				$options = $options + ['user' => null];

				return $this->mutations()->delete(
					$collection,
					$identity,
					$options['user'],
				);
			}

			private function mutations(): MutationCoordinator
			{
				$validator = new CollectionValidator(
					$this->config->get('validationMessages', []),
					$this->config->get('validationLang', 'en'),
				);

				return new MutationCoordinator(
					new DirectusMutationBinder($this->runtime),
					new DirectusPayloadParser(),
					$this->runtime,
					$this->authorization,
					$this->policies,
					new ExecutedWriteValidator($validator),
				);
			}

			public function serialize(CollectionInterface $collection, array $phpRow): array
			{
				return map($phpRow)
					->args($collection)
					->from(PhpRepresentation::class)
					->as(WireRepresentation::class)
					->to([]);
			}

			private function listAction(): ListAction
			{
				return new ListAction(
					$this->registry,
					$this->runtime,
					$this->config,
					$this->policies,
					new RestIdentityResolver(),
				);
			}

			private function getAction(): GetAction
			{
				return new GetAction(
					$this->registry,
					$this->runtime,
					$this->config,
					$this->policies,
					new RestIdentityResolver(),
				);
			}

			public function unserialize(CollectionInterface $collection, string|array $payload): array
			{
				if (is_string($payload)) {
					if ($payload === '') {
						return [];
					}

					$payload = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
					if (! is_array($payload)) {
						throw RestApiError::invalidJson();
					}
				}

				try {
					return map($payload)
						->args($collection)
						->from(WireRepresentation::class)
						->as(PhpRepresentation::class)
						->to([]);
				} catch (ConversionException $e) {
					throw RestApiError::validationFailed([
						'_root' => [$e->getMessage()],
					]);
				}
			}
		};
	}

	/**
	 * @param array<string, object> $services
	 */
	protected function createRestMiddleware(
		Registry|Definitions $registry,
		DataRuntime $runtime,
		array $options = ['endpointUri' => '/items'],
		?EventDispatcherInterface $eventDispatcher = null,
		array $services = [],
		bool $allowAll = true,
	): RestMiddleware {
		$registry = $this->resolveRegistry($registry, $services, $allowAll);
		$config = new RestApiConfig($options);
		$config
			->addAction('directus.list', 'GET', '{collection}', ListAction::class)
			->addAction('directus.get', 'GET', '{collection}/{id}', GetAction::class)
			->addAction('directus.files', 'POST', 'files', FilesAction::class)
			->addAction('directus.create', 'POST', '{collection}', CreateAction::class)
			->addAction('directus.update', 'PATCH', '{collection}/{id}', UpdateAction::class)
			->addAction('directus.update-post', 'POST', '{collection}/{id}', UpdateAction::class)
			->addAction('directus.batch-update', 'PATCH', '{collection}', BatchUpdateAction::class)
			->addAction('directus.delete', 'DELETE', '{collection}/{id}', DeleteAction::class)
			->addAction('directus.batch-delete', 'DELETE', '{collection}', BatchDeleteAction::class);

		$eventDispatcher ??= $this->noopEventDispatcher();
		$this->ensureConversionGateway();
		$resolver = new ContainerServiceResolver($this->createServiceContainer($services));
		$runtime = $runtime->withServices($resolver);
		$policies = new PolicyResolver($resolver);
		$authorization = new PolicyGate($policies);
		$identity = new RestIdentityResolver();

		$container = new class (
			$registry,
			$runtime,
			$config,
			$authorization,
			$policies,
			$identity,
		) implements ContainerInterface {
			public function __construct(
				private Registry $registry,
				private DataRuntime $runtime,
				private RestApiConfig $config,
				private PolicyGate $authorization,
				private PolicyResolver $policies,
				private RestIdentityResolver $identity,
			) {
			}

			public function get(string $id): mixed
			{
				return match ($id) {
					ListAction::class => new ListAction(
						$this->registry,
						$this->runtime,
						$this->config,
						$this->policies,
						$this->identity,
					),
					GetAction::class => new GetAction(
						$this->registry,
						$this->runtime,
						$this->config,
						$this->policies,
						$this->identity,
					),
					PerformAction::class => new PerformAction(
						$this->registry,
						$this->runtime->getBehaviors(),
						$this->get(ListAction::class),
						$this->get(GetAction::class),
						$this->mutations(),
						$this->identity,
					),
					FilesAction::class => new FilesAction(
						$this->registry,
						$this->mutations(),
						$this->config,
						$this->identity,
					),
					CreateAction::class => new CreateAction(
						$this->registry,
						$this->mutations(),
						$this->config,
						$this->identity,
					),
					UpdateAction::class => new UpdateAction(
						$this->registry,
						$this->mutations(),
						$this->config,
						$this->identity,
					),
					BatchUpdateAction::class => new BatchUpdateAction(
						$this->registry,
						$this->mutations(),
						$this->config,
						$this->identity,
					),
					DeleteAction::class => new DeleteAction(
						$this->registry,
						$this->mutations(),
						$this->identity,
					),
					BatchDeleteAction::class => new BatchDeleteAction(
						$this->registry,
						$this->mutations(),
						$this->config,
						$this->identity,
					),
					default => throw new RuntimeException("Unknown service {$id}."),
				};
			}

			private function mutations(): MutationCoordinator
			{
				$validator = new CollectionValidator(
					$this->config->get('validationMessages', []),
					$this->config->get('validationLang', 'en'),
				);

				return new MutationCoordinator(
					new DirectusMutationBinder($this->runtime),
					new DirectusPayloadParser(),
					$this->runtime,
					$this->authorization,
					$this->policies,
					new ExecutedWriteValidator($validator),
				);
			}

			public function has(string $id): bool
			{
				return in_array($id, [
					ListAction::class,
					GetAction::class,
					PerformAction::class,
					FilesAction::class,
					CreateAction::class,
					UpdateAction::class,
					BatchUpdateAction::class,
					DeleteAction::class,
					BatchDeleteAction::class,
				], true);
			}
		};

		return new RestMiddleware(
			new RestActionRouter($config->get('actions', [])),
			static function (string $action, array $params = [], mixed $payload = null, ?array $options = null) use ($container): mixed {
				return $container->get($action)($params, $payload, $options);
			},
			$options,
			$eventDispatcher,
		);
	}

	/**
	 * Pass-through helper: returns the Directus input payload as-is.
	 *
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $files
	 * @param 'create'|'update'|'upsert' $mode
	 * @return array<string, mixed>
	 */
	protected function m(
		Registry|Definitions $registry,
		DataRuntime $runtime,
		CollectionInterface|string $collection,
		array $input,
		string $mode = 'create',
		Key|string|null $id = null,
		array $files = [],
	): array {
		return $input;
	}
}
