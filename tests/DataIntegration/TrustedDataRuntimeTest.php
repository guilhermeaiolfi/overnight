<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use ON\Auth\User\StandardUser;
use ON\Data\Behavior\Auditable;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\Blameable;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\SoftDeletePermission;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Behavior\Timestamps;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\QueryScopePlanner;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\On;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use ON\Validation\ValidationFailedException;
use PDO;
use Throwable;
use UnitEnum;

final class TrustedDataRuntimeTest extends TestCase
{
	private DataRuntime $runtime;
	private Registry $registry;
	private ExecutedWriteValidator $validator;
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

		$this->runtime = $app->dataRuntime()->withValidator($app->service(ExecutedWriteValidator::class));
		$this->registry = $app->registry();
		$this->validator = $app->service(ExecutedWriteValidator::class);
		$this->pdo = $app->pdo();
	}

	public function testWithoutAuthorizationIsImmutableAndDoesNotWeakenAuthorizedRuntime(): void
	{
		$authorized = $this->runtime->forUser($this->alice);
		$trusted = $authorized->withoutAuthorization();

		$this->assertNotSame($authorized, $trusted);
		$this->assertSame($trusted, $trusted->withoutAuthorization());

		$this->assertDenied(fn () => $this->listRows($this->runtime->forUser(null), 'unconfigured'), guest: true);
		$this->assertDenied(fn () => $this->createRow($authorized, 'unconfigured', ['title' => 'Blocked']));

		$this->createRow($trusted, 'unconfigured', ['title' => 'Allowed']);
		$this->assertSame([['id' => 1, 'title' => 'Allowed']], $this->listRows($trusted, 'unconfigured'));

		// Using $trusted must never weaken $authorized or $this->runtime->forUser(...) instances.
		$this->assertDenied(fn () => $this->listRows($this->runtime->forUser(null), 'unconfigured'), guest: true);
		$this->assertDenied(fn () => $this->listRows($authorized, 'unconfigured'));
		$this->assertDenied(fn () => $this->getRow($authorized, 'unconfigured', 1));
		$this->assertDenied(fn () => $this->updateRow($authorized, 'unconfigured', 1, ['title' => 'Nope']));
		$this->assertDenied(fn () => $this->deleteRow($authorized, 'unconfigured', 1));

		// QueryScopePlanner keeps behavior scopes and omits policy.* when includePolicies is false.
		$posts = $this->col('posts');
		$planner = new QueryScopePlanner(
			$this->service(BehaviorResolver::class),
			new PolicyResolver(new ContainerServiceResolver($this->testApp()->container())),
		);
		$withPolicies = $planner->plan(ScopeSet::empty(), [$posts], $this->alice);
		$withoutPolicies = $planner->plan(ScopeSet::empty(), [$posts], $this->alice, includePolicies: false);
		$this->assertSame(['scope.tenant', 'scope.live', 'policy.owner'], array_column($withPolicies->getScopes()->forCollection($posts), 'name'));
		$this->assertSame(['scope.tenant', 'scope.live'], array_column($withoutPolicies->getScopes()->forCollection($posts), 'name'));
	}

	public function testBypassesPoliciesOnPolicyLessAndRestrictedCollectionsIncludingNestedGraphs(): void
	{
		$trustedGuest = $this->runtime;
		$trustedAlice = $this->trustedFor($this->alice);
		$trustedBob = $this->trustedFor($this->bob);
		$authAlice = $this->runtime->forUser($this->alice);
		$authBob = $this->runtime->forUser($this->bob);

		// Policy-less collection full CRUD as guest (null user) on raw trusted runtime.
		$created = $this->createRow($trustedGuest, 'unconfigured', ['title' => 'First']);
		$key = $created->getExecutedWrites()[0]->getKey();
		$this->assertNotNull($key);
		$this->assertSame(['id' => 1, 'title' => 'First'], $this->getRow($trustedGuest, 'unconfigured', $key->getValue()));
		$this->updateRow($trustedGuest, 'unconfigured', $key->getValue(), ['title' => 'Updated']);
		$this->assertSame([['id' => 1, 'title' => 'Updated']], $this->listRows($trustedGuest, 'unconfigured'));
		$this->deleteRow($trustedGuest, 'unconfigured', $key->getValue());
		$this->assertNull($this->getRow($trustedGuest, 'unconfigured', $key->getValue()));

		// Policy-restricted root + deny-all child + policy-less M2M target + scoped membership.
		$this->assertDenied(fn () => $this->createRow($authAlice, 'posts', [
			'title' => 'Alice post',
			'owner_id' => 7,
			'comments' => [['title' => 'Reply']],
		]));

		$this->createRow($trustedAlice, 'posts', [
			'title' => 'Alice post',
			'owner_id' => 7,
			'internal_note' => 'secret-note',
			'comments' => [['title' => 'Reply']],
			'tags' => [['title' => 'News']],
		]);

		// Add a tag whose membership row fails behavior scope (active = 0, owner_id = 8)
		// and a tag whose membership row fails policy scope (active = 1, owner_id = 7) for Bob.
		$this->createRow($trustedGuest, 'tags', ['title' => 'InactiveLink']);
		$this->createRow($trustedGuest, 'tags', ['title' => 'OtherOwnerLink']);
		$this->pdo->exec('INSERT INTO post_tags (post_id, tag_id, active, owner_id) VALUES (1, 2, 0, 8), (1, 3, 1, 7)');

		// Bob (same tenant, different owner) is scoped out and field/relation-restricted on authorized runtime.
		$this->assertSame([], $this->listRows($authBob, 'posts', ['title']));
		$this->assertNull($this->getRow($authBob, 'posts', 1, ['title']));
		$this->assertDenied(fn () => $this->getRow($authAlice, 'posts', 1, ['owner_id']));
		$this->assertDenied(fn () => $this->listRows($authAlice, 'posts', ['comments' => ['title']]));
		$this->assertDenied(fn () => $this->deleteRow($authAlice, 'posts', 1));

		// Under trusted mode, Bob bypasses policy.owner, readableFields, covers(), and comment deny-all policy,
		// while M2M membership behavior scope (active = 1) is still enforced (excluding InactiveLink)
		// and membership policy scope (policy.owner) is bypassed (including OtherOwnerLink).
		$rows = $this->listRows($trustedBob, 'posts', ['id', 'title', 'owner_id', 'comments' => ['title'], 'tags' => ['title']]);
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
			$this->listRows($trustedBob, 'comments', ['title', 'post' => ['title', 'owner_id']])
		);

		// Bob can update (including policy-restricted fields and nested child inserts) and delete Alice's post.
		$this->updateRow($trustedBob, 'posts', 1, [
			'owner_id' => 8,
			'comments' => [['title' => 'Second']],
		]);
		$this->assertSame(
			['owner_id' => 8, 'comments' => [['title' => 'Reply'], ['title' => 'Second']]],
			$this->getRow($trustedBob, 'posts', 1, ['owner_id', 'comments' => ['title']])
		);

		$this->deleteRow($trustedBob, 'posts', 1);
		$this->assertNull($this->getRow($trustedBob, 'posts', 1, ['id']));
	}

	public function testWildcardReadsPreserveSchemaVisibilityWhileExplicitSelectionRespectsSchema(): void
	{
		$trusted = $this->runtime;
		$trustedAlice = $this->trustedFor($this->alice);
		$trustedBob = $this->trustedFor($this->bob);

		$this->createRow($trusted, 'vault', [
			'title' => 'Main',
			'secret' => 'top-secret',
			'entries' => [['label' => 'Key 1', 'token' => 'tok-1']],
		]);
		$this->createRow($trusted, 'all_hidden', ['secret' => 'only-hidden']);

		// Wildcard '*' omits hidden(true) fields on root and nested collections.
		$this->assertSame([[
			'id' => 1,
			'title' => 'Main',
			'entries' => [['id' => 1, 'vault_id' => 1, 'label' => 'Key 1']],
		]], $this->listRows($trusted, 'vault', ['*', 'entries' => ['*']]));
		$this->assertSame([
			'id' => 1,
			'title' => 'Main',
			'entries' => [['id' => 1, 'vault_id' => 1, 'label' => 'Key 1']],
		], $this->getRow($trusted, 'vault', 1, ['*', 'entries']));
		$this->assertSame([[]], $this->listRows($trusted, 'all_hidden', ['*']));

		// Wildcard '*' on a policy-restricted collection returns visible fields including policy-restricted ones,
		// while still omitting schema-hidden fields (internal_note).
		$this->createRow($trustedAlice, 'posts', ['title' => 'Visible', 'owner_id' => 7, 'internal_note' => 'hidden-note']);
		$post = $this->getRow($trustedBob, 'posts', 1, ['*']);
		$this->assertArrayHasKey('owner_id', $post);
		$this->assertArrayNotHasKey('internal_note', $post);

		// Explicit selection of schema-hidden fields works in trusted mode.
		$this->assertSame(
			['id' => 1, 'secret' => 'top-secret', 'entries' => [['label' => 'Key 1', 'token' => 'tok-1']]],
			$this->getRow($trusted, 'vault', 1, ['id', 'secret', 'entries' => ['label', 'token']])
		);
		$this->assertSame([['secret' => 'only-hidden']], $this->listRows($trusted, 'all_hidden', ['secret']));
		$this->assertSame(['internal_note' => 'hidden-note'], $this->getRow($trustedBob, 'posts', 1, ['internal_note']));

		// Unknown fields and invalid payloads still fail schema checks.
		foreach ([
			fn () => $this->listRows($trusted, 'vault', ['nonexistent']),
			fn () => $this->createRow($trusted, 'vault', ['title' => 'Bad', 'nonexistent' => 1]),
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
		$posts = $this->col('posts');
		$drafts = $this->col('drafts');
		$unconfigured = $this->col('unconfigured');
		$trustedGuest = $this->runtime;
		$trustedAlice = $this->trustedFor($this->alice);
		$trustedBob = $this->trustedFor($this->bob);
		$trustedOther = $this->trustedFor($this->otherTenant);
		$authBob = $this->runtime->forUser($this->bob);

		$this->createRow($trustedAlice, 'posts', [
			'title' => 'Post 1',
			'owner_id' => 7,
			'internal_note' => 'hidden',
			'comments' => [['title' => 'Comment 1']],
		]);
		$this->deleteRow($trustedAlice, 'posts', 1);

		// Authorized runtime denies trash permissions (policy denies all SoftDeletePermission cases).
		$this->assertDenied(fn () => SoftDeletes::trashed($authBob, $posts)->fetchAll());
		$this->assertDenied(fn () => SoftDeletes::restore($authBob, $posts, 1));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($authBob, $posts, 1));

		// Trusted mode bypasses policy checks, readableFields, covers(), and policy.owner,
		// while preserving TenantScoped and SoftDeletes scopes and '*' visibility.
		$this->assertSame([], $this->listRows($trustedOther, 'posts', ['title'], SoftDeletePermission::ViewTrashed));
		$this->assertDenied(fn () => SoftDeletes::restore($trustedOther, $posts, 1));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($trustedOther, $posts, 1));

		$trashed = $this->listRows($trustedBob, 'posts', ['*', 'comments' => ['title']], SoftDeletePermission::ViewTrashed);
		$this->assertCount(1, $trashed);
		$this->assertSame('Post 1', $trashed[0]['title']);
		$this->assertSame(7, $trashed[0]['owner_id']);
		$this->assertArrayNotHasKey('internal_note', $trashed[0]);
		$this->assertSame([['title' => 'Comment 1']], $trashed[0]['comments']);

		// Restore and forceDelete still require trashed rows and run write/audit hooks.
		SoftDeletes::restore($trustedBob, $posts, 1);
		$this->assertSame('Post 1', $this->getRow($trustedBob, 'posts', 1, ['title'])['title']);
		$this->assertDenied(fn () => SoftDeletes::restore($trustedBob, $posts, 1));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($trustedBob, $posts, 1));

		$this->deleteRow($trustedBob, 'posts', 1);
		$force = SoftDeletes::forceDelete($trustedBob, $posts, 1);
		$this->assertSame(RowEffectOperation::Delete, $force->getExecutedWrites()[0]->operation);
		$this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());

		// Independent behavior permission works on policy-less collection, preserving operationScope & afterCommit.
		$preview = $this->service(TrustedPreviewBehavior::class);
		$this->createRow($trustedGuest, 'drafts', ['title' => 'Draft']);
		$this->createRow($trustedGuest, 'drafts', ['title' => 'Published']);
		$this->assertSame(['Draft', 'Published'], $preview->committed);
		$this->assertSame([['title' => 'Published']], $this->listRows($trustedGuest, 'drafts', ['title']));
		$this->assertSame([['title' => 'Draft']], $this->listRows($trustedGuest, 'drafts', ['title'], TrustedPreviewAction::Preview));

		// Behavior claim, raw Action rejection, and empty translated update guard remain enforced.
		$this->assertDenied(fn () => SoftDeletes::forceDelete($trustedGuest, $unconfigured, 1), guest: true);
		$this->assertDenied(fn () => $this->listRows($trustedGuest, 'drafts', permission: TrustedPreviewAction::Unknown), guest: true);
		$this->assertDenied(function () use ($trustedGuest, $drafts): void {
			$session = $trustedGuest->session();
			$session->perform($drafts, Action::Delete, 1);
			$session->flush();
		}, guest: true);

		try {
			$session = $trustedGuest->session();
			$session->perform($drafts, TrustedPreviewAction::EmptyUpdate, 2);
			$session->flush();
			$this->fail('Expected empty translated update to fail.');
		} catch (LogicException $error) {
			$this->assertStringContainsString(TrustedPreviewAction::EmptyUpdate->name, $error->getMessage());
		}
	}

	public function testAllBehaviorsAndValidationRemainEnforcedInTrustedMode(): void
	{
		$trustedGuest = $this->runtime;
		$trustedAlice = $this->trustedFor($this->alice);
		$trustedBob = $this->trustedFor($this->bob);
		$trustedOther = $this->trustedFor($this->otherTenant);
		$created = $this->clock->now();

		// TenantScoped: missing tenant denied, cross-tenant isolated, forged tenant_id and cross-tenant FK rejected.
		$this->assertDenied(fn () => $this->listRows($trustedGuest, 'posts'), guest: true);
		$this->assertDenied(fn () => $this->createRow($trustedGuest, 'posts', ['title' => 'No tenant']), guest: true);

		$this->createRow($trustedAlice, 'posts', [
			'title' => 'Olá Mundo',
			'owner_id' => 7,
			'comments' => [['title' => 'First']],
		]);
		$this->createRow($trustedBob, 'posts', ['title' => 'Ola Mundo', 'owner_id' => 8]);
		$this->createRow($trustedOther, 'posts', ['title' => 'Ola Mundo', 'owner_id' => 9]);

		// Slug collisions grouped by tenant_id + forged slug rejected.
		$this->assertSame(['ola-mundo', 'ola-mundo-2'], array_column($this->listRows($trustedAlice, 'posts', ['slug']), 'slug'));
		$this->assertSame('ola-mundo', $this->getRow($trustedOther, 'posts', 3, ['slug'])['slug']);
		$this->assertDenied(fn () => $this->createRow($trustedAlice, 'posts', ['title' => 'Bad', 'slug' => 'forged']));
		$this->assertDenied(fn () => $this->updateRow($trustedAlice, 'posts', 1, ['slug' => 'forged']));

		// Cross-tenant read/update/delete, forged tenant_id (root and nested), and cross-tenant belongsTo FK.
		$this->assertNull($this->getRow($trustedOther, 'posts', 1, ['id']));
		$this->assertDenied(fn () => $this->updateRow($trustedOther, 'posts', 1, ['title' => 'Hacked']));
		$this->assertDenied(fn () => $this->deleteRow($trustedOther, 'posts', 1));
		$this->assertDenied(fn () => $this->createRow($trustedAlice, 'posts', ['title' => 'Forge', 'tenant_id' => 2]));
		$this->assertDenied(fn () => $this->updateRow($trustedAlice, 'posts', 1, ['tenant_id' => 2]));
		$this->assertDenied(fn () => $this->createRow($trustedAlice, 'posts', [
			'title' => 'Forge Child',
			'comments' => [['title' => 'Child', 'tenant_id' => 2]],
		]));
		$this->assertDenied(fn () => $this->createRow($trustedOther, 'comments', ['post_id' => 1, 'title' => 'Cross FK']));
		$this->createRow($trustedOther, 'comments', ['post_id' => 3, 'title' => 'Tenant 2 comment']);
		$this->assertDenied(fn () => $this->updateRow($trustedOther, 'comments', 2, ['post_id' => 1]));

		// SoftDeletes: direct deleted_at writes rejected; ordinary delete soft-deletes and hides row.
		$this->assertDenied(fn () => $this->createRow($trustedAlice, 'posts', ['title' => 'Pre-deleted', 'deleted_at' => $created]));
		$this->assertDenied(fn () => $this->updateRow($trustedAlice, 'posts', 1, ['deleted_at' => $created]));
		$deleteWrite = $this->deleteRow($trustedBob, 'posts', 2)->getExecutedWrites()[0];
		$this->assertSame(RowEffectOperation::Update, $deleteWrite->operation);
		$this->assertTrue($deleteWrite->removesRecord);
		$this->assertNull($this->getRow($trustedBob, 'posts', 2, ['id']));
		$this->assertDenied(fn () => $this->updateRow($trustedBob, 'posts', 2, ['title' => 'Dead']));

		// Timestamps & Blameable: server stamps inserts/updates, null actor for guest, immutable creation guards.
		$this->createRow($trustedAlice, 'notes', [
			'title' => 'Note 1',
			'created_by' => 999,
			'updated_by' => 999,
			'created_at' => $created->modify('-1 day'),
		]);
		$note = $this->getRow($trustedGuest, 'notes', 1);
		$this->assertSame(7, $note['created_by']);
		$this->assertSame(7, $note['updated_by']);
		$this->assertEquals($created, $note['created_at']);
		$this->assertEquals($created, $note['updated_at']);

		$this->clock->time = $created->modify('+1 hour');
		$this->updateRow($trustedGuest, 'notes', 1, ['title' => 'Edited']);
		$note = $this->getRow($trustedGuest, 'notes', 1);
		$this->assertSame(7, $note['created_by']);
		$this->assertNull($note['updated_by']);
		$this->assertEquals($created, $note['created_at']);
		$this->assertEquals($this->clock->now(), $note['updated_at']);
		$this->assertDenied(fn () => $this->updateRow($trustedGuest, 'notes', 1, ['created_by' => 1]), guest: true);
		$this->assertDenied(fn () => $this->updateRow($trustedGuest, 'notes', 1, ['created_at' => $this->clock->now()]), guest: true);

		// ExecutedWriteValidator: invalid root or nested child rolls back transaction and strict audit log.
		$auditCountBefore = count($this->listRows($trustedGuest, 'audit_logs'));
		$this->assertGreaterThan(0, $auditCountBefore);

		try {
			$this->createRow($trustedAlice, 'posts', ['title' => '']);
			$this->fail('Expected ValidationFailedException on invalid root field.');
		} catch (ValidationFailedException $error) {
			$this->assertArrayHasKey('title', $error->getErrors());
		}

		try {
			$this->createRow($trustedAlice, 'posts', [
				'title' => 'Valid Parent',
				'comments' => [['title' => '']],
			]);
			$this->fail('Expected ValidationFailedException on invalid nested child.');
		} catch (ValidationFailedException $error) {
			$this->assertArrayHasKey('title', $error->getErrors());
		}
		$this->assertFalse($this->pdo->inTransaction());
		$this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());
		$this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn());
		$this->assertCount($auditCountBefore, $this->listRows($trustedGuest, 'audit_logs'));

		// Auditable: strict failure rolls back graph, best-effort leaves write committed.
		$this->pdo->exec('DROP TABLE audit_logs');

		try {
			$this->createRow($trustedAlice, 'posts', ['title' => 'Strict Rollback']);
			$this->fail('Expected strict audit failure.');
		} catch (Throwable $error) {
			$this->assertStringContainsString('audit_logs', $error->getMessage());
		}
		$this->assertFalse($this->pdo->inTransaction());
		$this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());

		$this->createRow($trustedGuest, 'notes', ['title' => 'Best Effort Still Commits']);
		$this->assertSame('Best Effort Still Commits', $this->getRow($trustedGuest, 'notes', 2, ['title'])['title']);
	}

	public function testWithoutBehaviorsDisablesSpecificOrAllBehaviorsOnlyOnTrustedRuntime(): void
	{
		$authorized = $this->runtime->forUser($this->alice);

		try {
			$authorized->withoutBehaviors();
			$this->fail('Expected LogicException when disabling behaviors on authorized runtime.');
		} catch (LogicException) {
			$this->addToAssertionCount(1);
		}

		$this->createRow($this->trustedFor($this->alice), 'posts', ['title' => 'Tenant 1', 'owner_id' => 7]);
		$this->createRow($this->trustedFor($this->otherTenant), 'posts', ['title' => 'Tenant 2', 'owner_id' => 9]);

		// Maintenance read disabling TenantScoped sees both tenants' live rows.
		$maintenance = $this->runtime->withoutBehaviors(TenantScoped::class);
		$rows = $this->listRows($maintenance, 'posts', ['title']);
		$this->assertSame([['title' => 'Tenant 1'], ['title' => 'Tenant 2']], $rows);
	}

	private function col(string $name): CollectionInterface
	{
		return $this->registry->getCollection($name);
	}

	private function trustedFor(mixed $user): DataRuntime
	{
		return $this->runtime->forUser($user)->withoutAuthorization()->withValidator($this->validator);
	}

	/** @param array<string, mixed> $data */
	private function createRow(DataRuntime $runtime, string $collection, array $data): FlushResult
	{
		$session = $runtime->session();
		$session->create($data, $this->col($collection));

		return $session->flush();
	}

	/** @param array<string, mixed> $data */
	private function updateRow(DataRuntime $runtime, string $collection, int|string $id, array $data): FlushResult
	{
		$session = $runtime->session();
		$session->update(['id' => $id, ...$data], $this->col($collection));

		return $session->flush();
	}

	private function deleteRow(DataRuntime $runtime, string $collection, int|string $id): FlushResult
	{
		$session = $runtime->session();
		$session->remove($session->identify($this->col($collection), $id));

		return $session->flush();
	}

	/**
	 * @param array<string|int, mixed>|null $fields
	 * @return list<array<string, mixed>>
	 */
	private function listRows(DataRuntime $runtime, string $collection, ?array $fields = null, ?UnitEnum $permission = null): array
	{
		$query = $runtime->query($this->col($collection), permission: $permission);
		if ($fields !== null) {
			$this->applySourceSelection($query, $fields);
		}

		return $query->fetchAll();
	}

	/**
	 * @param array<string|int, mixed>|null $fields
	 * @return array<string, mixed>|null
	 */
	private function getRow(DataRuntime $runtime, string $collection, int|string $id, ?array $fields = null): ?array
	{
		$query = $runtime->query($this->col($collection));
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

final class TrustedDefinitions extends AbstractExtension
{
	#[On]
	public function configure(DataDefinitionConfigureEvent $event): void
	{
		foreach (['unconfigured', 'posts', 'comments', 'tags', 'notes', 'drafts'] as $name) {
			$event->definitions->collection($name)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->validation('required')->end();
		}

		$event->definitions->collection('posts')
			->field('owner_id', 'int')->nullable(true)->end()
			->field('internal_note', 'string')->nullable(true)->hidden(true)->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end()
			->relation('tags', M2MRelation::class)->collection('tags')
				->innerKey('id')->outerKey('id')
				->through('post_tags')->innerKey('post_id')->outerKey('tag_id')->end()->end();

		$event->definitions->collection('comments')
			->field('post_id', 'int')->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->foreignKey(false)->end();

		$event->definitions->collection('post_tags')->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->field('active', 'int')->default(1)->end()
			->field('owner_id', 'int')->nullable(true)->end();

		$event->definitions->collection('vault')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->validation('required')->end()
			->field('secret', 'string')->hidden(true)->end()
			->hasMany('entries', 'vault_entries')->innerKey('id')->outerKey('vault_id')->end();

		$event->definitions->collection('vault_entries')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('vault_id', 'int')->end()
			->field('label', 'string')->validation('required')->end()
			->field('token', 'string')->hidden(true)->end();

		$event->definitions->collection('all_hidden')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->hidden(true)->end()
			->field('secret', 'string')->hidden(true)->end();

		$event->definitions->use(TenantScoped::class, only: ['posts', 'comments']);
		$event->definitions->use(SoftDeletes::class, only: ['posts', 'comments']);
		$event->definitions->use(Timestamps::class, only: ['posts', 'comments', 'notes']);
		$event->definitions->use(Blameable::class, only: ['posts', 'comments', 'notes']);
		$event->definitions->use(Slug::class, ['uniqueBy' => 'tenant_id'], only: ['posts', 'comments']);
		$event->definitions->use(Auditable::class, only: ['posts', 'comments', 'notes']);

		$event->definitions->collection('posts')
			->policy(TrustedPostPolicy::class)
			->use(Auditable::class, ['failSilently' => false]);
		$event->definitions->collection('comments')->policy(TrustedDenyAllPolicy::class);
		$event->definitions->collection('post_tags')
			->policy(TrustedMembershipPolicy::class)
			->use(TrustedMembershipBehavior::class);
		$event->definitions->collection('drafts')->use(TrustedPreviewBehavior::class);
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
