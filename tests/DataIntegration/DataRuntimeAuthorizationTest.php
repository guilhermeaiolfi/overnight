<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use Closure;
use InvalidArgumentException;
use ON\Auth\User\StandardUser;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\QueryScopePlanner;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Support\ServiceResolverInterface;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\On;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use ON\Validation\ValidationFailedException;
use PDO;

final class DataRuntimeAuthorizationTest extends TestCase
{
	private DataRuntime $runtime;
	private Registry $registry;
	private ExecutedWriteValidator $validator;
	private StandardUser $user;

	protected function setUp(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withSqlite()->withExtension(AuthorizationDefinitions::class));
		$this->runtime = $app->dataRuntime();
		$this->registry = $app->registry();
		$this->validator = $app->service(ExecutedWriteValidator::class);
		$this->user = new StandardUser(['id' => 7]);
	}

	public function testScopesFilterRootAndRelatedRowsAndKeepEmptyParents(): void
	{
		$this->testApp()->pdo()->exec("INSERT INTO posts (title, owner, active) VALUES
			('shown', 7, 1), ('private', 8, 1), ('inactive', 7, 0), ('empty', 7, 1)");
		$this->testApp()->pdo()->exec("INSERT INTO comments (post_id, title, owner, active) VALUES
			(1, 'public', 7, 1), (1, 'other', 8, 1), (1, 'inactive', 7, 0), (4, 'other', 8, 1)");
		$this->assertSame([
			['id' => 1, 'title' => 'shown', 'comments' => [['title' => 'public']]],
			['id' => 4, 'title' => 'empty', 'comments' => []],
		], $this->listRows('posts', ['*', 'comments' => ['*']], $this->user));
		$this->assertNull($this->getRow('posts', 2, user: $this->user));
		$this->assertSame(['comments' => [['title' => 'public']]], $this->getRow('posts', 1, ['comments'], $this->user));

		$posts = $this->registry->getCollection('posts');
		$planner = new QueryScopePlanner(
			$this->service(BehaviorResolver::class),
			new PolicyResolver(new ContainerServiceResolver($this->testApp()->container())),
		);
		$scopes = $planner->plan(ScopeSet::empty(), [$posts], $this->user);
		$this->assertSame(['scope.active', 'policy.owner'], array_column($scopes->getScopes()->forCollection($posts), 'name'));
		$this->assertSame(['policy.owner'], array_column($scopes->without('*')->activeFor($posts), 'name'));
	}

	public function testDeniedActionsFieldsAndUncoveredRelations(): void
	{
		$this->assertDenied(fn () => $this->listRows('unconfigured'), guest: true);
		$this->assertDenied(fn () => $this->listRows('posts'), guest: true);
		$this->assertDenied(fn () => $this->listRows('comments', user: $this->user));
		$this->assertDenied(fn () => $this->getRow('posts', 1, ['owner'], $this->user));
		$this->assertDenied(fn () => $this->listRows('posts', ['comments' => ['owner']], $this->user));
		$this->assertDenied(fn () => $this->listRows('posts', ['otherComments'], $this->user));
		$this->assertDenied(fn () => $this->createRow('posts', ['owner' => 8], $this->user));
		$this->assertDenied(fn () => $this->createRow('posts', ['comments' => [['owner' => 8]]], $this->user));
		$this->assertDenied(fn () => $this->createRow('posts', ['otherComments' => [['title' => 'x']]], $this->user));

		$this->assertSame([], $this->listRows('open'));
	}

	public function testBehaviorCanRequireItsOwnPermissionWithoutExtendingCoreActions(): void
	{
		$authorization = new PolicyGate(new PolicyResolver(new ContainerServiceResolver($this->testApp()->container())));
		$posts = $this->registry->getCollection('posts');
		$other = new StandardUser(['id' => 8]);
		$this->assertTrue($authorization->can(new OperationContext($posts, Action::Create, $other)));
		$this->assertDenied(fn () => $this->createRow('posts', ['title' => 'Blocked'], $other));
		$this->assertFalse($authorization->can(OperationContext::permission($posts, PublishingPermission::Delete, $this->user)));

		try {
			new OperationContext($posts);
			$this->fail('Expected an operation or permission to be required.');
		} catch (InvalidArgumentException) {
		}

		$this->createRow('posts', ['title' => 'Allowed'], $this->user);
		$this->assertSame(['Allowed'], $this->testApp()->pdo()->query('SELECT title FROM posts')->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testMembershipScopesAndToOneScopesDoNotRemoveParents(): void
	{
		$pdo = $this->testApp()->pdo();
		$pdo->exec("INSERT INTO posts (title, owner, active) VALUES ('shown', 7, 1), ('private', 8, 1)");
		$pdo->exec("INSERT INTO open (title, post_id) VALUES ('first', 1), ('second', 2)");
		$pdo->exec("INSERT INTO membership (post_id, open_id, active, owner) VALUES (1, 1, 1, 7), (1, 2, 0, 7)");
		$this->assertSame(
			[['items' => [['title' => 'first']]]],
			$this->listRows('posts', ['items' => ['title']], $this->user)
		);
		$this->assertSame(
			[['post' => ['title' => 'shown']], ['post' => null]],
			$this->listRows('open', ['post' => ['title']], $this->user)
		);
	}

	public function testWildcardWithNoReadableScalarsDoesNotExposeDefaultFields(): void
	{
		$this->testApp()->pdo()->exec("INSERT INTO restricted (title) VALUES ('secret')");
		$this->assertSame([[]], $this->listRows('restricted'));
		$this->assertDenied(fn () => $this->listRows('restricted', ['id']), guest: true);
	}

	public function testStandaloneCreateAndRelationOnlyPatchPersist(): void
	{
		$result = $this->createRow('posts', ['title' => 'Root'], $this->user);
		$key = $result->getExecutedWrites()[0]->getKey();
		$this->assertNotNull($key);
		$this->updateRow('posts', $key->getValue(), ['comments' => [['title' => 'New']]], $this->user);
		$this->assertSame(['comments' => [['title' => 'New']]], $this->getRow('posts', $key->getValue(), ['comments'], $this->user));
	}

	public function testFlushRefusesAnOuterTransactionWithoutDisturbingCallerWork(): void
	{
		$pdo = $this->testApp()->pdo();
		$pdo->beginTransaction();
		$pdo->exec("INSERT INTO posts (title, owner, active) VALUES ('caller', 7, 1)");

		try {
			$this->createRow('posts', ['title' => 'nested'], $this->user);
			$this->fail('Expected an active transaction to reject the flush.');
		} catch (PersistenceException $error) {
			$this->assertStringContainsString('outermost', $error->getMessage());
			$this->assertTrue($pdo->inTransaction());
			$this->assertSame([['title' => 'caller']], $this->listRows('posts', ['title'], $this->user));
		} finally {
			$pdo->rollBack();
		}
	}

	public function testGraphIsTransformedAndExecutedInOneFlushInsideMiddleware(): void
	{
		$result = $this->createRow('posts', [
			'title' => 'Hello',
			'comments' => [['title' => 'Reply']],
		], $this->user);
		$this->assertCount(2, $result->getExecutedWrites());
		$this->assertSame(1, $result->getExecutedWrites()[1]->values['post_id']);
		$this->assertSame(['outer in', 'inner in', 'posts', 'comments', 'inner out', 'outer out'], $this->service(HookLog::class)->calls);
		$this->assertSame(
			['id' => 1, 'title' => 'Hello', 'comments' => [['title' => 'Reply']]],
			$this->getRow('posts', 1, ['*', 'comments'], $this->user)
		);
	}

	public function testGeneratedChildIdentityValidationRollsBackTheEntireGraph(): void
	{
		try {
			$this->createRow('posts', [
				'title' => 'Hello',
				'comments' => [['title' => 'First'], ['title' => 'Second']],
			], $this->user);
			$this->fail('The second generated ID should fail validation.');
		} catch (ValidationFailedException $error) {
			$this->assertArrayHasKey('id', $error->getErrors());
		}
		$this->assertFalse($this->testApp()->pdo()->inTransaction());
		foreach (['posts', 'comments'] as $table) {
			$this->assertSame(0, $this->testApp()->pdo()->query("SELECT COUNT(*) FROM $table")->fetchColumn());
		}
		$this->assertSame(['outer in', 'inner in', 'posts', 'comments', 'comments'], $this->service(HookLog::class)->calls);
	}

	public function testUpdateAndDeleteAreScopedEvenWithoutReadPermissionOnOwnerField(): void
	{
		$this->testApp()->pdo()->exec("INSERT INTO posts (title, owner, active) VALUES ('mine',7,1), ('other',8,1)");
		$this->assertDenied(fn () => $this->updateRow('posts', 2, ['title' => 'bad'], $this->user));
		$this->assertDenied(fn () => $this->deleteRow('posts', 2, $this->user));
		$this->updateRow('posts', 1, ['title' => 'changed'], $this->user);
		$this->assertSame(['id' => 1, 'title' => 'changed'], $this->getRow('posts', 1, user: $this->user));
		$this->deleteRow('posts', 1, $this->user);
		$this->assertSame('other', $this->testApp()->pdo()->query('SELECT title FROM posts')->fetchColumn());
	}

	public function testBehaviorMutatedDataDoesNotBreakCoveredNestedAuthorization(): void
	{
		$this->assertDenied(fn () => $this->createRow('posts', [
			'title' => 'Forged',
			'active' => 1,
			'comments' => [['title' => 'Reply']],
		], $this->user));

		$this->service(PublishingBehavior::class)->injectActive = true;
		$this->createRow('posts', [
			'title' => 'Hello',
			'comments' => [['title' => 'Reply']],
		], $this->user);
		$this->assertSame(
			['id' => 1, 'title' => 'Hello', 'comments' => [['title' => 'Reply']]],
			$this->getRow('posts', 1, ['*', 'comments'], $this->user)
		);
	}

	private function col(string $name): CollectionInterface
	{
		return $this->registry->getCollection($name);
	}

	private function forUser(mixed $user = null): DataRuntime
	{
		return $this->runtime->forUser($user)->withValidator($this->validator);
	}

	/** @param array<string, mixed> $data */
	private function createRow(string $collection, array $data, mixed $user = null): FlushResult
	{
		$session = $this->forUser($user)->session();
		$session->create($data, $this->col($collection));

		return $session->flush();
	}

	/** @param array<string, mixed> $data */
	private function updateRow(string $collection, int|string $id, array $data, mixed $user = null): FlushResult
	{
		$session = $this->forUser($user)->session();
		$session->update(['id' => $id, ...$data], $this->col($collection));

		return $session->flush();
	}

	private function deleteRow(string $collection, int|string $id, mixed $user = null): FlushResult
	{
		$session = $this->forUser($user)->session();
		$session->remove($session->identify($this->col($collection), $id));

		return $session->flush();
	}

	/**
	 * @param array<string|int, mixed>|null $fields
	 * @return list<array<string, mixed>>
	 */
	private function listRows(string $collection, ?array $fields = null, mixed $user = null): array
	{
		$query = $this->forUser($user)->query($this->col($collection));
		if ($fields !== null) {
			$this->applySourceSelection($query, $fields);
		}

		return $query->fetchAll();
	}

	/**
	 * @param array<string|int, mixed>|null $fields
	 * @return array<string, mixed>|null
	 */
	private function getRow(string $collection, int|string $id, ?array $fields = null, mixed $user = null): ?array
	{
		$query = $this->forUser($user)->query($this->col($collection));
		if ($fields !== null) {
			$this->applySourceSelection($query, $fields);
		}

		return $query->fetchOne($id);
	}

	/** @param array<string|int, mixed> $fields */
	private function applySourceSelection(SelectQuery|RelationRef $source, array $fields): void
	{
		$scalars = [];
		$star = false;
		$relations = [];

		foreach ($fields as $key => $value) {
			if (is_string($key) && is_array($value)) {
				$relations[$key] = $value;
			} elseif ($value === '*') {
				$star = true;
			} elseif (is_string($value)) {
				if ($source->getCollection()->hasRelation($value)) {
					$relations[$value] = ['*'];
				} else {
					$scalars[] = $value;
				}
			}
		}

		if ($source instanceof RelationRef) {
			if ($star && $scalars !== []) {
				$source->select($source->all(), ...$scalars);
			} elseif ($star) {
				$source->load();
			} elseif ($scalars !== []) {
				$source->select(...$scalars);
			} else {
				$source->getSelections()->clearDefault();
			}
		} else {
			if ($star && $scalars !== []) {
				$source->select($source->all(), ...array_map($source->field(...), $scalars));
			} elseif (! $star && $scalars !== []) {
				$source->select(...array_map($source->field(...), $scalars));
			} elseif (! $star && $relations !== []) {
				$source->getSelections()->clear();
			}
		}

		foreach ($relations as $name => $nested) {
			$rel = $source->relation($name);
			$this->applySourceSelection($rel, $nested);
			$source->select($rel);
		}
	}

	private function assertDenied(Closure $call, bool $guest = false): void
	{
		try {
			$call();
			$this->fail('Expected access denial.');
		} catch (AccessDeniedException $error) {
			$this->assertSame($guest, $error->isGuest());
		}
	}
}

final class AuthorizationDefinitions extends AbstractExtension
{
	#[On]
	public function configure(DataDefinitionConfigureEvent $event): void
	{
		$event->definitions->use(ActiveBehavior::class, ['label' => 'outer'], only: ['posts', 'comments', 'membership']);
		$event->definitions->collection('posts')->policy(PostPolicy::class)->use(PublishingBehavior::class);
		$event->definitions->collection('comments')->policy(CommentPolicy::class);
		$event->definitions->collection('open')->policy(AllowAllPolicy::class);
		$event->definitions->collection('restricted')->policy(NoFieldsPolicy::class);

		foreach (['posts', 'comments', 'open', 'unconfigured', 'restricted'] as $name) {
			$event->definitions->collection($name)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->validation('required')->end();
		}
		$event->definitions->collection('posts')
			->relation('items', M2MRelation::class)->collection('open')
				->innerKey('id')->outerKey('id')
				->through('membership')->innerKey('post_id')->outerKey('open_id')->end()->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end()
			->hasMany('otherComments', 'comments')->innerKey('id')->outerKey('post_id')->foreignKey(false)->end();
		$event->definitions->collection('comments')
			->field('id')->validation('in:1')->end()
			->field('post_id', 'int')->end();
		$event->definitions->collection('open')
			->field('post_id', 'int')->nullable(true)->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->nullable(true)->end();
		$event->definitions->collection('membership')->primaryKey('post_id', 'open_id')
			->field('post_id', 'int')->end()->field('open_id', 'int')->end();
	}
}

final class NoFieldsPolicy extends AbstractPolicy
{
	public function list(OperationContext $operation): bool
	{
		return true;
	}

	public function readableFields(OperationContext $operation): array
	{
		return [];
	}
}

class CommentPolicy extends AbstractPolicy
{
	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('owner', static fn (FieldSourceInterface $s) => x()->eq($s->field('owner'), $user?->getId()));
	}

	public function readableFields(OperationContext $operation): array
	{
		return ['title'];
	}

	public function writableFields(OperationContext $operation): array
	{
		return $this->readableFields($operation);
	}
}

final class PostPolicy extends CommentPolicy
{
	public function before(OperationContext $operation): ?bool
	{
		if ($operation->permission === PublishingPermission::Publish) {
			return $operation->user?->getId() === 7;
		}

		return $operation->user === null ? false : null;
	}

	public function list(OperationContext $operation): bool
	{
		return true;
	}

	public function get(OperationContext $operation): bool
	{
		return true;
	}

	public function create(OperationContext $operation): bool
	{
		return true;
	}

	public function update(OperationContext $operation): bool
	{
		return true;
	}

	public function delete(OperationContext $operation): bool
	{
		return true;
	}

	public function readableFields(OperationContext $operation): array
	{
		return ['id', 'title', 'comments', 'otherComments', 'items'];
	}

	public function covers(OperationContext $operation): array
	{
		return ['comments'];
	}
}

final class HookLog
{
	public array $calls = [];
}

final class ActiveBehavior extends Behavior
{
	public function __construct(private HookLog $log)
	{
	}

	public function define(Collection $collection, array $options): void
	{
		$collection->field('active', 'int')->end()->field('owner', 'int');
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		return new Scope('active', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 1));
	}

	public function handle(OperationContext $operation, Closure $next, array $options): mixed
	{
		$this->log->calls[] = $options['label'] . ' in';
		$result = $next();
		$this->log->calls[] = $options['label'] . ' out';

		return $result;
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
		$effect = $draft->get($id);
		$this->log->calls[] = $effect->collection->getName();
		if ($effect->operation === RowEffectOperation::Insert) {
			$draft->replace($id, $effect->withValues(['owner' => $operation->user->getId(), 'active' => 1]));
		}
	}
}

enum PublishingPermission: string
{
	case Publish = 'publish';
	// A matching backing value must never dispatch the delete action.
	case Delete = 'delete';
}

final class PublishingBehavior extends Behavior
{
	public bool $injectActive = false;

	public function __construct(
		private HookLog $log,
		private ServiceResolverInterface $services,
	) {
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if ($context->operation === Action::Create) {
			$gate = new PolicyGate(new PolicyResolver($this->services));
			$gate->authorize(OperationContext::permission(
				$context->collection,
				PublishingPermission::Publish,
				$context->user,
			));
			if ($this->injectActive) {
				$context->data['active'] = 1;
			}
		}
		$this->log->calls[] = 'inner in';
		$result = $next();
		$this->log->calls[] = 'inner out';

		return $result;
	}
}
