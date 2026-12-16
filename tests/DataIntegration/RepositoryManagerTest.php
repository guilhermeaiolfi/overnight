<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use Closure;
use InvalidArgumentException;
use ON\Auth\AbstractPolicy;
use ON\Auth\Action;
use ON\Auth\AllowAllPolicy;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PolicyGate;
use ON\Auth\User\StandardUser;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\DataIntegration\OperationContext;
use ON\DataIntegration\QueryScopePlanner;
use ON\DataIntegration\RepositoryManager;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\On;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use ON\Validation\ValidationFailedException;
use PDO;

final class RepositoryManagerTest extends TestCase
{
	private RepositoryManager $repository;
	private StandardUser $user;

	protected function setUp(): void
	{
		$this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withSqlite()->withExtension(RepositoryDefinitions::class));
		$this->repository = $this->service(RepositoryManager::class);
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
		], $this->repository->list('posts', ['*', 'comments' => ['*']], $this->user));
		$this->assertNull($this->repository->get('posts', 2, user: $this->user));
		$this->assertSame(['comments' => [['title' => 'public']]], $this->repository->get('posts', 1, ['comments'], $this->user));

		$posts = $this->testApp()->registry()->getCollection('posts');
		$scopes = $this->service(QueryScopePlanner::class)->plan(ScopeSet::empty(), [$posts], $this->user);
		$this->assertSame(['scope.active', 'policy.owner'], array_column($scopes->forCollection($posts), 'name'));
		$this->assertSame(['policy.owner'], array_column((new ScopeContext($scopes))->without('*')->activeFor($posts), 'name'));
	}

	public function testDeniedActionsFieldsAndUncoveredRelations(): void
	{
		$this->assertDenied(fn () => $this->repository->list('unconfigured'), 401);
		$this->assertDenied(fn () => $this->repository->list('posts'), 401);
		$this->assertDenied(fn () => $this->repository->list('comments', user: $this->user));
		$this->assertDenied(fn () => $this->repository->get('posts', 1, ['owner'], $this->user));
		$this->assertDenied(fn () => $this->repository->list('posts', ['comments' => ['owner']], $this->user));
		$this->assertDenied(fn () => $this->repository->list('posts', ['otherComments'], $this->user));
		$this->assertDenied(fn () => $this->repository->create('posts', ['owner' => 8], $this->user));
		$this->assertDenied(fn () => $this->repository->create('posts', ['comments' => [['owner' => 8]]], $this->user));
		$this->assertDenied(fn () => $this->repository->create('posts', ['otherComments' => [['title' => 'x']]], $this->user));

		$this->assertSame([], $this->repository->list('open'));
	}

	public function testBehaviorCanRequireItsOwnPermissionWithoutExtendingCoreActions(): void
	{
		$authorization = $this->service(PolicyGate::class);
		$posts = $this->testApp()->registry()->getCollection('posts');
		$other = new StandardUser(['id' => 8]);
		$this->assertTrue($authorization->can(new OperationContext($posts, Action::Create, $other)));
		$this->assertDenied(fn () => $this->repository->create('posts', ['title' => 'Blocked'], $other));
		$this->assertFalse($authorization->can(OperationContext::permission($posts, PublishingPermission::Delete, $this->user)));

		try {
			new OperationContext($posts);
			$this->fail('Expected an operation or permission to be required.');
		} catch (InvalidArgumentException) {
		}

		$this->repository->create('posts', ['title' => 'Allowed'], $this->user);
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
			$this->repository->list('posts', ['items' => ['title']], $this->user)
		);
		$this->assertSame(
			[['post' => ['title' => 'shown']], ['post' => null]],
			$this->repository->list('open', ['post' => ['title']], $this->user)
		);
	}

	public function testWildcardWithNoReadableScalarsDoesNotExposeDefaultFields(): void
	{
		$this->testApp()->pdo()->exec("INSERT INTO restricted (title) VALUES ('secret')");
		$this->assertSame([[]], $this->repository->list('restricted'));
		$this->assertDenied(fn () => $this->repository->list('restricted', ['id']), 401);
	}

	public function testStandaloneCreateAndRelationOnlyPatchPersist(): void
	{
		$result = $this->repository->create('posts', ['title' => 'Root'], $this->user);
		$key = $result->getExecutedWrites()[0]->getKey();
		$this->repository->update('posts', $key, ['comments' => [['title' => 'New']]], $this->user);
		$this->assertSame(['comments' => [['title' => 'New']]], $this->repository->get('posts', $key, ['comments'], $this->user));
	}

	public function testFlushRefusesAnOuterTransactionWithoutDisturbingCallerWork(): void
	{
		$pdo = $this->testApp()->pdo();
		$pdo->beginTransaction();
		$pdo->exec("INSERT INTO posts (title, owner, active) VALUES ('caller', 7, 1)");

		try {
			$this->repository->create('posts', ['title' => 'nested'], $this->user);
			$this->fail('Expected an active transaction to reject the flush.');
		} catch (PersistenceException $error) {
			$this->assertStringContainsString('outermost', $error->getMessage());
			$this->assertTrue($pdo->inTransaction());
			$this->assertSame([['title' => 'caller']], $this->repository->list('posts', ['title'], $this->user));
		} finally {
			$pdo->rollBack();
		}
	}

	public function testGraphIsTransformedAndExecutedInOneFlushInsideMiddleware(): void
	{
		$result = $this->repository->create('posts', [
			'title' => 'Hello',
			'comments' => [['title' => 'Reply']],
		], $this->user);
		$this->assertCount(2, $result->getExecutedWrites());
		$this->assertSame(1, $result->getExecutedWrites()[1]->values['post_id']);
		$this->assertSame(['outer in', 'inner in', 'posts', 'comments', 'inner out', 'outer out'], $this->service(HookLog::class)->calls);
		$this->assertSame(
			['id' => 1, 'title' => 'Hello', 'comments' => [['title' => 'Reply']]],
			$this->repository->get('posts', 1, ['*', 'comments'], $this->user)
		);
	}

	public function testGeneratedChildIdentityValidationRollsBackTheEntireGraph(): void
	{
		try {
			$this->repository->create('posts', [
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
		$this->assertDenied(fn () => $this->repository->update('posts', 2, ['title' => 'bad'], $this->user));
		$this->assertDenied(fn () => $this->repository->delete('posts', 2, $this->user));
		$this->repository->update('posts', 1, ['title' => 'changed'], $this->user);
		$this->assertSame(['id' => 1, 'title' => 'changed'], $this->repository->get('posts', 1, user: $this->user));
		$this->repository->delete('posts', 1, $this->user);
		$this->assertSame('other', $this->testApp()->pdo()->query('SELECT title FROM posts')->fetchColumn());
	}

	public function testBehaviorMutatedDataDoesNotBreakCoveredNestedAuthorization(): void
	{
		$this->assertDenied(fn () => $this->repository->create('posts', [
			'title' => 'Forged',
			'active' => 1,
			'comments' => [['title' => 'Reply']],
		], $this->user));

		$this->service(PublishingBehavior::class)->injectActive = true;
		$this->repository->create('posts', [
			'title' => 'Hello',
			'comments' => [['title' => 'Reply']],
		], $this->user);
		$this->assertSame(
			['id' => 1, 'title' => 'Hello', 'comments' => [['title' => 'Reply']]],
			$this->repository->get('posts', 1, ['*', 'comments'], $this->user)
		);
	}

	private function assertDenied(Closure $call, int $status = 403): void
	{
		try {
			$call();
			$this->fail('Expected access denial.');
		} catch (AccessDeniedException $error) {
			$this->assertSame($status, $error->getCode());
		}
	}
}

final class RepositoryDefinitions extends AbstractExtension
{
	#[On]
	public function configure(DataDefinitionConfigureEvent $event): void
	{
		$event->registry->use(ActiveBehavior::class, ['label' => 'outer'], only: ['posts', 'comments', 'membership']);
		$event->registry->collection('posts')->policy(PostPolicy::class)->use(PublishingBehavior::class);
		$event->registry->collection('comments')->policy(CommentPolicy::class);
		$event->registry->collection('open')->policy(AllowAllPolicy::class);
		$event->registry->collection('restricted')->policy(NoFieldsPolicy::class);

		foreach (['posts', 'comments', 'open', 'unconfigured', 'restricted'] as $name) {
			$event->registry->collection($name)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->validation('required')->end();
		}
		$event->registry->collection('posts')
			->relation('items', M2MRelation::class)->collection('open')
				->innerKey('id')->outerKey('id')
				->through('membership')->innerKey('post_id')->outerKey('open_id')->end()->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end()
			->hasMany('otherComments', 'comments')->innerKey('id')->outerKey('post_id')->foreignKey(false)->end();
		$event->registry->collection('comments')
			->field('id')->validation('in:1')->end()
			->field('post_id', 'int')->end();
		$event->registry->collection('open')
			->field('post_id', 'int')->nullable(true)->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->nullable(true)->end();
		$event->registry->collection('membership')->primaryKey('post_id', 'open_id')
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

	public function define(CollectionInterface $collection, array $options): void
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
	// A matching backing value must never dispatch the repository's delete action.
	case Delete = 'delete';
}

final class PublishingBehavior extends Behavior
{
	public bool $injectActive = false;

	public function __construct(
		private HookLog $log,
		private PolicyGate $authorization,
	) {
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if ($context->operation === Action::Create) {
			$this->authorization->authorize(OperationContext::permission(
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
