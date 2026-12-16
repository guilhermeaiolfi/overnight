<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use ON\Auth\AbstractPolicy;
use ON\Auth\Action;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\TenantResolverInterface;
use ON\Auth\User\StandardUser;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\Behavior\Auditable;
use ON\DataIntegration\Behavior\Blameable;
use ON\DataIntegration\Behavior\Clock;
use ON\DataIntegration\Behavior\Slug;
use ON\DataIntegration\Behavior\SoftDeletePermission;
use ON\DataIntegration\Behavior\SoftDeletes;
use ON\DataIntegration\Behavior\TenantScoped;
use ON\DataIntegration\Behavior\Timestamps;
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
use Throwable;
use UnitEnum;

final class TrustedRepositoryManagerTest extends TestCase
{
	private RepositoryManager $repository;
	private StandardUser $alice;
	private StandardUser $bob;
	private StandardUser $otherTenant;
	private TrustedClock $clock;
	private PDO $pdo;

	protected function setUp(): void
	{
		$this->alice = new StandardUser(['id' => 7, 'tenant' => 1]);
		$this->bob = new StandardUser(['id' => 8, 'tenant' => 1]);
		$this->otherTenant = new StandardUser(['id' => 9, 'tenant' => 2]);
		$this->clock = new TrustedClock();

		$app = $this->bootApp(fn (TestApplicationBuilder $builder) => $builder
			->withSqlite()
			->withExtension(TrustedDefinitions::class)
			->fake(Clock::class, $this->clock)
			->fake(TenantResolverInterface::class, new TrustedTenantResolver()));

		$this->repository = $app->service(RepositoryManager::class);
		$this->pdo = $app->pdo();
	}

	public function testWithoutAuthorizationIsImmutableAndDoesNotWeakenDefaultManager(): void
	{
		$trusted = $this->repository->withoutAuthorization();

		$this->assertNotSame($this->repository, $trusted);
		$this->assertSame($trusted, $trusted->withoutAuthorization());

		$this->assertDenied(fn () => $this->repository->list('unconfigured'), 401);
		$this->assertDenied(fn () => $this->repository->create('unconfigured', ['title' => 'Blocked'], $this->alice));

		$trusted->create('unconfigured', ['title' => 'Allowed']);
		$this->assertSame([['id' => 1, 'title' => 'Allowed']], $trusted->list('unconfigured'));

		// Using $trusted must never weaken the original $this->repository instance.
		$this->assertDenied(fn () => $this->repository->list('unconfigured'), 401);
		$this->assertDenied(fn () => $this->repository->list('unconfigured', user: $this->alice));
		$this->assertDenied(fn () => $this->repository->get('unconfigured', 1, user: $this->alice));
		$this->assertDenied(fn () => $this->repository->update('unconfigured', 1, ['title' => 'Nope'], $this->alice));
		$this->assertDenied(fn () => $this->repository->delete('unconfigured', 1, $this->alice));

		// QueryScopePlanner keeps behavior scopes and omits policy.* when includePolicies is false.
		$posts = $this->testApp()->registry()->getCollection('posts');
		$planner = $this->service(QueryScopePlanner::class);
		$withPolicies = $planner->plan(ScopeSet::empty(), [$posts], $this->alice);
		$withoutPolicies = $planner->plan(ScopeSet::empty(), [$posts], $this->alice, includePolicies: false);
		$this->assertSame(['scope.tenant', 'scope.live', 'policy.owner'], array_column($withPolicies->forCollection($posts), 'name'));
		$this->assertSame(['scope.tenant', 'scope.live'], array_column($withoutPolicies->forCollection($posts), 'name'));
	}

	public function testBypassesPoliciesOnPolicyLessAndRestrictedCollectionsIncludingNestedGraphs(): void
	{
		$trusted = $this->repository->withoutAuthorization();

		// Policy-less collection full CRUD as guest (null user).
		$created = $trusted->create('unconfigured', ['title' => 'First']);
		$key = $created->getExecutedWrites()[0]->getKey();
		$this->assertSame(['id' => 1, 'title' => 'First'], $trusted->get('unconfigured', $key));
		$trusted->update('unconfigured', $key, ['title' => 'Updated']);
		$this->assertSame([['id' => 1, 'title' => 'Updated']], $trusted->list('unconfigured'));
		$trusted->delete('unconfigured', $key);
		$this->assertNull($trusted->get('unconfigured', $key));

		// Policy-restricted root + deny-all child + policy-less M2M target + scoped membership.
		$this->assertDenied(fn () => $this->repository->create('posts', [
			'title' => 'Alice post',
			'owner_id' => 7,
			'comments' => [['title' => 'Reply']],
		], $this->alice));

		$trusted->create('posts', [
			'title' => 'Alice post',
			'owner_id' => 7,
			'internal_note' => 'secret-note',
			'comments' => [['title' => 'Reply']],
			'tags' => [['title' => 'News']],
		], $this->alice);

		// Add a tag whose membership row fails behavior scope (active = 0, owner_id = 8)
		// and a tag whose membership row fails policy scope (active = 1, owner_id = 7) for Bob.
		$trusted->create('tags', ['title' => 'InactiveLink']);
		$trusted->create('tags', ['title' => 'OtherOwnerLink']);
		$this->pdo->exec('INSERT INTO post_tags (post_id, tag_id, active, owner_id) VALUES (1, 2, 0, 8), (1, 3, 1, 7)');

		// Bob (same tenant, different owner) is scoped out and field/relation-restricted on default manager.
		$this->assertSame([], $this->repository->list('posts', ['title'], $this->bob));
		$this->assertNull($this->repository->get('posts', 1, ['title'], $this->bob));
		$this->assertDenied(fn () => $this->repository->get('posts', 1, ['owner_id'], $this->alice));
		$this->assertDenied(fn () => $this->repository->list('posts', ['comments' => ['title']], $this->alice));
		$this->assertDenied(fn () => $this->repository->delete('posts', 1, $this->alice));

		// Under trusted mode, Bob bypasses policy.owner, readableFields, covers(), and comment deny-all policy,
		// while M2M membership behavior scope (active = 1) is still enforced (excluding InactiveLink)
		// and membership policy scope (policy.owner) is bypassed (including OtherOwnerLink).
		$rows = $trusted->list('posts', ['id', 'title', 'owner_id', 'comments' => ['title'], 'tags' => ['title']], $this->bob);
		$this->assertSame([[
			'id' => 1,
			'title' => 'Alice post',
			'owner_id' => 7,
			'comments' => [['title' => 'Reply']],
			'tags' => [['title' => 'News'], ['title' => 'OtherOwnerLink']],
		]], $rows);

		// belongsTo read from deny-all comments to restricted posts also succeeds under trusted mode.
		$this->assertSame(
			[['title' => 'Reply', 'post' => ['title' => 'Alice post', 'owner_id' => 7]]],
			$trusted->list('comments', ['title', 'post' => ['title', 'owner_id']], $this->bob)
		);

		// Bob can update (including policy-restricted fields and nested child inserts) and delete Alice's post.
		$trusted->update('posts', 1, [
			'owner_id' => 8,
			'comments' => [['title' => 'Second']],
		], $this->bob);
		$this->assertSame(
			['owner_id' => 8, 'comments' => [['title' => 'Reply'], ['title' => 'Second']]],
			$trusted->get('posts', 1, ['owner_id', 'comments' => ['title']], $this->bob)
		);

		$trusted->delete('posts', 1, $this->bob);
		$this->assertNull($trusted->get('posts', 1, ['id'], $this->bob));
	}

	public function testWildcardReadsPreserveSchemaVisibilityWhileExplicitSelectionRespectsSchema(): void
	{
		$trusted = $this->repository->withoutAuthorization();

		$trusted->create('vault', [
			'title' => 'Main',
			'secret' => 'top-secret',
			'entries' => [['label' => 'Key 1', 'token' => 'tok-1']],
		]);
		$trusted->create('all_hidden', ['secret' => 'only-hidden']);

		// Wildcard '*' omits hidden(true) fields on root and nested collections.
		$this->assertSame([[
			'id' => 1,
			'title' => 'Main',
			'entries' => [['id' => 1, 'vault_id' => 1, 'label' => 'Key 1']],
		]], $trusted->list('vault', ['*', 'entries' => ['*']]));
		$this->assertSame([
			'id' => 1,
			'title' => 'Main',
			'entries' => [['id' => 1, 'vault_id' => 1, 'label' => 'Key 1']],
		], $trusted->get('vault', 1, ['*', 'entries']));
		$this->assertSame([[]], $trusted->list('all_hidden', ['*']));

		// Wildcard '*' on a policy-restricted collection returns visible fields including policy-restricted ones,
		// while still omitting schema-hidden fields (internal_note).
		$trusted->create('posts', ['title' => 'Visible', 'owner_id' => 7, 'internal_note' => 'hidden-note'], $this->alice);
		$post = $trusted->get('posts', 1, ['*'], $this->bob);
		$this->assertArrayHasKey('owner_id', $post);
		$this->assertArrayNotHasKey('internal_note', $post);

		// Explicit selection of schema-hidden fields works in trusted mode.
		$this->assertSame(
			['id' => 1, 'secret' => 'top-secret', 'entries' => [['label' => 'Key 1', 'token' => 'tok-1']]],
			$trusted->get('vault', 1, ['id', 'secret', 'entries' => ['label', 'token']])
		);
		$this->assertSame([['secret' => 'only-hidden']], $trusted->list('all_hidden', ['secret']));
		$this->assertSame(['internal_note' => 'hidden-note'], $trusted->get('posts', 1, ['internal_note'], $this->bob));

		// Unknown fields and malformed relation selections still fail schema checks.
		foreach ([
			fn () => $trusted->list('vault', ['nonexistent']),
			fn () => $trusted->list('vault', ['title' => ['sub']]),
			fn () => $trusted->list('vault', ['entries' => 'not-an-array']),
			fn () => $trusted->create('vault', ['title' => 'Bad', 'nonexistent' => 1]),
		] as $invalid) {
			try {
				$invalid();
				$this->fail('Expected InvalidArgumentException for invalid schema selection or payload.');
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testPerformBypassesPoliciesWhilePreservingClaimsArgumentsAndScopes(): void
	{
		$trusted = $this->repository->withoutAuthorization();

		$trusted->create('posts', [
			'title' => 'Post 1',
			'owner_id' => 7,
			'internal_note' => 'hidden',
			'comments' => [['title' => 'Comment 1']],
		], $this->alice);
		$trusted->delete('posts', 1, $this->alice);

		// Default manager denies trash permissions (policy denies all SoftDeletePermission cases).
		$this->assertDenied(fn () => SoftDeletes::trashed($this->repository, 'posts', user: $this->bob));
		$this->assertDenied(fn () => SoftDeletes::restore($this->repository, 'posts', 1, $this->bob));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($this->repository, 'posts', 1, $this->bob));

		// Trusted mode bypasses policy checks, readableFields, covers(), and policy.owner,
		// while preserving TenantScoped and SoftDeletes scopes and '*' visibility.
		$this->assertSame([], SoftDeletes::trashed($trusted, 'posts', ['title'], $this->otherTenant));
		$this->assertDenied(fn () => SoftDeletes::restore($trusted, 'posts', 1, $this->otherTenant));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($trusted, 'posts', 1, $this->otherTenant));

		$trashed = SoftDeletes::trashed($trusted, 'posts', ['*', 'comments' => ['title']], $this->bob);
		$this->assertCount(1, $trashed);
		$this->assertSame('Post 1', $trashed[0]['title']);
		$this->assertSame(7, $trashed[0]['owner_id']);
		$this->assertArrayNotHasKey('internal_note', $trashed[0]);
		$this->assertSame([['title' => 'Comment 1']], $trashed[0]['comments']);

		// Restore and forceDelete still require trashed rows and run write/audit hooks.
		SoftDeletes::restore($trusted, 'posts', 1, $this->bob);
		$this->assertSame('Post 1', $trusted->get('posts', 1, ['title'], $this->bob)['title']);
		$this->assertDenied(fn () => SoftDeletes::restore($trusted, 'posts', 1, $this->bob));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($trusted, 'posts', 1, $this->bob));

		$trusted->delete('posts', 1, $this->bob);
		$force = SoftDeletes::forceDelete($trusted, 'posts', 1, $this->bob);
		$this->assertSame(RowEffectOperation::Delete, $force->getExecutedWrites()[0]->operation);
		$this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());

		// Independent behavior perform() works on policy-less collection, preserving operationScope & afterCommit.
		$preview = $this->service(TrustedPreviewBehavior::class);
		$trusted->create('drafts', ['title' => 'Draft']);
		$trusted->create('drafts', ['title' => 'Published']);
		$this->assertSame(['Draft', 'Published'], $preview->committed);
		$this->assertSame([['title' => 'Published']], $trusted->list('drafts', ['title']));
		$this->assertSame([['title' => 'Draft']], $trusted->perform('drafts', TrustedPreviewAction::Preview, fields: ['title']));

		// Behavior claim, raw Action rejection, argument checks, and empty translated update guard remain enforced.
		$this->assertDenied(fn () => SoftDeletes::forceDelete($trusted, 'unconfigured', 1), 401);
		$this->assertDenied(fn () => $trusted->perform('drafts', TrustedPreviewAction::Unknown), 401);
		$this->assertDenied(fn () => $trusted->perform('drafts', Action::Delete, key: 1), 401);

		foreach ([
			[SoftDeletePermission::ViewTrashed, 1, null],
			[SoftDeletePermission::Restore, null, null],
			[SoftDeletePermission::Restore, 1, ['title']],
			[SoftDeletePermission::ForceDelete, 1, ['title']],
		] as [$permission, $key, $fields]) {
			try {
				$trusted->perform('posts', $permission, $this->alice, $key, $fields);
				$this->fail('Expected invalid perform arguments to fail.');
			} catch (InvalidArgumentException $error) {
				$this->assertStringContainsString($permission->name, $error->getMessage());
			}
		}

		try {
			$trusted->perform('drafts', TrustedPreviewAction::EmptyUpdate, key: 2);
			$this->fail('Expected empty translated update to fail.');
		} catch (LogicException $error) {
			$this->assertStringContainsString(TrustedPreviewAction::EmptyUpdate->name, $error->getMessage());
		}
	}

	public function testAllBehaviorsAndValidationRemainEnforcedInTrustedMode(): void
	{
		$trusted = $this->repository->withoutAuthorization();
		$created = $this->clock->now();

		// TenantScoped: missing tenant denied, cross-tenant isolated, forged tenant_id and cross-tenant FK rejected.
		$this->assertDenied(fn () => $trusted->list('posts'), 401);
		$this->assertDenied(fn () => $trusted->create('posts', ['title' => 'No tenant']), 401);

		$trusted->create('posts', [
			'title' => 'Olá Mundo',
			'owner_id' => 7,
			'comments' => [['title' => 'First']],
		], $this->alice);
		$trusted->create('posts', ['title' => 'Ola Mundo', 'owner_id' => 8], $this->bob);
		$trusted->create('posts', ['title' => 'Ola Mundo', 'owner_id' => 9], $this->otherTenant);

		// Slug collisions grouped by tenant_id + forged slug rejected.
		$this->assertSame(['ola-mundo', 'ola-mundo-2'], array_column($trusted->list('posts', ['slug'], $this->alice), 'slug'));
		$this->assertSame('ola-mundo', $trusted->get('posts', 3, ['slug'], $this->otherTenant)['slug']);
		$this->assertDenied(fn () => $trusted->create('posts', ['title' => 'Bad', 'slug' => 'forged'], $this->alice));
		$this->assertDenied(fn () => $trusted->update('posts', 1, ['slug' => 'forged'], $this->alice));

		// Cross-tenant read/update/delete, forged tenant_id (root and nested), and cross-tenant belongsTo FK.
		$this->assertNull($trusted->get('posts', 1, ['id'], $this->otherTenant));
		$this->assertDenied(fn () => $trusted->update('posts', 1, ['title' => 'Hacked'], $this->otherTenant));
		$this->assertDenied(fn () => $trusted->delete('posts', 1, $this->otherTenant));
		$this->assertDenied(fn () => $trusted->create('posts', ['title' => 'Forge', 'tenant_id' => 2], $this->alice));
		$this->assertDenied(fn () => $trusted->update('posts', 1, ['tenant_id' => 2], $this->alice));
		$this->assertDenied(fn () => $trusted->create('posts', [
			'title' => 'Forge Child',
			'comments' => [['title' => 'Child', 'tenant_id' => 2]],
		], $this->alice));
		$this->assertDenied(fn () => $trusted->create('comments', ['post_id' => 1, 'title' => 'Cross FK'], $this->otherTenant));
		$trusted->create('comments', ['post_id' => 3, 'title' => 'Tenant 2 comment'], $this->otherTenant);
		$this->assertDenied(fn () => $trusted->update('comments', 2, ['post_id' => 1], $this->otherTenant));

		// SoftDeletes: direct deleted_at writes rejected; ordinary delete soft-deletes and hides row.
		$this->assertDenied(fn () => $trusted->create('posts', ['title' => 'Pre-deleted', 'deleted_at' => $created], $this->alice));
		$this->assertDenied(fn () => $trusted->update('posts', 1, ['deleted_at' => $created], $this->alice));
		$deleteWrite = $trusted->delete('posts', 2, $this->bob)->getExecutedWrites()[0];
		$this->assertSame(RowEffectOperation::Update, $deleteWrite->operation);
		$this->assertTrue($deleteWrite->removesRecord);
		$this->assertNull($trusted->get('posts', 2, ['id'], $this->bob));
		$this->assertDenied(fn () => $trusted->update('posts', 2, ['title' => 'Dead'], $this->bob));

		// Timestamps & Blameable: server stamps inserts/updates, null actor for guest, immutable creation guards.
		$trusted->create('notes', [
			'title' => 'Note 1',
			'created_by' => 999,
			'updated_by' => 999,
			'created_at' => $created->modify('-1 day'),
		], $this->alice);
		$note = $trusted->get('notes', 1);
		$this->assertSame(7, $note['created_by']);
		$this->assertSame(7, $note['updated_by']);
		$this->assertEquals($created, $note['created_at']);
		$this->assertEquals($created, $note['updated_at']);

		$this->clock->time = $created->modify('+1 hour');
		$trusted->update('notes', 1, ['title' => 'Edited']);
		$note = $trusted->get('notes', 1);
		$this->assertSame(7, $note['created_by']);
		$this->assertNull($note['updated_by']);
		$this->assertEquals($created, $note['created_at']);
		$this->assertEquals($this->clock->now(), $note['updated_at']);
		$this->assertDenied(fn () => $trusted->update('notes', 1, ['created_by' => 1]), 401);
		$this->assertDenied(fn () => $trusted->update('notes', 1, ['created_at' => $this->clock->now()]), 401);

		// ExecutedWriteValidator: invalid root or nested child rolls back transaction and strict audit log.
		$auditCountBefore = count($trusted->list('audit_logs'));
		$this->assertGreaterThan(0, $auditCountBefore);

		try {
			$trusted->create('posts', ['title' => ''], $this->alice);
			$this->fail('Expected ValidationFailedException on invalid root field.');
		} catch (ValidationFailedException $error) {
			$this->assertArrayHasKey('title', $error->getErrors());
		}

		try {
			$trusted->create('posts', [
				'title' => 'Valid Parent',
				'comments' => [['title' => '']],
			], $this->alice);
			$this->fail('Expected ValidationFailedException on invalid nested child.');
		} catch (ValidationFailedException $error) {
			$this->assertArrayHasKey('title', $error->getErrors());
		}
		$this->assertFalse($this->pdo->inTransaction());
		$this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());
		$this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn());
		$this->assertCount($auditCountBefore, $trusted->list('audit_logs'));

		// Auditable: strict failure rolls back graph, best-effort leaves write committed.
		$this->pdo->exec('DROP TABLE audit_logs');

		try {
			$trusted->create('posts', ['title' => 'Strict Rollback'], $this->alice);
			$this->fail('Expected strict audit failure.');
		} catch (Throwable $error) {
			$this->assertStringContainsString('audit_logs', $error->getMessage());
		}
		$this->assertFalse($this->pdo->inTransaction());
		$this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());

		$trusted->create('notes', ['title' => 'Best Effort Still Commits']);
		$this->assertSame('Best Effort Still Commits', $trusted->get('notes', 2, ['title'])['title']);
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

final class TrustedDefinitions extends AbstractExtension
{
	#[On]
	public function configure(DataDefinitionConfigureEvent $event): void
	{
		foreach (['unconfigured', 'posts', 'comments', 'tags', 'notes', 'drafts'] as $name) {
			$event->registry->collection($name)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->validation('required')->end();
		}

		$event->registry->collection('posts')
			->field('owner_id', 'int')->nullable(true)->end()
			->field('internal_note', 'string')->nullable(true)->hidden(true)->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end()
			->relation('tags', M2MRelation::class)->collection('tags')
				->innerKey('id')->outerKey('id')
				->through('post_tags')->innerKey('post_id')->outerKey('tag_id')->end()->end();

		$event->registry->collection('comments')
			->field('post_id', 'int')->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->foreignKey(false)->end();

		$event->registry->collection('post_tags')->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->field('active', 'int')->default(1)->end()
			->field('owner_id', 'int')->nullable(true)->end();

		$event->registry->collection('vault')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->validation('required')->end()
			->field('secret', 'string')->hidden(true)->end()
			->hasMany('entries', 'vault_entries')->innerKey('id')->outerKey('vault_id')->end();

		$event->registry->collection('vault_entries')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('vault_id', 'int')->end()
			->field('label', 'string')->validation('required')->end()
			->field('token', 'string')->hidden(true)->end();

		$event->registry->collection('all_hidden')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->hidden(true)->end()
			->field('secret', 'string')->hidden(true)->end();

		$event->registry->use(TenantScoped::class, only: ['posts', 'comments']);
		$event->registry->use(SoftDeletes::class, only: ['posts', 'comments']);
		$event->registry->use(Timestamps::class, only: ['posts', 'comments', 'notes']);
		$event->registry->use(Blameable::class, only: ['posts', 'comments', 'notes']);
		$event->registry->use(Slug::class, ['uniqueBy' => 'tenant_id'], only: ['posts', 'comments']);
		$event->registry->use(Auditable::class, only: ['posts', 'comments', 'notes']);

		$event->registry->collection('posts')
			->policy(TrustedPostPolicy::class)
			->use(Auditable::class, ['failSilently' => false]);
		$event->registry->collection('comments')->policy(TrustedDenyAllPolicy::class);
		$event->registry->collection('post_tags')
			->policy(TrustedMembershipPolicy::class)
			->use(TrustedMembershipBehavior::class);
		$event->registry->collection('drafts')->use(TrustedPreviewBehavior::class);
	}
}

final class TrustedPostPolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		if ($context->user === null || $context->permission instanceof SoftDeletePermission) {
			return false;
		}

		return null;
	}

	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function readableFields(OperationContext $context): array
	{
		return ['title'];
	}

	public function writableFields(OperationContext $context): array
	{
		return ['title'];
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('owner', static fn (FieldSourceInterface $row) =>
			x()->eq($row->field('owner_id'), $user?->getId()));
	}
}

final class TrustedDenyAllPolicy extends AbstractPolicy
{
}

final class TrustedMembershipPolicy extends AbstractPolicy
{
	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('owner', static fn (FieldSourceInterface $row) =>
			x()->eq($row->field('owner_id'), $user?->getId()));
	}
}

final class TrustedMembershipBehavior extends Behavior
{
	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('active', static fn (FieldSourceInterface $row) =>
			x()->eq($row->field('active'), 1));
	}
}

enum TrustedPreviewAction
{
	case Preview;
	case EmptyUpdate;
	case Unknown;
}

final class TrustedPreviewBehavior extends Behavior
{
	public array $committed = [];

	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		return match ($permission) {
			TrustedPreviewAction::Preview => Action::List,
			TrustedPreviewAction::EmptyUpdate => Action::Update,
			default => null,
		};
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): Scope
	{
		$title = $context->permission === TrustedPreviewAction::Preview ? 'Draft' : 'Published';

		return new Scope('preview', static fn (FieldSourceInterface $row) =>
			x()->eq($row->field('title'), $title));
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->committed[] = $write->values['title'];
	}
}

final class TrustedTenantResolver implements TenantResolverInterface
{
	public function resolve(mixed $user): int|string|null
	{
		return $user?->tenant;
	}
}

final class TrustedClock extends Clock
{
	public DateTimeImmutable $time;

	public function __construct()
	{
		$this->time = new DateTimeImmutable('2026-06-01 12:00:00');
	}

	public function now(): DateTimeImmutable
	{
		return $this->time;
	}
}
