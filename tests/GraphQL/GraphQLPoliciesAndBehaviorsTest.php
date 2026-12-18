<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL;

use Closure;
use DateTimeImmutable;
use GraphQL\GraphQL;
use InvalidArgumentException;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Stream;
use LogicException;
use ON\Auth\AuthenticationServiceInterface;
use ON\Auth\AuthenticatorInterface;
use ON\Auth\Result;
use ON\Auth\User\StandardUser;
use ON\Data\Behavior\ActorId;
use ON\Data\Behavior\Auditable;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\Blameable;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\SoftDeletePermission;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Behavior\Timestamps;
use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\FieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\GraphQL\Middleware\GraphQLMiddleware;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Tests\ON\GraphQL\Support\GraphQLTestFixtures;
use Tests\ON\GraphQL\Support\SqliteTestDatabase;
use UnitEnum;

enum GraphQLPublishingPermission
{
	case Publish;
	case BrokenPublish;
}

final class GraphQLShortCodeGenerator implements FieldGeneratorInterface
{
	public function getWhen(): int
	{
		return When::INSERT;
	}

	public function generate(CollectionInterface $collection, array $values): mixed
	{
		return 'X';
	}
}

#[RequiresPhpExtension('pdo_sqlite')]
final class GraphQLPoliciesAndBehaviorsTest extends TestCase
{
	use GraphQLTestFixtures;

	public function testDefaultDenyReturnsUnauthenticatedForGuestsAndForbiddenForUsers(): void
	{
		$registry = new Definitions();
		$this->createUserCollection($registry);
		$db = $this->createTestDatabase();
		$schema = $this->createGenerator($registry, $db, allowAllByDefault: false)->generate();

		$queries = [
			'{ user { items { id } totalCount } }',
			'{ user_by_id(id: "1") { id } }',
			'mutation { create_user(input: { name: "A" }) { id } }',
			'mutation { update_user(id: "1", input: { name: "B" }) { id } }',
			'mutation { delete_user(id: "1") { id } }',
		];

		foreach ($queries as $q) {
			$guest = GraphQL::executeQuery($schema, $q)->toArray();
			$this->assertSame('UNAUTHENTICATED', $guest['errors'][0]['extensions']['code'], $q);

			$authed = GraphQL::executeQuery($schema, $q, contextValue: ['user' => new StandardUser(['id' => 1])])->toArray();
			$this->assertSame('FORBIDDEN', $authed['errors'][0]['extensions']['code'], $q);
		}
	}

	public function testReadableAndWritableFieldsDirectivesFragmentsFiltersAndWriteOnlyReload(): void
	{
		$registry = new Definitions();
		$registry->collection('article')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('secret', 'string')->nullable(true)->end()
			->field('internal_flag', 'string')->nullable(true)->end()
			->end();

		$db = new SqliteTestDatabase([
			'article' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'title' => 'TEXT', 'secret' => 'TEXT', 'internal_flag' => 'TEXT'],
				'rows' => [
					['id' => 1, 'title' => 'Public', 'secret' => 'top-secret', 'internal_flag' => 'x'],
				],
			],
		]);

		$policy = new class () extends AbstractPolicy {
			public function list(OperationContext $context): bool
			{
				return $context->user !== null;
			}

			public function get(OperationContext $context): bool
			{
				return $context->user instanceof StandardUser && $context->user->getId() !== 'write-only';
			}

			public function create(OperationContext $context): bool
			{
				return $context->user !== null;
			}

			public function update(OperationContext $context): bool
			{
				return $context->user !== null;
			}

			public function delete(OperationContext $context): bool
			{
				return $context->user !== null;
			}

			public function readableFields(OperationContext $context): array
			{
				return ['id', 'title'];
			}

			public function writableFields(OperationContext $context): array
			{
				return ['title'];
			}
		};

		$registry->collection('article')->policy($policy::class);
		$built = $this->buildRegistry($registry, services: [$policy::class => $policy], allowAllByDefault: false);

		$schema = $this->createGenerator($built, $db, services: [$policy::class => $policy], allowAllByDefault: false)->generate();
		$reader = ['user' => new StandardUser(['id' => 'reader'])];
		$writeOnly = ['user' => new StandardUser(['id' => 'write-only'])];

		// Allowed fields succeed
		$ok = GraphQL::executeQuery($schema, '{ article { items { id title } totalCount } }', contextValue: $reader)->toArray();
		$this->assertArrayNotHasKey('errors', $ok);
		$this->assertSame([['id' => 1, 'title' => 'Public']], $ok['data']['article']['items']);

		// Explicit unreadable field via direct selection, alias, inline fragment, and named fragment all fail FORBIDDEN
		foreach ([
			'{ article { items { id secret } } }',
			'{ article { items { id leaked: secret } } }',
			'{ article { items { ... on Article { secret } } } }',
			'fragment F on Article { secret } query { article { items { ...F } } }',
			'{ article_by_id(id: "1") { id secret } }',
		] as $forbiddenQuery) {
			$res = GraphQL::executeQuery($schema, $forbiddenQuery, contextValue: $reader)->toArray();
			$this->assertSame('FORBIDDEN', $res['errors'][0]['extensions']['code'], $forbiddenQuery);
		}

		// Directive-aware @skip / @include evaluation
		$skipped = GraphQL::executeQuery(
			$schema,
			'query ($hide: Boolean!, $show: Boolean!) { article { items { id title secret @skip(if: $hide) internal_flag @include(if: $show) } } }',
			contextValue: $reader,
			variableValues: ['hide' => true, 'show' => false],
		)->toArray();
		$this->assertArrayNotHasKey('errors', $skipped);
		$this->assertSame([['id' => 1, 'title' => 'Public']], $skipped['data']['article']['items']);

		$included = GraphQL::executeQuery(
			$schema,
			'query ($show: Boolean!) { article { items { id secret @include(if: $show) } } }',
			contextValue: $reader,
			variableValues: ['show' => true],
		)->toArray();
		$this->assertSame('FORBIDDEN', $included['errors'][0]['extensions']['code']);

		// Unreadable filter arg and unreadable sort field are denied
		$badFilter = GraphQL::executeQuery($schema, '{ article(secret: "top-secret") { items { id } } }', contextValue: $reader)->toArray();
		$this->assertSame('FORBIDDEN', $badFilter['errors'][0]['extensions']['code']);

		$badSort = GraphQL::executeQuery($schema, '{ article(sort: "secret") { items { id } } }', contextValue: $reader)->toArray();
		$this->assertSame('FORBIDDEN', $badSort['errors'][0]['extensions']['code']);

		// Unwritable field on create / update is denied
		$badWrite = GraphQL::executeQuery($schema, 'mutation { create_article(input: { title: "X", secret: "no" }) { id } }', contextValue: $reader)->toArray();
		$this->assertSame('FORBIDDEN', $badWrite['errors'][0]['extensions']['code']);

		$badUpdate = GraphQL::executeQuery($schema, 'mutation { update_article(id: "1", input: { secret: "no" }) { id } }', contextValue: $reader)->toArray();
		$this->assertSame('FORBIDDEN', $badUpdate['errors'][0]['extensions']['code']);

		// Authorized reader requesting an unreadable field on mutation return fails FORBIDDEN (after create? Wait: reload checks readableFields!)
		$badReturnField = GraphQL::executeQuery($schema, 'mutation { create_article(input: { title: "Safe" }) { id secret } }', contextValue: $reader)->toArray();
		$this->assertSame('FORBIDDEN', $badReturnField['errors'][0]['extensions']['code']);

		// Write-only caller creates and updates without Action::Get -> returns null while persisting changes
		$woCreate = GraphQL::executeQuery($schema, 'mutation { create_article(input: { title: "WriteOnly" }) { id title } }', contextValue: $writeOnly)->toArray();
		$this->assertArrayNotHasKey('errors', $woCreate);
		$this->assertNull($woCreate['data']['create_article']);
		$this->assertSame(3, (int) $db->getConnection()->query('SELECT COUNT(*) FROM article')->fetchColumn());

		$woDelete = GraphQL::executeQuery($schema, 'mutation { delete_article(id: "1") { id } }', contextValue: $writeOnly)->toArray();
		$this->assertArrayNotHasKey('errors', $woDelete);
		$this->assertNull($woDelete['data']['delete_article']);
		$this->assertSame(2, (int) $db->getConnection()->query('SELECT COUNT(*) FROM article')->fetchColumn());
	}

	public function testCoversMultiLevelScopesFirstOfManyM2MMembershipAndTargetVeto(): void
	{
		$registry = new Definitions();
		$registry->collection('tag')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->field('visible', 'bool')->end()
			->end();

		$registry->collection('post_tag')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->field('active', 'bool')->end()
			->end();

		$registry->collection('comment')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('post_id', 'int')->end()
			->field('body', 'string')->end()
			->field('approved', 'bool')->end()
			->end();

		$post = $registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end()
			->field('published', 'bool')->end()
			->hasMany('comments', 'comment')->innerKey('id')->outerKey('post_id')->end();
		$post->relation('tags', M2MRelation::class)
			->collection('tag')->innerKey('id')->outerKey('id')
			->through('post_tag')->innerKey('post_id')->outerKey('tag_id')->end()
			->end();

		$user = $registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->field('owner_id', 'int')->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->end();
		$user->relation('latest_post', FirstOfManyRelation::class)
			->collection('post')->innerKey('id')->outerKey('user_id')->orderBy(['id' => 'desc'])->end();

		$db = new SqliteTestDatabase([
			'user' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT', 'owner_id' => 'INTEGER'],
				'rows' => [
					['id' => 1, 'name' => 'Alice', 'owner_id' => 10],
					['id' => 2, 'name' => 'Bob', 'owner_id' => 20],
				],
			],
			'post' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'user_id' => 'INTEGER', 'title' => 'TEXT', 'published' => 'INTEGER'],
				'rows' => [
					['id' => 1, 'user_id' => 1, 'title' => 'Old Published', 'published' => 1],
					['id' => 2, 'user_id' => 1, 'title' => 'Newer Published', 'published' => 1],
					['id' => 3, 'user_id' => 1, 'title' => 'Latest Draft', 'published' => 0],
				],
			],
			'comment' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'post_id' => 'INTEGER', 'body' => 'TEXT', 'approved' => 'INTEGER'],
				'rows' => [
					['id' => 1, 'post_id' => 1, 'body' => 'Approved!', 'approved' => 1],
					['id' => 2, 'post_id' => 1, 'body' => 'Spam', 'approved' => 0],
				],
			],
			'tag' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT', 'visible' => 'INTEGER'],
				'rows' => [
					['id' => 1, 'name' => 'php', 'visible' => 1],
					['id' => 2, 'name' => 'hidden-tag', 'visible' => 0],
					['id' => 3, 'name' => 'inactive-link', 'visible' => 1],
				],
			],
			'post_tag' => [
				'columns' => ['post_id' => 'INTEGER', 'tag_id' => 'INTEGER', 'active' => 'INTEGER'],
				'rows' => [
					['post_id' => 1, 'tag_id' => 1, 'active' => 1],
					['post_id' => 1, 'tag_id' => 2, 'active' => 1],
					['post_id' => 1, 'tag_id' => 3, 'active' => 0],
				],
			],
		]);

		// UserPolicy scopes by owner_id and covers posts & latest_post
		$userPolicy = new class () extends AbstractPolicy {
			public function list(OperationContext $context): bool
			{
				return $context->user instanceof StandardUser;
			}

			public function get(OperationContext $context): bool
			{
				return $context->user instanceof StandardUser;
			}

			public function covers(OperationContext $context): array
			{
				return ['posts', 'latest_post'];
			}

			public function scope(mixed $user, ScopeContext $scope): ?Scope
			{
				$id = $user instanceof StandardUser ? $user->getId() : -1;

				return new Scope('owner', static fn (FieldSourceInterface $row) => x()->eq($row->field('owner_id'), $id));
			}
		};

		// PostPolicy denies direct list/get, only reachable via UserPolicy::covers(), scopes to published=1, covers comments & tags
		$postPolicy = new class () extends AbstractPolicy {
			public function before(OperationContext $context): ?bool
			{
				// Explicit veto for user 'vetoed' even when covered by parent
				if ($context->user instanceof StandardUser && $context->user->getId() === 99) {
					return false;
				}

				return null;
			}

			public function covers(OperationContext $context): array
			{
				return ['comments', 'tags'];
			}

			public function scope(mixed $user, ScopeContext $scope): ?Scope
			{
				return new Scope('published', static fn (FieldSourceInterface $row) => x()->eq($row->field('published'), true));
			}
		};

		// CommentPolicy denies direct access (covered by PostPolicy), scopes to approved=1
		$commentPolicy = new class () extends AbstractPolicy {
			public function scope(mixed $user, ScopeContext $scope): ?Scope
			{
				return new Scope('approved', static fn (FieldSourceInterface $row) => x()->eq($row->field('approved'), true));
			}
		};

		// TagPolicy denies direct access (covered by PostPolicy), scopes to visible=1
		$tagPolicy = new class () extends AbstractPolicy {
			public function scope(mixed $user, ScopeContext $scope): ?Scope
			{
				return new Scope('visible', static fn (FieldSourceInterface $row) => x()->eq($row->field('visible'), true));
			}
		};

		// Membership table post_tag policy scopes to active=1 (restricts M2M membership!)
		$postTagPolicy = new class () extends AbstractPolicy {
			public function scope(mixed $user, ScopeContext $scope): ?Scope
			{
				return new Scope('active_link', static fn (FieldSourceInterface $row) => x()->eq($row->field('active'), true));
			}
		};

		$services = [
			$userPolicy::class => $userPolicy,
			$postPolicy::class => $postPolicy,
			$commentPolicy::class => $commentPolicy,
			$tagPolicy::class => $tagPolicy,
			$postTagPolicy::class => $postTagPolicy,
		];
		$registry->collection('user')->policy($userPolicy::class);
		$registry->collection('post')->policy($postPolicy::class);
		$registry->collection('comment')->policy($commentPolicy::class);
		$registry->collection('tag')->policy($tagPolicy::class);
		$registry->collection('post_tag')->policy($postTagPolicy::class);
		$built = $this->buildRegistry($registry, services: $services, allowAllByDefault: false);

		$schema = $this->createGenerator($built, $db, services: $services, allowAllByDefault: false)->generate();
		$ctx = ['user' => new StandardUser(['id' => 10])];

		// Direct post query is denied
		$directPost = GraphQL::executeQuery($schema, '{ post { items { id } } }', contextValue: $ctx)->toArray();
		$this->assertSame('FORBIDDEN', $directPost['errors'][0]['extensions']['code']);

		// Scoped-out user_by_id returns null
		$otherUser = GraphQL::executeQuery($schema, '{ user_by_id(id: "2") { id } }', contextValue: $ctx)->toArray();
		$this->assertArrayNotHasKey('errors', $otherUser);
		$this->assertNull($otherUser['data']['user_by_id']);

		// Multi-level query via covers(): user -> latest_post (pre-ranked excluding draft!) + posts -> comments (approved only) + tags (visible tag AND active post_tag membership only!)
		$query = '{
			user {
				totalCount
				items {
					id
					name
					latest_post { id title }
					posts {
						id
						title
						comments { id body }
						tags { id name }
					}
				}
			}
		}';
		$result = GraphQL::executeQuery($schema, $query, contextValue: $ctx)->toArray();
		$this->assertArrayNotHasKey('errors', $result, json_encode($result));
		$this->assertSame(1, $result['data']['user']['totalCount']);
		$alice = $result['data']['user']['items'][0];
		$this->assertSame('Alice', $alice['name']);
		// Latest draft (id=3) is excluded before ranking -> latest_post is id=2!
		$this->assertSame(['id' => 2, 'title' => 'Newer Published'], $alice['latest_post']);
		$this->assertCount(2, $alice['posts']);
		$this->assertSame([['id' => 1, 'body' => 'Approved!']], $alice['posts'][0]['comments']);
		// Tag 2 is visible=0, Tag 3 has post_tag.active=0 -> only Tag 1 ('php') survives!
		$this->assertSame([['id' => 1, 'name' => 'php']], $alice['posts'][0]['tags']);

		// Target before() veto still blocks even when parent covers() the relation
		$db->getConnection()->exec("INSERT INTO user (id, name, owner_id) VALUES (3, 'Vetoed', 99)");
		$vetoed = GraphQL::executeQuery(
			$schema,
			'{ user { items { id posts { id } } } }',
			contextValue: ['user' => new StandardUser(['id' => 99])],
		)->toArray();
		$this->assertSame('FORBIDDEN', $vetoed['errors'][0]['extensions']['code']);
	}

	public function testAllSixBuiltInBehaviorsAndGenericPermissionOperationsEndToEnd(): void
	{
		$registry = new Definitions();
		$registry->collection('category')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();

		$registry->collection('article')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->validation('required')->end()
			->field('category_id', 'int')->nullable(true)->end()
			->belongsTo('category', 'category')->innerKey('category_id')->outerKey('id')->end()
			->end();

		$currentTenant = 100;
		$tenantResolver = new class ($currentTenant) implements TenantResolverInterface {
			public function __construct(private int &$tenant)
			{
			}

			public function resolve(mixed $user): int|string|null
			{
				return $user === null ? null : $this->tenant;
			}
		};

		$now = new DateTimeImmutable('2026-05-01 10:00:00');
		$clock = new class ($now) extends Clock {
			public function __construct(private DateTimeImmutable &$now)
			{
			}

			public function now(): DateTimeImmutable
			{
				return $this->now;
			}
		};

		$articlePolicy = new class () extends AbstractPolicy {
			public function before(OperationContext $context): ?bool
			{
				return match ($context->permission) {
					SoftDeletePermission::ViewTrashed,
					SoftDeletePermission::Restore,
					SoftDeletePermission::ForceDelete => $context->user instanceof StandardUser && $context->user->getId() === 7,
					default => null,
				};
			}

			public function list(OperationContext $context): bool
			{
				return $context->user !== null;
			}

			public function get(OperationContext $context): bool
			{
				return $context->user !== null;
			}

			public function create(OperationContext $context): bool
			{
				return $context->user !== null;
			}

			public function update(OperationContext $context): bool
			{
				return $context->user !== null;
			}

			public function delete(OperationContext $context): bool
			{
				return $context->user !== null;
			}
		};

		$db = new SqliteTestDatabase([
			'category' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT', 'tenant_id' => 'INTEGER NOT NULL'],
				'rows' => [
					['id' => 1, 'name' => 'Tenant 100 Cat', 'tenant_id' => 100],
					['id' => 2, 'name' => 'Tenant 200 Cat', 'tenant_id' => 200],
				],
			],
			'article' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'title' => 'TEXT NOT NULL',
					'category_id' => 'INTEGER',
					'tenant_id' => 'INTEGER NOT NULL',
					'deleted_at' => 'TEXT',
					'created_at' => 'TEXT NOT NULL',
					'updated_at' => 'TEXT NOT NULL',
					'created_by' => 'INTEGER',
					'updated_by' => 'INTEGER',
					'slug' => 'TEXT NOT NULL',
				],
				'rows' => [],
			],
			'audit_logs' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'collection' => 'TEXT NOT NULL',
					'record_id' => 'TEXT',
					'action' => 'TEXT NOT NULL',
					'actor_id' => 'TEXT',
					'created_at' => 'TEXT NOT NULL',
				],
				'rows' => [],
			],
		]);

		$runtime = $this->createDataRuntime($db);
		$runtimeProvider = new DataRuntimeProvider(static fn (): DataRuntime => $runtime);
		$actorId = new ActorId();

		$services = [
			DataRuntime::class => $runtime,
			TenantResolverInterface::class => $tenantResolver,
			Clock::class => $clock,
			ActorId::class => $actorId,
			$articlePolicy::class => $articlePolicy,
			TenantScoped::class => new TenantScoped($tenantResolver, $runtimeProvider),
			SoftDeletes::class => new SoftDeletes($clock),
			Timestamps::class => new Timestamps($clock),
			Blameable::class => new Blameable($actorId),
			Slug::class => new Slug($runtimeProvider),
			Auditable::class => new Auditable($runtimeProvider, $actorId, $clock),
		];

		$registry->collection('category')
			->policy(AllowAllPolicy::class)
			->use(TenantScoped::class);
		$registry->collection('article')
			->policy($articlePolicy::class)
			->use(TenantScoped::class)
			->use(SoftDeletes::class)
			->use(Timestamps::class)
			->use(Blameable::class)
			->use(Slug::class, ['from' => ['title'], 'uniqueBy' => 'tenant_id'])
			->use(Auditable::class, ['failSilently' => false]);
		$built = $this->buildRegistry($registry, services: $services, allowAllByDefault: false);

		$generator = $this->createGenerator($built, $db, services: $services, allowAllByDefault: false, runtime: $runtime);
		$generator
			->addPermissionOperation('trashed', SoftDeletePermission::ViewTrashed)
			->addPermissionOperation('restore', SoftDeletePermission::Restore)
			->addPermissionOperation('force_delete', SoftDeletePermission::ForceDelete);
		$schema = $generator->generate();

		$currentUser = new StandardUser(['id' => 7]);
		$auth = new class ($currentUser) implements AuthenticationServiceInterface {
			public function __construct(private mixed &$identity)
			{
			}

			public function authenticate(): Result
			{
				throw new LogicException('Not used');
			}

			public function hasIdentity(): bool
			{
				return $this->identity !== null;
			}

			public function getIdentity(): mixed
			{
				return $this->identity;
			}

			public function logout(): void
			{
				$this->identity = null;
			}

			public function getAuthenticator(): ?AuthenticatorInterface
			{
				return null;
			}
		};

		$middleware = new GraphQLMiddleware($schema, auth: $auth);
		$runHttp = function (string $query) use ($middleware): array {
			$stream = new Stream('php://temp', 'w+b');
			$stream->write(json_encode(['query' => $query], JSON_THROW_ON_ERROR));
			$stream->rewind();
			$request = (new ServerRequest())->withMethod('POST')
				->withHeader('Content-Type', 'application/json')
				->withBody($stream);
			$response = $middleware->process($request, $this->createStub(RequestHandlerInterface::class));

			return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
		};

		// 1. Create via GraphQLMiddleware stamps tenant_id, created_at, updated_at, created_by, updated_by, slug & strict audit log
		$created = $runHttp('mutation { create_article(input: { title: "Hello World", category_id: 1 }) { id title slug tenant_id created_by updated_by created_at updated_at } }');
		$this->assertArrayNotHasKey('errors', $created, json_encode($created));
		$art1 = $created['data']['create_article'];
		$this->assertSame('hello-world', $art1['slug']);
		$this->assertSame(100, $art1['tenant_id']);
		$this->assertSame(7, $art1['created_by']);
		$this->assertSame(7, $art1['updated_by']);
		$this->assertNotEmpty($art1['created_at']);

		// 2. Slug collision generates -2
		$created2 = $runHttp('mutation { create_article(input: { title: "Hello World", category_id: 1 }) { id slug } }');
		$this->assertSame('hello-world-2', $created2['data']['create_article']['slug']);

		// 3. Cross-tenant BelongsTo FK rejected by TenantScoped
		$crossTenant = $runHttp('mutation { create_article(input: { title: "Cross", category_id: 2 }) { id } }');
		$this->assertSame('FORBIDDEN', $crossTenant['errors'][0]['extensions']['code']);

		// 4. Conflicting tenant_id and manual slug rejected
		$badTenant = $runHttp('mutation { create_article(input: { title: "Bad", tenant_id: 200 }) { id } }');
		$this->assertSame('FORBIDDEN', $badTenant['errors'][0]['extensions']['code']);

		$badSlug = $runHttp('mutation { create_article(input: { title: "Bad", slug: "custom" }) { id } }');
		$this->assertSame('FORBIDDEN', $badSlug['errors'][0]['extensions']['code']);

		// 5. Update refreshes updated_at, updated_by, and slug; rejects created_at/created_by change
		$now = new DateTimeImmutable('2026-05-01 12:30:00');
		$currentUser = new StandardUser(['id' => 9]);
		$updated = $runHttp('mutation { update_article(id: "1", input: { title: "Renamed" }) { id slug created_by updated_by created_at updated_at } }');
		$this->assertArrayNotHasKey('errors', $updated, json_encode($updated));
		$this->assertSame('renamed', $updated['data']['update_article']['slug']);
		$this->assertSame(7, $updated['data']['update_article']['created_by']);
		$this->assertSame(9, $updated['data']['update_article']['updated_by']);
		$this->assertNotSame($updated['data']['update_article']['created_at'], $updated['data']['update_article']['updated_at']);

		$badCreatedBy = $runHttp('mutation { update_article(id: "1", input: { created_by: 99 }) { id } }');
		$this->assertSame('FORBIDDEN', $badCreatedBy['errors'][0]['extensions']['code']);

		// 6. Soft delete hides row from ordinary list/count/get, visible in trashed_article for authorized user
		$deleted = $runHttp('mutation { delete_article(id: "1") { id title } }');
		$this->assertSame(1, $deleted['data']['delete_article']['id']);

		$liveList = $runHttp('{ article { totalCount items { id } } }');
		$this->assertSame(1, $liveList['data']['article']['totalCount']);
		$this->assertSame([['id' => 2]], $liveList['data']['article']['items']);

		// User 9 lacks SoftDeletePermission -> FORBIDDEN on trashed_article
		$deniedTrashed = $runHttp('{ trashed_article { totalCount items { id } } }');
		$this->assertSame('FORBIDDEN', $deniedTrashed['errors'][0]['extensions']['code']);

		// User 7 has SoftDeletePermission -> sees trashed row, can restore, and can force_delete
		$currentUser = new StandardUser(['id' => 7]);
		$trashed = $runHttp('{ trashed_article { totalCount items { id title deleted_at } } }');
		$this->assertArrayNotHasKey('errors', $trashed, json_encode($trashed));
		$this->assertSame(1, $trashed['data']['trashed_article']['totalCount']);
		$this->assertSame(1, $trashed['data']['trashed_article']['items'][0]['id']);
		$this->assertNotNull($trashed['data']['trashed_article']['items'][0]['deleted_at']);

		$restored = $runHttp('mutation { restore_article(id: "1") { id title deleted_at } }');
		$this->assertArrayNotHasKey('errors', $restored, json_encode($restored));
		$this->assertSame(1, $restored['data']['restore_article']['id']);
		$this->assertNull($restored['data']['restore_article']['deleted_at']);

		// Soft-delete id 2 then force_delete id 2 permanently
		$runHttp('mutation { delete_article(id: "2") { id } }');
		$forced = $runHttp('mutation { force_delete_article(id: "2") { id } }');
		$this->assertArrayNotHasKey('errors', $forced, json_encode($forced));
		// ForceDelete can remove trashed rows, but an ordinary Get cannot return them.
		$this->assertNull($forced['data']['force_delete_article']);
		$this->assertSame(1, (int) $db->getConnection()->query('SELECT COUNT(*) FROM article')->fetchColumn());

		// 7. Tenant isolation: switching to tenant 200 hides tenant 100 rows on reads and updates
		$currentTenant = 200;
		$t200List = $runHttp('{ article { totalCount items { id } } }');
		$this->assertSame(0, $t200List['data']['article']['totalCount']);
		$t200Update = $runHttp('mutation { update_article(id: "1", input: { title: "Hijack" }) { id } }');
		$this->assertNull($t200Update['data']['update_article']);

		// 8. Verify strict Auditable logged every applied write (create x2, update, delete, restore, delete, force_delete = 7 entries)
		$auditActions = $db->getConnection()->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
		$this->assertSame(['insert', 'insert', 'update', 'delete', 'Restore', 'delete', 'ForceDelete'], $auditActions);
	}

	public function testStrictAuditableRollsBackEntireGraphWhenAuditFailsAndBestEffortContinues(): void
	{
		$makeSetup = function (bool $failSilently): array {
			$registry = new Definitions();
			$registry->collection('item')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('name', 'string')->end()
				->end();

			// Deliberately omit audit_logs table so audit insert fails!
			$db = new SqliteTestDatabase([
				'item' => [
					'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT'],
					'rows' => [],
				],
			]);
			$runtime = $this->createDataRuntime($db);
			$auditable = new Auditable(new DataRuntimeProvider(static fn (): DataRuntime => $runtime), new ActorId(), new Clock());
			$services = [DataRuntime::class => $runtime, Auditable::class => $auditable];

			$registry->collection('item')
				->policy(AllowAllPolicy::class)
				->use(Auditable::class, ['failSilently' => $failSilently]);
			$built = $this->buildRegistry($registry, services: $services, allowAllByDefault: false);

			$schema = $this->createGenerator($built, $db, services: $services, allowAllByDefault: false, runtime: $runtime)->generate();

			return [$schema, $db];
		};

		// Strict audit failure rolls back item insert
		[$strictSchema, $strictDb] = $makeSetup(false);
		$strictRes = GraphQL::executeQuery($strictSchema, 'mutation { create_item(input: { name: "RolledBack" }) { id } }')->toArray();
		$this->assertArrayHasKey('errors', $strictRes);
		$this->assertSame(0, (int) $strictDb->getConnection()->query('SELECT COUNT(*) FROM item')->fetchColumn());

		// Best-effort audit failure leaves item committed
		[$bestSchema, $bestDb] = $makeSetup(true);
		$bestRes = GraphQL::executeQuery($bestSchema, 'mutation { create_item(input: { name: "Committed" }) { id name } }')->toArray();
		$this->assertArrayNotHasKey('errors', $bestRes);
		$this->assertSame('Committed', $bestRes['data']['create_item']['name']);
		$this->assertSame(1, (int) $bestDb->getConnection()->query('SELECT COUNT(*) FROM item')->fetchColumn());
	}

	public function testGenericCustomBehaviorPermissionOperationAndGuards(): void
	{
		$registry = new Definitions();
		$registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('published', 'bool')->default(false)->end()
			->end();

		$db = new SqliteTestDatabase([
			'post' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'title' => 'TEXT', 'published' => 'INTEGER DEFAULT 0'],
				'rows' => [
					['id' => 1, 'title' => 'Draft', 'published' => 0],
				],
			],
		]);

		$publishingBehavior = new class () extends Behavior {
			public function operationFor(UnitEnum $permission, array $options): ?Action
			{
				return match ($permission) {
					GraphQLPublishingPermission::Publish,
					GraphQLPublishingPermission::BrokenPublish => Action::Update,
					default => null,
				};
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				if ($context->permission === GraphQLPublishingPermission::Publish) {
					$context->data = ['published' => true];
				}

				return $next();
			}
		};

		$postPolicy = new class () extends AbstractPolicy {
			public function before(OperationContext $context): ?bool
			{
				return match ($context->permission) {
					GraphQLPublishingPermission::Publish,
					GraphQLPublishingPermission::BrokenPublish => $context->user instanceof StandardUser && $context->user->getId() === 'reviewer',
					default => null,
				};
			}

			public function get(OperationContext $context): bool
			{
				return $context->user !== null;
			}
		};

		$services = [
			$publishingBehavior::class => $publishingBehavior,
			$postPolicy::class => $postPolicy,
		];
		$registry->collection('post')
			->policy($postPolicy::class)
			->use($publishingBehavior::class);
		$built = $this->buildRegistry($registry, services: $services, allowAllByDefault: false);

		$generator = $this->createGenerator($built, $db, services: $services, allowAllByDefault: false);

		// Raw CRUD Action is rejected
		try {
			$generator->addPermissionOperation('raw', Action::Update);
			$this->fail('Expected InvalidArgumentException for raw Action');
		} catch (InvalidArgumentException) {
		}

		$generator
			->addPermissionOperation('publish', GraphQLPublishingPermission::Publish)
			->addPermissionOperation('broken_publish', GraphQLPublishingPermission::BrokenPublish);
		$schema = $generator->generate();

		// Mutation has ONLY id argument (never caller payload)
		$publishField = $schema->getMutationType()->getField('publish_post');
		$this->assertSame(['id'], array_map(static fn ($a) => $a->name, $publishField->args));

		// Non-reviewer is denied
		$denied = GraphQL::executeQuery(
			$schema,
			'mutation { publish_post(id: "1") { id published } }',
			contextValue: ['user' => new StandardUser(['id' => 'author'])],
		)->toArray();
		$this->assertSame('FORBIDDEN', $denied['errors'][0]['extensions']['code']);

		// Reviewer publishes without general Action::Update permission
		$ok = GraphQL::executeQuery(
			$schema,
			'mutation { publish_post(id: "1") { id published } }',
			contextValue: ['user' => new StandardUser(['id' => 'reviewer'])],
		)->toArray();
		$this->assertArrayNotHasKey('errors', $ok, json_encode($ok));
		$this->assertTrue($ok['data']['publish_post']['published']);

		// Empty translated update fails with LogicException
		$broken = GraphQL::executeQuery(
			$schema,
			'mutation { broken_publish_post(id: "1") { id } }',
			contextValue: ['user' => new StandardUser(['id' => 'reviewer'])],
		);
		$this->assertInstanceOf(LogicException::class, $broken->errors[0]->getPrevious());
	}

	public function testNestedMutationsOccupiedHasOneConflictingFkAndExecutedWriteValidatorRollback(): void
	{
		$registry = new Definitions();
		$registry->collection('author')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();

		$registry->collection('profile')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->validation('required|min:100')->end()
			->field('bio', 'string')->end()
			->end();

		$registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->hasOne('profile', 'profile')->innerKey('id')->outerKey('user_id')->end()
			->end();

		$registry->collection('book')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('author_id', 'int')->end()
			->belongsTo('author', 'author')->innerKey('author_id')->outerKey('id')->end()
			->end();

		$db = new SqliteTestDatabase([
			'author' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT'], 'rows' => [['id' => 1, 'name' => 'Existing']]],
			'user' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT'], 'rows' => [['id' => 1, 'name' => 'Alice']]],
			'profile' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'user_id' => 'INTEGER', 'bio' => 'TEXT'], 'rows' => [['id' => 1, 'user_id' => 1, 'bio' => 'Existing bio']]],
			'book' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'title' => 'TEXT', 'author_id' => 'INTEGER'], 'rows' => []],
		]);

		$schema = $this->createGenerator($registry, $db)->generate();

		// 1. ExecutedWriteValidator rolls back parent + child when resolved FK (user_id=2) fails child's min:100 rule in beforeCommit!
		$fkFail = GraphQL::executeQuery(
			$schema,
			'mutation { create_user(input: { name: "Bob", profile: { bio: "Bio" } }) { id } }',
		)->toArray();
		$this->assertSame('VALIDATION_ERROR', $fkFail['errors'][0]['extensions']['code']);
		$this->assertArrayHasKey('profile.user_id', $fkFail['errors'][0]['extensions']['validationErrors']);
		$this->assertSame(1, (int) $db->getConnection()->query('SELECT COUNT(*) FROM user')->fetchColumn());
		$this->assertSame(1, (int) $db->getConnection()->query('SELECT COUNT(*) FROM profile')->fetchColumn());

		// 2. Occupied HasOne on update_user is rejected cleanly without unlinking/deleting existing profile!
		$occupied = GraphQL::executeQuery(
			$schema,
			'mutation { update_user(id: "1", input: { name: "Alice2", profile: { bio: "Replacement" } }) { id } }',
		)->toArray();
		$this->assertSame('INVALID_INPUT', $occupied['errors'][0]['extensions']['code']);
		$this->assertSame('Existing bio', $db->getConnection()->query('SELECT bio FROM profile WHERE user_id = 1')->fetchColumn());
		$this->assertSame('Alice', $db->getConnection()->query('SELECT name FROM user WHERE id = 1')->fetchColumn());

		// 3. Conflicting scalar FK + nested BelongsTo rejected cleanly
		$conflict = GraphQL::executeQuery(
			$schema,
			'mutation { create_book(input: { title: "Conflict", author_id: 1, author: { name: "New" } }) { id } }',
		)->toArray();
		$this->assertSame('INVALID_INPUT', $conflict['errors'][0]['extensions']['code']);
		$this->assertSame(0, (int) $db->getConnection()->query('SELECT COUNT(*) FROM book')->fetchColumn());

		// 4. Valid nested BelongsTo create succeeds in one flush!
		$belongsToOk = GraphQL::executeQuery(
			$schema,
			'mutation { create_book(input: { title: "Clean", author: { name: "Ada" } }) { id title author { id name } } }',
		)->toArray();
		$this->assertArrayNotHasKey('errors', $belongsToOk, json_encode($belongsToOk));
		$this->assertSame('Ada', $belongsToOk['data']['create_book']['author']['name']);
	}

	public function testGeneratedIdValidationFailureRollsBackInBeforeCommit(): void
	{
		$registry = new Definitions();
		$registry->collection('ticket')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('code', 'string')->generator(GraphQLShortCodeGenerator::class)->validation('required|min:5')->end()
			->field('title', 'string')->end()
			->end();

		$db = new SqliteTestDatabase([
			'ticket' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'code' => 'TEXT NOT NULL', 'title' => 'TEXT'], 'rows' => []],
		]);

		$schema = $this->createGenerator($registry, $db)->generate();
		$res = GraphQL::executeQuery($schema, 'mutation { create_ticket(input: { title: "Bug" }) { id code } }')->toArray();

		$this->assertSame('VALIDATION_ERROR', $res['errors'][0]['extensions']['code']);
		$this->assertArrayHasKey('code', $res['errors'][0]['extensions']['validationErrors']);
		$this->assertSame(0, (int) $db->getConnection()->query('SELECT COUNT(*) FROM ticket')->fetchColumn());
	}

	public function testDataLoaderIsolatesAliasesAndSelfRelationFromCustomPermissionRoot(): void
	{
		$registry = new Definitions();
		$registry->collection('node')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('label', 'string')->end()
			->field('parent_id', 'int')->nullable(true)->end()
			->belongsTo('parent', 'node')->innerKey('parent_id')->outerKey('id')->end()
			->relation('peers', M2MRelation::class)->collection('node')->innerKey('id')->outerKey('id')
				->through('node_link')->innerKey('source_id')->outerKey('target_id')->end()->end()
			->end();
		$registry->collection('node_link')
			->primaryKey('source_id', 'target_id')
			->field('source_id', 'int')->end()
			->field('target_id', 'int')->end()
			->end();

		$db = new SqliteTestDatabase([
			'node_link' => [
				'columns' => ['source_id' => 'INTEGER', 'target_id' => 'INTEGER'],
				'rows' => [
					['source_id' => 3, 'target_id' => 1],
					['source_id' => 3, 'target_id' => 2],
				],
			],
			'node' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'label' => 'TEXT', 'parent_id' => 'INTEGER', 'deleted_at' => 'TEXT'],
				'rows' => [
					['id' => 1, 'label' => 'Live Parent', 'parent_id' => null, 'deleted_at' => null],
					['id' => 2, 'label' => 'Trashed Parent', 'parent_id' => null, 'deleted_at' => '2026-01-01 00:00:00'],
					['id' => 3, 'label' => 'Trashed Child of Live', 'parent_id' => 1, 'deleted_at' => '2026-01-02 00:00:00'],
					['id' => 4, 'label' => 'Trashed Child of Trashed', 'parent_id' => 2, 'deleted_at' => '2026-01-02 00:00:00'],
				],
			],
		]);

		$clock = new Clock();
		$services = [
			Clock::class => $clock,
			SoftDeletes::class => new SoftDeletes($clock),
		];
		$registry->collection('node')
			->policy(AllowAllPolicy::class)
			->use(SoftDeletes::class);
		$built = $this->buildRegistry($registry, services: $services, allowAllByDefault: false);

		$generator = $this->createGenerator($built, $db, services: $services, allowAllByDefault: false);
		$generator->addPermissionOperation('trashed', SoftDeletePermission::ViewTrashed);
		$schema = $generator->generate();

		// Root trashed_node uses ViewTrashed scope, while self-relation `parent` MUST stay on normal `live` scope!
		$res = GraphQL::executeQuery($schema, '{
			trashed_node(sort: "id") {
				totalCount
				items {
					id
					label
					parent { id label }
					parentIdOnly: parent { id }
					peers { id }
				}
			}
		}')->toArray();

		$this->assertArrayNotHasKey('errors', $res, json_encode($res));
		$this->assertSame(3, $res['data']['trashed_node']['totalCount']);
		$items = $res['data']['trashed_node']['items'];
		// Node 3's parent (id=1) is live -> returned!
		$this->assertSame(['id' => 1, 'label' => 'Live Parent'], $items[1]['parent']);
		$this->assertSame(['id' => 1], $items[1]['parentIdOnly']);
		// Node 4's parent (id=2) is soft-deleted -> excluded by normal `live` scope on target!
		$this->assertNull($items[2]['parent']);
		$this->assertSame([['id' => 1]], $items[1]['peers']);
		$this->assertSame([], $items[2]['peers']);
	}

	public function testNestedGraphQLQueriesUseNativeBatchedLoadingWithoutNPlusOneAndCountOnlySkipsRows(): void
	{
		$registry = new Definitions();
		$registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->end()
			->end();
		$registry->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end()
			->hasMany('comments', 'comment')->innerKey('id')->outerKey('post_id')->end()
			->end();
		$registry->collection('comment')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('post_id', 'int')->end()
			->field('body', 'string')->end()
			->end();

		$users = [];
		$posts = [];
		$comments = [];
		$postId = 1;
		$commentId = 1;
		for ($u = 1; $u <= 20; $u++) {
			$users[] = ['id' => $u, 'name' => "User {$u}"];
			for ($p = 1; $p <= 2; $p++) {
				$posts[] = ['id' => $postId, 'user_id' => $u, 'title' => "Post {$u}-{$p}"];
				for ($c = 1; $c <= 2; $c++) {
					$comments[] = ['id' => $commentId, 'post_id' => $postId, 'body' => "Comment {$postId}-{$c}"];
					$commentId++;
				}
				$postId++;
			}
		}

		$db = new SqliteTestDatabase([
			'user' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT'], 'rows' => $users],
			'post' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'user_id' => 'INTEGER', 'title' => 'TEXT'], 'rows' => $posts],
			'comment' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'post_id' => 'INTEGER', 'body' => 'TEXT'], 'rows' => $comments],
		]);

		$schema = $this->createGenerator($registry, $db)->generate();

		// 1) Deep 3-level query across 20 users -> 40 posts -> 80 comments must execute in <= 4 queries
		//    (1 count + 1 users + 1 posts + 1 comments), proving no per-parent N+1!
		$db->resetExecutedQueries();
		$res = GraphQL::executeQuery($schema, '{
			user(sort: "id", limit: 20) {
				totalCount
				items {
					id
					name
					posts {
						id
						title
						comments {
							id
							body
						}
					}
				}
			}
		}')->toArray();

		$this->assertArrayNotHasKey('errors', $res, json_encode($res));
		$this->assertSame(20, $res['data']['user']['totalCount']);
		$this->assertCount(20, $res['data']['user']['items']);
		$this->assertCount(2, $res['data']['user']['items'][0]['posts']);
		$this->assertCount(2, $res['data']['user']['items'][0]['posts'][0]['comments']);
		$this->assertLessThanOrEqual(4, count($db->getExecutedQueries()), 'Expected native batched queries without N+1: ' . implode(' | ', $db->getExecutedQueries()));

		// 2) Count-only query must skip row fetching entirely (1 SQL query).
		$db->resetExecutedQueries();
		$countOnly = GraphQL::executeQuery($schema, '{ user { totalCount } }')->toArray();
		$this->assertArrayNotHasKey('errors', $countOnly, json_encode($countOnly));
		$this->assertSame(20, $countOnly['data']['user']['totalCount']);
		$this->assertCount(1, $db->getExecutedQueries(), 'Count-only query should issue a single COUNT query.');
	}

	public function testRegistryBehaviorAppliesScopesTransformsAndAfterFlushCommitThroughGraphQL(): void
	{
		$committed = [];
		$registryBehavior = new class ($committed) extends RegistryBehavior {
			/** @param list<string> $committed */
			public function __construct(private array &$committed)
			{
			}

			public function define(Definitions $registry, array $options): void
			{
				foreach ($registry->getCollections() as $collection) {
					if (! $collection->hasField('tag')) {
						$collection->field('tag', 'string')->nullable(true);
					}
				}
			}

			public function scope(CollectionInterface $collection, mixed $user, ScopeContext $scope, array $options): ?Scope
			{
				return $collection->hasField('tag')
					? new Scope('visible_tag', static fn (FieldSourceInterface $row) => x()->eq($row->field('tag'), $options['tag']))
					: null;
			}

			public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
			{
				$effect = $draft->get($id);
				if ($effect->operation === RowEffectOperation::Insert) {
					$draft->replace($id, $effect->withValue('tag', $options['tag']));
				}
			}

			public function afterFlushCommit(FlushResult $result, OperationContext $context, array $options): void
			{
				$this->committed[] = $context->collection->getName() . ':' . $options['tag'];
			}
		};

		$registry = new Definitions();
		$registry->collection('note')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();
		$registry->use($registryBehavior::class, ['tag' => 'pub']);

		$services = [$registryBehavior::class => $registryBehavior];
		$built = $this->buildRegistry($registry, services: $services, allowAllByDefault: false);

		$db = new SqliteTestDatabase([
			'note' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'title' => 'TEXT', 'tag' => 'TEXT'],
				'rows' => [
					['id' => 1, 'title' => 'Visible', 'tag' => 'pub'],
					['id' => 2, 'title' => 'Hidden', 'tag' => 'priv'],
				],
			],
		]);

		$schema = $this->createGenerator($built, $db, services: $services, allowAllByDefault: false)->generate();

		$list = GraphQL::executeQuery($schema, '{ note { items { id title tag } } }')->toArray();
		$this->assertArrayNotHasKey('errors', $list, json_encode($list));
		$this->assertSame([['id' => 1, 'title' => 'Visible', 'tag' => 'pub']], $list['data']['note']['items']);

		$created = GraphQL::executeQuery($schema, 'mutation { create_note(input: { title: "New" }) { id title tag } }')->toArray();
		$this->assertArrayNotHasKey('errors', $created, json_encode($created));
		$this->assertSame('pub', $created['data']['create_note']['tag']);
		$this->assertSame(['note:pub'], $committed);
	}

	public function testConnectionWithTotalCountAndMutationsRunBehaviorLifecycleOnceWithoutDoubleHooks(): void
	{
		$hooks = [];
		$counter = new class ($hooks) extends Behavior {
			/** @param list<string> $hooks */
			public function __construct(private array &$hooks)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->hooks[] = $context->operation->value;
				if ($context->operation === Action::List) {
					$context->data['maxId'] = 2;
				}

				return $next($context);
			}

			public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
			{
				$maxId = $context->data['maxId'] ?? null;

				return $maxId === null ? null : new Scope('visible', static fn (FieldSourceInterface $row) => x()->lte($row->field('id'), $maxId));
			}
		};

		$registry = new Definitions();
		$registry->collection('article')
			->policy(AllowAllPolicy::class)
			->use($counter::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$services = [$counter::class => $counter];
		$built = $this->buildRegistry($registry, services: $services, allowAllByDefault: false);

		$db = new SqliteTestDatabase([
			'article' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'title' => 'TEXT NOT NULL'],
				'rows' => [
					['id' => 1, 'title' => 'First'],
					['id' => 2, 'title' => 'Second'],
					['id' => 3, 'title' => 'Hidden'],
				],
			],
		]);

		$schema = $this->createGenerator($built, $db, services: $services, allowAllByDefault: false)->generate();

		$list = GraphQL::executeQuery($schema, '{ article { totalCount items { id title } } }')->toArray();
		$this->assertArrayNotHasKey('errors', $list, json_encode($list));
		$this->assertSame(2, $list['data']['article']['totalCount']);
		$this->assertSame(['list'], $hooks);

		$hooks = [];
		$updated = GraphQL::executeQuery($schema, 'mutation { update_article(id: "1", input: { title: "Updated" }) { id title } }')->toArray();
		$this->assertArrayNotHasKey('errors', $updated, json_encode($updated));
		$this->assertSame('Updated', $updated['data']['update_article']['title']);
		$this->assertSame(['update', 'get'], $hooks);

		$hooks = [];
		$deleted = GraphQL::executeQuery($schema, 'mutation { delete_article(id: "1") { id title } }')->toArray();
		$this->assertArrayNotHasKey('errors', $deleted, json_encode($deleted));
		$this->assertSame('Updated', $deleted['data']['delete_article']['title']);
		// One authorized snapshot read followed by a single delete operation.
		$this->assertSame(['get', 'delete'], $hooks);
	}
}
