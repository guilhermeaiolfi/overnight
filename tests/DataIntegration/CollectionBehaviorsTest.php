<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use ON\Application;
use ON\Auth\AbstractPolicy;
use ON\Auth\Action;
use ON\Auth\AllowAllPolicy;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\TenantResolverInterface;
use ON\Auth\User\StandardUser;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\Behavior\Auditable;
use ON\DataIntegration\Behavior\Blameable;
use ON\DataIntegration\Behavior\Clock;
use ON\DataIntegration\Behavior\Slug;
use ON\DataIntegration\Behavior\SoftDeletePermission;
use ON\DataIntegration\Behavior\SoftDeletes;
use ON\DataIntegration\Behavior\TenantScoped;
use ON\DataIntegration\Behavior\Timestamps;
use ON\DataIntegration\BehaviorCompiler;
use ON\DataIntegration\DataExtension;
use ON\DataIntegration\Definition\DefinitionCache;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\DataIntegration\OperationContext;
use ON\DataIntegration\RepositoryManager;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\On;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use ON\Validation\ValidationFailedException;
use PDO;
use Throwable;
use UnitEnum;

final class CollectionBehaviorsTest extends TestCase
{
	private RepositoryManager $repository;
	private StandardUser $admin;
	private StandardUser $other;
	private FrozenClock $clock;
	private PDO $pdo;

	protected function setUp(): void
	{
		$this->admin = new StandardUser(['id' => 7, 'tenant' => 1]);
		$this->other = new StandardUser(['id' => 7, 'tenant' => 2]);
		$this->clock = new FrozenClock();
		$this->boot();
	}

	private function boot(?string $cache = null): void
	{
		$app = $this->bootApp(fn (TestApplicationBuilder $builder) => $builder
			->withSqlite()->debug($cache === null)
			->withExtension(DataExtension::class, ['cache_file' => $cache])
			->withExtension(BehaviorDefinitions::class)
			->fake(Clock::class, $this->clock)
			->fake(TenantResolverInterface::class, new TestTenantResolver()));
		$this->repository = $app->service(RepositoryManager::class);
		$this->pdo = $app->pdo();
	}

	public function testColdAndWarmRegistrationsRunThroughTheRepository(): void
	{
		$file = sys_get_temp_dir() . '/overnight-builtins-' . bin2hex(random_bytes(8)) . '.php';
		$cache = new DefinitionCache($file);

		try {
			foreach ([1, 0] as $calls) {
				$this->boot($file);
				$this->assertSame($calls, $this->service(PreviewBehavior::class)->calls);
				$this->assertTrue($cache->exists());
				$this->assertTrue($this->testApp()->registry()->getCollection('audit_logs')->isHidden());
				$this->repository->create('posts', ['title' => 'News'], $this->admin);
				$row = $this->repository->get('posts', 1, user: $this->admin);
				$this->assertSame('news', $row['slug']);
				$this->assertSame(1, $row['tenant_id']);
				$this->assertSame(7, $row['created_by']);
				$this->assertEquals($this->clock->now(), $row['created_at']);
				$this->repository->delete('posts', 1, $this->admin);
				$this->assertNull($this->repository->get('posts', 1, user: $this->admin));
				$this->assertSame(['insert', 'delete'], $this->pdo->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
				$this->repository->create('plain', ['title' => 'Plain']);
				$this->assertSame([['id' => 1, 'title' => 'Plain']], $this->repository->list('plain'));
				$this->assertSame([], $this->repository->perform('plain', PreviewAction::Preview));
			}
		} finally {
			$cache->clear();
		}
	}

	public function testDefinitionsCanCompileWithoutOpeningADatabase(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withData()->withoutDatabase()->withExtension(BehaviorDefinitions::class)
			->fake(TenantResolverInterface::class, new TestTenantResolver()));
		$this->assertTrue($app->registry()->hasCollection('audit_logs'));
		$this->assertTrue($app->registry()->getCollection('posts')->hasField('slug'));
	}

	public function testIndependentBehaviorCanScopeAPermittedOperationAndObserveCommittedRows(): void
	{
		$preview = $this->service(PreviewBehavior::class);
		$this->repository->create('plain', ['title' => 'Draft']);
		$this->repository->create('plain', ['title' => 'Plain']);
		$this->assertSame(['Draft', 'Plain'], $preview->committed);
		$this->assertSame([['title' => 'Plain']], $this->repository->list('plain', ['title']));
		$this->assertSame(Action::List, $preview->context->operation);
		$this->assertSame(Action::List, $preview->context->permission);
		$this->assertSame([['title' => 'Draft']], $this->repository->perform('plain', PreviewAction::Preview, fields: ['title']));
		$this->assertSame(Action::List, $preview->context->operation);
		$this->assertSame(PreviewAction::Preview, $preview->context->permission);
		$this->denied(fn () => $this->repository->perform('notes', PreviewAction::Preview));
		$this->denied(fn () => $this->repository->perform('plain', Action::Delete, key: 1));
		$this->denied(fn () => $this->repository->perform('plain', PreviewAction::Unknown));

		try {
			$this->repository->perform('plain', PreviewAction::EmptyUpdate, key: 2);
			$this->fail('Expected empty translated update to fail.');
		} catch (LogicException $error) {
			$this->assertStringContainsString(PreviewAction::EmptyUpdate->name, $error->getMessage());
		}
	}

	public function testServerStampsInsertsAndUpdatesAndRecordsGuestsAsNull(): void
	{
		$created = $this->clock->now();
		$this->repository->create('notes', [
			'title' => 'Note', 'created_by' => 999, 'updated_by' => 999, 'created_at' => $created->modify('-1 day'),
		], $this->admin);
		$row = $this->repository->get('notes', 1);
		$this->assertSame(7, $row['created_by']);
		$this->assertSame(7, $row['updated_by']);
		$this->assertEquals($created, $row['created_at']);
		$this->assertEquals($created, $row['updated_at']);

		$this->clock->time = $created->modify('+1 hour');
		$this->repository->update('notes', 1, ['title' => 'Edited', 'updated_by' => 99]);
		$row = $this->repository->get('notes', 1);
		$this->assertSame(7, $row['created_by']);
		$this->assertNull($row['updated_by']);
		$this->assertEquals($created, $row['created_at']);
		$this->assertEquals($this->clock->now(), $row['updated_at']);
		$this->denied(fn () => $this->repository->update('notes', 1, ['created_by' => 10]));
		$this->denied(fn () => $this->repository->update('notes', 1, ['created_at' => $this->clock->now()]));
		$this->repository->create('notes', ['title' => 'Guest']);
		$this->assertNull($this->repository->get('notes', 2)['created_by']);
	}

	public function testTenantScopesRelatedReadsAndRejectsForgedAndCrossTenantWrites(): void
	{
		$r = $this->repository;
		$r->create('posts', ['title' => 'Root', 'comments' => [['title' => 'Reply']]], $this->admin);
		$this->denied(fn () => $r->create('comments', ['post_id' => 1, 'title' => 'Other'], $this->other));
		$r->create('posts', ['title' => 'Root', 'comments' => [['title' => 'Other']]], $this->other);
		$this->assertSame('root', $r->get('posts', 2, user: $this->other)['slug']);
		$this->denied(fn () => $r->update('comments', 2, ['post_id' => 1], $this->other));
		// Simulate an inconsistent legacy link and check both traversal directions.
		$this->pdo->exec('UPDATE comments SET post_id = 1 WHERE id = 2');
		$this->assertSame(
			[['comments' => [['title' => 'Reply', 'tenant_id' => 1]]]],
			$r->list('posts', ['comments' => ['title', 'tenant_id']], $this->admin)
		);
		$this->assertSame([['post' => null]], $r->list('comments', ['post' => ['title']], $this->other));
		$this->assertNull($r->get('posts', 1, user: $this->other));
		$this->denied(fn () => $r->list('posts'));
		$this->denied(fn () => $r->create('posts', ['title' => 'X']));
		$this->denied(fn () => $r->update('posts', 1, ['title' => 'X'], $this->other));
		$this->denied(fn () => $r->delete('posts', 1, $this->other));
		$this->denied(fn () => $r->update('posts', 1, ['tenant_id' => 2], $this->admin));
		$this->denied(fn () => $r->create('posts', ['title' => 'X', 'tenant_id' => 2], $this->admin));
		$this->denied(fn () => $r->create('posts', [
			'title' => 'X', 'comments' => [['title' => 'Y', 'tenant_id' => 2]],
		], $this->admin));
		$this->assertSame([['title' => 'Root']], $r->list('posts', ['title'], $this->admin));
	}

	public function testTrashPermissionsAndRowGuardsAreIndependentOfNormalCrud(): void
	{
		$r = $this->repository;
		$editor = new StandardUser(['id' => 8, 'tenant' => 1]);
		$r->create('posts', ['title' => 'Root'], $this->admin);
		$this->denied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $this->admin));
		$this->denied(fn () => SoftDeletes::forceDelete($r, 'plain', 1, $this->admin));
		$this->denied(fn () => $r->update('posts', 1, ['deleted_at' => $this->clock->now()], $editor));
		$write = $r->delete('posts', 1, $editor)->getExecutedWrites()[0];
		$this->assertSame(RowEffectOperation::Update, $write->operation);
		$this->assertTrue($write->removesRecord);
		$this->assertCount(2, $write->command->getConditions());
		$this->assertEquals($this->clock->now(), $write->values['deleted_at']);
		$this->assertSame(8, $write->values['updated_by']);
		$this->assertSame([], $r->list('posts', user: $this->admin));
		$this->denied(fn () => $r->update('posts', 1, ['deleted_at' => null], $editor));
		$this->denied(fn () => SoftDeletes::trashed($r, 'posts', user: $editor));
		$this->denied(fn () => SoftDeletes::restore($r, 'posts', 1, $editor));
		$this->denied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $editor));
		$this->assertSame([], SoftDeletes::trashed($r, 'posts', user: $this->other));
		$this->denied(fn () => SoftDeletes::restore($r, 'posts', 1, $this->other));
		$this->denied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $this->other));
		$this->assertSame([['id' => 1]], SoftDeletes::trashed($r, 'posts', ['id'], $this->admin));
		$restore = SoftDeletes::restore($r, 'posts', 1, $this->admin);
		$this->assertCount(2, $restore->getExecutedWrites()[0]->command->getConditions());
		$this->assertSame(['deleted_at' => null], $r->get('posts', 1, ['deleted_at'], $editor));
		$r->delete('posts', 1, $editor);
		$force = SoftDeletes::forceDelete($r, 'posts', 1, $this->admin);
		$this->assertSame(RowEffectOperation::Delete, $force->getExecutedWrites()[0]->operation);
		$this->assertCount(2, $force->getExecutedWrites()[0]->command->getConditions());
		$this->assertSame(0, $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());
		$this->assertSame(
			['insert', 'delete', 'Restore', 'delete', 'ForceDelete'],
			$this->pdo->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
		);
	}

	public function testEachTrashPermissionCoversOnlyItsOwnOperation(): void
	{
		$r = $this->repository;
		$viewer = new StandardUser(['id' => 9, 'tenant' => 1, 'permission' => SoftDeletePermission::ViewTrashed]);
		$restorer = new StandardUser(['id' => 10, 'tenant' => 1, 'permission' => SoftDeletePermission::Restore]);
		$purger = new StandardUser(['id' => 11, 'tenant' => 1, 'permission' => SoftDeletePermission::ForceDelete]);
		foreach (['Visible', 'Protected'] as $title) {
			$r->create('posts', ['title' => $title], $this->admin);
		}
		$this->denied(fn () => $r->delete('posts', 1, $purger));
		$this->denied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $purger));
		$r->delete('posts', 1, $this->admin);
		$r->delete('posts', 2, $this->admin);

		$this->denied(fn () => $r->list('posts', user: $viewer));
		$this->assertSame([['title' => 'Visible']], SoftDeletes::trashed($r, 'posts', user: $viewer));
		$this->denied(fn () => SoftDeletes::trashed($r, 'posts', ['tenant_id'], $viewer));
		$this->denied(fn () => SoftDeletes::restore($r, 'posts', 1, $viewer));
		$this->denied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $restorer));
		$this->denied(fn () => SoftDeletes::restore($r, 'posts', 2, $restorer));
		$this->denied(fn () => SoftDeletes::forceDelete($r, 'posts', 2, $purger));

		SoftDeletes::restore($r, 'posts', 1, $restorer);
		$this->denied(fn () => $r->update('posts', 1, ['title' => 'Edited'], $restorer));
		$this->assertSame(
			['title' => 'Visible', 'updated_by' => 10, 'deleted_at' => null],
			$r->get('posts', 1, ['title', 'updated_by', 'deleted_at'], $this->admin)
		);
		$r->delete('posts', 1, $this->admin);
		SoftDeletes::forceDelete($r, 'posts', 1, $purger);
		$this->assertSame([['title' => 'Protected']], SoftDeletes::trashed($r, 'posts', ['title'], $this->admin));
	}

	public function testUnansweredPermissionCannotFallBackToAnAllowedCrudMethod(): void
	{
		$r = $this->repository;
		$r->create('posts', ['title' => 'Original'], $this->admin);
		$this->testApp()->fake(TrashPolicy::class, new class () extends AbstractPolicy {
			public function list(OperationContext $operation): bool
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
		});

		$r->update('posts', 1, ['title' => 'Edited'], $this->admin);
		$this->assertSame([['title' => 'Edited']], $r->list('posts', ['title'], $this->admin));
		$r->delete('posts', 1, $this->admin);
		$this->denied(fn () => SoftDeletes::trashed($r, 'posts', user: $this->admin));
		$this->denied(fn () => SoftDeletes::restore($r, 'posts', 1, $this->admin));
		$this->denied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $this->admin));
	}

	public function testBehaviorActionsRejectUnrelatedKeysAndWritePayloads(): void
	{
		foreach ([
			[SoftDeletePermission::ViewTrashed, 1, null],
			[SoftDeletePermission::Restore, null, null],
			[SoftDeletePermission::Restore, 1, ['title' => 'Edited']],
			[SoftDeletePermission::ForceDelete, 1, ['title']],
		] as [$action, $key, $fields]) {
			try {
				$this->repository->perform('posts', $action, $this->admin, $key, $fields);
				$this->fail('Expected invalid behavior action arguments.');
			} catch (InvalidArgumentException $error) {
				$this->assertStringContainsString($action->name, $error->getMessage());
			}
		}
	}

	public function testTrashViewRequiresExplicitCoverageForRestrictedRelations(): void
	{
		$r = $this->repository;
		$r->create('posts', ['title' => 'Post', 'comments' => [['title' => 'Reply']]], $this->admin);
		$r->delete('posts', 1, $this->admin);
		$viewer = new StandardUser(['id' => 9, 'tenant' => 1, 'permission' => SoftDeletePermission::ViewTrashed]);
		$fields = ['comments' => ['title']];
		$this->denied(fn () => SoftDeletes::trashed($r, 'posts', $fields, $viewer));
		$viewer->includeComments = true;
		$this->assertSame([['comments' => [['title' => 'Reply']]]], SoftDeletes::trashed($r, 'posts', $fields, $viewer));
		$this->denied(fn () => SoftDeletes::trashed($r, 'posts', ['comments' => ['tenant_id']], $viewer));
		$this->denied(fn () => $r->list('comments', ['title'], $viewer));
	}

	public function testSlugsHandleStoredPendingAndSelfCollisionsAndPartialChanges(): void
	{
		$r = $this->repository;
		$r->create('posts', ['title' => 'Olá, Mundo!', 'comments' => [['title' => 'Hi'], ['title' => 'Hi']]], $this->admin);
		$this->assertSame(['hi', 'hi-2'], array_column($r->list('comments', ['slug'], $this->admin), 'slug'));
		$r->create('posts', ['title' => 'Ola Mundo'], $this->admin);
		$r->update('posts', 2, ['title' => 'OLA MUNDO'], $this->admin);
		$this->assertSame(['ola-mundo', 'ola-mundo-2'], array_column($r->list('posts', ['slug'], $this->admin), 'slug'));
		$r->delete('posts', 1, $this->admin);
		$r->create('posts', ['title' => 'ola mundo'], $this->admin);
		$this->assertSame('ola-mundo-3', $r->get('posts', 3, user: $this->admin)['slug']);
		$r->create('notes', ['title' => 'News', 'section' => 'Tech']);
		$r->update('notes', 1, ['title' => 'New version']);
		$this->assertSame('tech-new-version', $r->get('notes', 1)['path']);
		$this->denied(fn () => $r->update('notes', 1, ['path' => 'forged']));
	}

	public function testStrictLogsShareFlushAndResolveGeneratedIdsWhileOptionalLogsFollowCommit(): void
	{
		$transactions = [];
		$this->pdo->sqliteCreateFunction('capture_transaction', function ($collection) use (&$transactions) {
			$transactions[$collection] = $this->pdo->inTransaction();
		});
		$this->pdo->exec('CREATE TRIGGER audit_insert BEFORE INSERT ON audit_logs
			BEGIN SELECT capture_transaction(NEW.collection); END');
		$result = $this->repository->create('posts', [
			'title' => 'Post', 'comments' => [['title' => 'Reply']],
		], $this->admin);
		$this->assertCount(3, $result->getExecutedWrites());
		$this->assertSame(['posts' => true, 'comments' => false], $transactions);
		$this->assertSame(['posts', 'comments'], $this->pdo->query('SELECT collection FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
		$this->assertSame(['1', '1'], $this->pdo->query('SELECT record_id FROM audit_logs')->fetchAll(PDO::FETCH_COLUMN));
		$this->assertSame(['7', '7'], $this->pdo->query('SELECT actor_id FROM audit_logs')->fetchAll(PDO::FETCH_COLUMN));
		$this->repository->update('posts', 1, ['title' => 'Revision'], $this->admin);
		$this->assertSame('update', $this->pdo->query('SELECT action FROM audit_logs WHERE id = 3')->fetchColumn());
	}

	public function testAuditFailureAbortsStrictGraphButNotBestEffortWrite(): void
	{
		$this->pdo->exec('DROP TABLE audit_logs');

		try {
			$this->repository->create('posts', ['title' => 'Root', 'comments' => [['title' => 'Reply']]], $this->admin);
			$this->fail('Expected strict audit failure.');
		} catch (Throwable $error) {
			$this->assertStringContainsString('audit_logs', $error->getMessage());
		}
		$this->assertFalse($this->pdo->inTransaction());
		$this->assertSame([], $this->repository->list('posts', user: $this->admin));
		$this->assertSame([], $this->repository->list('comments', user: $this->admin));
		$this->repository->create('notes', ['title' => 'Still committed']);
		$this->assertSame('Still committed', $this->repository->get('notes', 1)['title']);
	}

	public function testValidationRollsBackStrictLogAndSkipsOptionalAudit(): void
	{
		$attempts = [];
		$this->pdo->sqliteCreateFunction('capture_attempt', static function ($collection) use (&$attempts) {
			$attempts[] = $collection;
		});
		$this->pdo->exec('CREATE TRIGGER audit_attempt BEFORE INSERT ON audit_logs
			BEGIN SELECT capture_attempt(NEW.collection); END');

		try {
			$this->repository->create('posts', ['title' => 'Root', 'comments' => [['title' => '']]], $this->admin);
			$this->fail('Expected invalid child.');
		} catch (ValidationFailedException $error) {
			$this->assertArrayHasKey('title', $error->getErrors());
		}
		$this->assertSame(['posts'], $attempts);
		foreach (['posts', 'comments', 'audit_logs'] as $table) {
			$this->assertSame(0, $this->pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn());
		}
	}

	public function testPerformViewTrashedWithSelfRelationAppliesOrdinaryScopeToNestedParent(): void
	{
		$this->repository->create('posts', ['title' => 'Live Parent'], $this->admin);
		$this->repository->create('posts', ['title' => 'Trashed Parent'], $this->admin);
		$this->repository->create('posts', ['title' => 'Child Of Live', 'parent_id' => 1], $this->admin);
		$this->repository->create('posts', ['title' => 'Child Of Trashed', 'parent_id' => 2], $this->admin);

		$this->repository->delete('posts', 2, $this->admin);
		$this->repository->delete('posts', 3, $this->admin);
		$this->repository->delete('posts', 4, $this->admin);

		$trashed = $this->repository->perform(
			'posts',
			SoftDeletePermission::ViewTrashed,
			$this->admin,
			fields: ['id', 'title', 'parent' => ['id', 'title']],
		);

		$byTitle = array_column($trashed, null, 'title');
		$this->assertArrayNotHasKey('Live Parent', $byTitle);
		// Child of live parent sees its live parent (ordinary SoftDeletes scope on nested relation).
		$this->assertSame(['id' => 1, 'title' => 'Live Parent'], $byTitle['Child Of Live']['parent']);
		// Child of trashed parent does NOT leak its soft-deleted parent.
		$this->assertNull($byTitle['Child Of Trashed']['parent']);
	}

	public function testGenericBeforeFlushStagesCompanionRecordAndAfterFlushRollbackRunsInReverseOrder(): void
	{
		$log = [];
		$probeA = new FlushLifecycleProbeBehavior('A', $log, createCompanion: true);
		$probeB = new FlushLifecycleProbeBehavior('B', $log, createCompanion: false);

		$app = $this->bootApp(static function (TestApplicationBuilder $builder) use ($probeA, $probeB): void {
			$builder->withSqlite()
				->fake('probe.a', $probeA)
				->fake('probe.b', $probeB)
				->withCollections(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
					$registry->collection('companion')->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('tag', 'string')->end();

					$registry->collection('probe_parent')->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->validation('required')->end()
						->hasMany('children', 'probe_child')->innerKey('id')->outerKey('parent_id');

					$registry->collection('probe_child')->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('parent_id', 'int')->end()
						->field('companion_id', 'int')->nullable(true)->end()
						->field('label', 'string')->validation('required')->end();

					$hooks->collection('probe_parent')->policy(AllowAllPolicy::class);
					$hooks->collection('probe_child')
						->policy(AllowAllPolicy::class)
						->use('probe.a')
						->use('probe.b');
				});
		});

		/** @var RepositoryManager $repo */
		$repo = $app->service(RepositoryManager::class);

		// 1. Committed nested create: child did not receive handle(), yet beforeFlush staged a companion record.
		$parent = $repo->create('probe_parent', [
			'name' => 'Parent 1',
			'children' => [['label' => 'Child 1']],
		]);
		$this->assertNotNull($parent);
		$childRow = $app->pdo()->query('SELECT companion_id FROM probe_child WHERE id = 1')->fetchColumn();
		$this->assertSame(1, (int) $childRow);
		$this->assertSame('Child 1', $app->pdo()->query('SELECT tag FROM companion WHERE id = 1')->fetchColumn());
		$this->assertSame(['before:A', 'before:B'], $log);

		// 2. Rolled-back nested create (child validation fails): afterFlushRollback runs in reverse order without masking ValidationFailedException.
		$log = [];

		try {
			$repo->create('probe_parent', [
				'name' => 'Parent 2',
				'children' => [['label' => '']],
			]);
			$this->fail('Expected validation failure to roll back flush.');
		} catch (ValidationFailedException) {
			// expected
		}

		$this->assertSame(['before:A', 'before:B', 'rollback:B', 'rollback:A'], $log);
		$this->assertSame(1, (int) $app->pdo()->query('SELECT COUNT(*) FROM companion')->fetchColumn());
	}

	private function denied(Closure $call): void
	{
		try {
			$call();
			$this->fail('Expected access denial.');
		} catch (AccessDeniedException $error) {
			$this->assertContains($error->getCode(), [401, 403]);
		}
	}
}

final class BehaviorDefinitions extends AbstractExtension
{
	#[On]
	public function configure(DataDefinitionConfigureEvent $event): void
	{
		$event->hooks->collection('plain')->use(PreviewBehavior::class, ['enabled' => true]);
		foreach (['plain', 'posts', 'comments', 'notes'] as $name) {
			$event->registry->collection($name)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->validation('required')->end();
			$event->hooks->collection($name)->policy(AllowAllPolicy::class);
		}
		$event->registry->collection('posts')
			->field('parent_id', 'int')->nullable(true)->end()
			->belongsTo('parent', 'posts')->innerKey('parent_id')->outerKey('id')->foreignKey(false)->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id');
		$event->registry->collection('comments')->field('post_id', 'int')->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->foreignKey(false);
		$event->registry->collection('notes')->field('section', 'string')->nullable(true);
		$event->hooks->use(TenantScoped::class, only: ['posts', 'comments']);
		$event->hooks->use(SoftDeletes::class, only: ['posts', 'comments']);
		$event->hooks->use(Timestamps::class, except: ['plain']);
		$event->hooks->use(Blameable::class, except: ['plain']);
		$event->hooks->use(Slug::class, ['uniqueBy' => 'tenant_id'], except: ['plain']);
		$event->hooks->use(Auditable::class, except: ['plain']);
		$event->hooks->collection('posts')->policy(TrashPolicy::class)->use(Auditable::class, ['failSilently' => false]);
		$event->hooks->collection('comments')->policy(TrashPolicy::class);
		$event->hooks->collection('notes')->use(Slug::class, ['from' => ['section', 'title'], 'field' => 'path']);
	}
}

enum PreviewAction
{
	case Preview;
	case EmptyUpdate;
	case Unknown;
}

final class PreviewBehavior extends Behavior
{
	public int $calls = 0;
	public array $committed = [];
	public OperationContext $context;

	public function define(CollectionInterface $collection, array $options): void
	{
		$this->calls++;
	}

	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		if (! $options['enabled']) {
			return null;
		}

		return match ($permission) {
			PreviewAction::Preview => Action::List,
			PreviewAction::EmptyUpdate => Action::Update,
			default => null,
		};
	}

	public function operationScope(OperationContext $operation, ScopeContext $scope, array $options): Scope
	{
		$this->context = $operation;
		$title = $operation->permission === PreviewAction::Preview ? 'Draft' : 'Plain';

		return new Scope('preview', static fn (FieldSourceInterface $row) => x()->eq($row->field('title'), $title));
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $operation, array $options): void
	{
		$this->committed[] = $write->values['title'];
	}
}

final class TrashPolicy extends AbstractPolicy
{
	public function before(OperationContext $operation): ?bool
	{
		if ($operation->user?->permission !== null) {
			return $operation->permission === $operation->user->permission ? true : null;
		}

		return $operation->permission instanceof Action || $operation->user?->getId() === 7;
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return $user?->permission === null ? null : new Scope('unprotected', static fn (FieldSourceInterface $row) =>
			x()->neq($row->field('title'), 'Protected'));
	}

	public function readableFields(OperationContext $operation): array
	{
		if ($operation->user?->permission !== SoftDeletePermission::ViewTrashed) {
			return ['*'];
		}

		return $operation->permission === SoftDeletePermission::ViewTrashed ? ['title', 'comments'] : ['title'];
	}

	public function covers(OperationContext $operation): array
	{
		return $operation->permission === SoftDeletePermission::ViewTrashed && $operation->user?->includeComments
			? ['comments'] : [];
	}

	public function writableFields(OperationContext $operation): array
	{
		return $operation->user?->permission === null ? ['*'] : [];
	}
}

final class TestTenantResolver implements TenantResolverInterface
{
	public function resolve(mixed $user): int|string|null
	{
		return $user?->tenant;
	}
}

final class FrozenClock extends Clock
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

final class FlushLifecycleProbeBehavior extends Behavior
{
	/** @var array<string, string> */
	private array $companions = [];

	/**
	 * @param list<string> $log
	 */
	public function __construct(
		private readonly string $name,
		private array &$log,
		private readonly bool $createCompanion,
	) {
	}

	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
		$this->log[] = 'before:' . $this->name;
		if (! $this->createCompanion) {
			return;
		}

		foreach ($session->getRecords()->getAll() as $record) {
			$collection = $record->getCollection();
			if (! isset($registrations[$collection->getName()]) || ! $record->isNew()) {
				continue;
			}
			$companion = $collection->getRegistry()->getCollection('companion');
			if ($companion === null) {
				continue;
			}
			$row = (object) ['tag' => (string) ($record->getValues()['label'] ?? 'companion')];
			$schema = new RepresentationSchema($companion);
			$schema->addField(new RepresentationFieldSchema('id', $companion, 'id'));
			$schema->addField(new RepresentationFieldSchema('tag', $companion, 'tag'));
			$session->create($row, $schema);
			$session->sync($row);
			$companionRecord = $session->getRepresentations()->get($row)?->getSingleRecord();
			if ($companionRecord !== null) {
				$this->companions[$record->getStateHash()] = $companionRecord->getStateHash();
			}
		}
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		if (! $this->createCompanion) {
			return;
		}
		$effect = $draft->get($id);
		$hash = $effect->record?->getStateHash();
		if ($hash !== null && isset($this->companions[$hash])) {
			$target = $draft->getChangeSet()->getRecord($this->companions[$hash]);
			if ($target !== null) {
				$draft->replace($id, $effect->withValue('companion_id', $target->getValueRef('id')));
			}
		}
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
	{
		$this->log[] = 'rollback:' . $this->name;
		$this->companions = [];
	}
}
