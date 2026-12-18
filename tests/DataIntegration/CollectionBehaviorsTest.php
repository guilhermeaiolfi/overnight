<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use Closure;
use DateTimeImmutable;
use LogicException;
use ON\Application;
use ON\Auth\User\StandardUser;
use ON\Data\Behavior\Auditable;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\Blameable;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\SoftDeletePermission;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Behavior\Timestamps;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\DataIntegration\DataExtension;
use ON\DataIntegration\Definition\DefinitionCache;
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

final class CollectionBehaviorsTest extends TestCase
{
	private DataRuntime $runtime;
	private Registry $registry;
	private ExecutedWriteValidator $validator;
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
		$this->runtime = $app->dataRuntime();
		$this->registry = $app->registry();
		$this->validator = $app->service(ExecutedWriteValidator::class);
		$this->pdo = $app->pdo();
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

	/** @param array<string|int, mixed>|null $fields */
	private function applySelection(SelectQuery $query, ?array $fields): SelectQuery
	{
		if ($fields === null) {
			return $query;
		}
		$this->applySourceSelection($query, $fields);

		return $query;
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

	/**
	 * @param array<string|int, mixed>|null $fields
	 * @return list<array<string, mixed>>
	 */
	private function listRows(string $collection, ?array $fields = null, mixed $user = null, ?UnitEnum $permission = null): array
	{
		return $this->applySelection($this->forUser($user)->query($this->col($collection), permission: $permission), $fields)->fetchAll();
	}

	/**
	 * @param array<string|int, mixed>|null $fields
	 * @return array<string, mixed>|null
	 */
	private function getRow(string $collection, int|string $id, ?array $fields = null, mixed $user = null): ?array
	{
		return $this->applySelection($this->forUser($user)->query($this->col($collection)), $fields)->fetchOne($id);
	}

	public function testColdAndWarmRegistrationsRunThroughTheRuntime(): void
	{
		$file = sys_get_temp_dir() . '/overnight-builtins-' . bin2hex(random_bytes(8)) . '.php';
		$cache = new DefinitionCache($file);

		try {
			foreach ([1, 0] as $calls) {
				$this->boot($file);
				$this->assertSame($calls, $this->service(PreviewBehavior::class)->calls);
				$this->assertTrue($cache->exists());
				$this->assertTrue($this->testApp()->registry()->getCollection('audit_logs')->isHidden());
				$this->createRow('posts', ['title' => 'News'], $this->admin);
				$row = $this->getRow('posts', 1, user: $this->admin);
				$this->assertSame('news', $row['slug']);
				$this->assertSame(1, $row['tenant_id']);
				$this->assertSame(7, $row['created_by']);
				$this->assertEquals($this->clock->now(), $row['created_at']);
				$this->deleteRow('posts', 1, $this->admin);
				$this->assertNull($this->getRow('posts', 1, user: $this->admin));
				$this->assertSame(['insert', 'delete'], $this->pdo->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
				$this->createRow('plain', ['title' => 'Plain']);
				$this->assertSame([['id' => 1, 'title' => 'Plain']], $this->listRows('plain'));
				$this->assertSame([], $this->listRows('plain', permission: PreviewAction::Preview));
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
		$this->createRow('plain', ['title' => 'Draft']);
		$this->createRow('plain', ['title' => 'Plain']);
		$this->assertSame(['Draft', 'Plain'], $preview->committed);
		$this->assertSame([['title' => 'Plain']], $this->listRows('plain', ['title']));
		$this->assertSame(Action::List, $preview->context->operation);
		$this->assertSame(Action::List, $preview->context->permission);
		$this->assertSame([['title' => 'Draft']], $this->listRows('plain', ['title'], permission: PreviewAction::Preview));
		$this->assertSame(Action::List, $preview->context->operation);
		$this->assertSame(PreviewAction::Preview, $preview->context->permission);
		$this->denied(fn () => $this->listRows('notes', permission: PreviewAction::Preview));
		$this->denied(function (): void {
			$session = $this->forUser(null)->session();
			$session->perform($this->col('plain'), Action::Delete, 1);
			$session->flush();
		});
		$this->denied(fn () => $this->listRows('plain', permission: PreviewAction::Unknown));

		try {
			$session = $this->forUser(null)->session();
			$session->perform($this->col('plain'), PreviewAction::EmptyUpdate, 2);
			$session->flush();
			$this->fail('Expected empty translated update to fail.');
		} catch (LogicException $error) {
			$this->assertStringContainsString(PreviewAction::EmptyUpdate->name, $error->getMessage());
		}
	}

	public function testServerStampsInsertsAndUpdatesAndRecordsGuestsAsNull(): void
	{
		$created = $this->clock->now();
		$this->createRow('notes', [
			'title' => 'Note', 'created_by' => 999, 'updated_by' => 999, 'created_at' => $created->modify('-1 day'),
		], $this->admin);
		$row = $this->getRow('notes', 1);
		$this->assertSame(7, $row['created_by']);
		$this->assertSame(7, $row['updated_by']);
		$this->assertEquals($created, $row['created_at']);
		$this->assertEquals($created, $row['updated_at']);

		$this->clock->time = $created->modify('+1 hour');
		$this->updateRow('notes', 1, ['title' => 'Edited', 'updated_by' => 99]);
		$row = $this->getRow('notes', 1);
		$this->assertSame(7, $row['created_by']);
		$this->assertNull($row['updated_by']);
		$this->assertEquals($created, $row['created_at']);
		$this->assertEquals($this->clock->now(), $row['updated_at']);
		$this->denied(fn () => $this->updateRow('notes', 1, ['created_by' => 10]));
		$this->denied(fn () => $this->updateRow('notes', 1, ['created_at' => $this->clock->now()]));
		$this->createRow('notes', ['title' => 'Guest']);
		$this->assertNull($this->getRow('notes', 2)['created_by']);
	}

	public function testTenantScopesRelatedReadsAndRejectsForgedAndCrossTenantWrites(): void
	{
		$this->createRow('posts', ['title' => 'Root', 'comments' => [['title' => 'Reply']]], $this->admin);
		$this->denied(fn () => $this->createRow('comments', ['post_id' => 1, 'title' => 'Other'], $this->other));
		$this->createRow('posts', ['title' => 'Root', 'comments' => [['title' => 'Other']]], $this->other);
		$this->assertSame('root', $this->getRow('posts', 2, user: $this->other)['slug']);
		$this->denied(fn () => $this->updateRow('comments', 2, ['post_id' => 1], $this->other));
		// Simulate an inconsistent legacy link and check both traversal directions.
		$this->pdo->exec('UPDATE comments SET post_id = 1 WHERE id = 2');
		$this->assertSame(
			[['comments' => [['title' => 'Reply', 'tenant_id' => 1]]]],
			$this->listRows('posts', ['comments' => ['title', 'tenant_id']], $this->admin)
		);
		$this->assertSame([['post' => null]], $this->listRows('comments', ['post' => ['title']], $this->other));
		$this->assertNull($this->getRow('posts', 1, user: $this->other));
		$this->denied(fn () => $this->listRows('posts'));
		$this->denied(fn () => $this->createRow('posts', ['title' => 'X']));
		$this->denied(fn () => $this->updateRow('posts', 1, ['title' => 'X'], $this->other));
		$this->denied(fn () => $this->deleteRow('posts', 1, $this->other));
		$this->denied(fn () => $this->updateRow('posts', 1, ['tenant_id' => 2], $this->admin));
		$this->denied(fn () => $this->createRow('posts', ['title' => 'X', 'tenant_id' => 2], $this->admin));
		$this->denied(fn () => $this->createRow('posts', [
			'title' => 'X', 'comments' => [['title' => 'Y', 'tenant_id' => 2]],
		], $this->admin));
		$this->assertSame([['title' => 'Root']], $this->listRows('posts', ['title'], $this->admin));
	}

	public function testTrashPermissionsAndRowGuardsAreIndependentOfNormalCrud(): void
	{
		$posts = $this->col('posts');
		$plain = $this->col('plain');
		$editor = new StandardUser(['id' => 8, 'tenant' => 1]);
		$this->createRow('posts', ['title' => 'Root'], $this->admin);
		$this->denied(fn () => SoftDeletes::forceDelete($this->forUser($this->admin), $posts, 1));
		$this->denied(fn () => SoftDeletes::forceDelete($this->forUser($this->admin), $plain, 1));
		$this->denied(fn () => $this->updateRow('posts', 1, ['deleted_at' => $this->clock->now()], $editor));
		$write = $this->deleteRow('posts', 1, $editor)->getExecutedWrites()[0];
		$this->assertSame(RowEffectOperation::Update, $write->operation);
		$this->assertTrue($write->removesRecord);
		$this->assertCount(2, $write->command->getConditions());
		$this->assertEquals($this->clock->now(), $write->values['deleted_at']);
		$this->assertSame(8, $write->values['updated_by']);
		$this->assertSame([], $this->listRows('posts', user: $this->admin));
		$this->denied(fn () => $this->updateRow('posts', 1, ['deleted_at' => null], $editor));
		$this->denied(fn () => SoftDeletes::trashed($this->forUser($editor), $posts)->fetchAll());
		$this->denied(fn () => SoftDeletes::restore($this->forUser($editor), $posts, 1));
		$this->denied(fn () => SoftDeletes::forceDelete($this->forUser($editor), $posts, 1));
		$this->assertSame([], SoftDeletes::trashed($this->forUser($this->other), $posts)->fetchAll());
		$this->denied(fn () => SoftDeletes::restore($this->forUser($this->other), $posts, 1));
		$this->denied(fn () => SoftDeletes::forceDelete($this->forUser($this->other), $posts, 1));
		$this->assertSame([['id' => 1]], $this->applySelection(SoftDeletes::trashed($this->forUser($this->admin), $posts), ['id'])->fetchAll());
		$restore = SoftDeletes::restore($this->forUser($this->admin), $posts, 1);
		$this->assertCount(2, $restore->getExecutedWrites()[0]->command->getConditions());
		$this->assertSame(['deleted_at' => null], $this->getRow('posts', 1, ['deleted_at'], $editor));
		$this->deleteRow('posts', 1, $editor);
		$force = SoftDeletes::forceDelete($this->forUser($this->admin), $posts, 1);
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
		$posts = $this->col('posts');
		$viewer = new StandardUser(['id' => 9, 'tenant' => 1, 'permission' => SoftDeletePermission::ViewTrashed]);
		$restorer = new StandardUser(['id' => 10, 'tenant' => 1, 'permission' => SoftDeletePermission::Restore]);
		$purger = new StandardUser(['id' => 11, 'tenant' => 1, 'permission' => SoftDeletePermission::ForceDelete]);
		foreach (['Visible', 'Protected'] as $title) {
			$this->createRow('posts', ['title' => $title], $this->admin);
		}
		$this->denied(fn () => $this->deleteRow('posts', 1, $purger));
		$this->denied(fn () => SoftDeletes::forceDelete($this->forUser($purger), $posts, 1));
		$this->deleteRow('posts', 1, $this->admin);
		$this->deleteRow('posts', 2, $this->admin);

		$this->denied(fn () => $this->listRows('posts', user: $viewer));
		$this->assertSame([['title' => 'Visible']], SoftDeletes::trashed($this->forUser($viewer), $posts)->fetchAll());
		$this->denied(fn () => $this->applySelection(SoftDeletes::trashed($this->forUser($viewer), $posts), ['tenant_id'])->fetchAll());
		$this->denied(fn () => SoftDeletes::restore($this->forUser($viewer), $posts, 1));
		$this->denied(fn () => SoftDeletes::forceDelete($this->forUser($restorer), $posts, 1));
		$this->denied(fn () => SoftDeletes::restore($this->forUser($restorer), $posts, 2));
		$this->denied(fn () => SoftDeletes::forceDelete($this->forUser($purger), $posts, 2));

		SoftDeletes::restore($this->forUser($restorer), $posts, 1);
		$this->denied(fn () => $this->updateRow('posts', 1, ['title' => 'Edited'], $restorer));
		$this->assertSame(
			['title' => 'Visible', 'updated_by' => 10, 'deleted_at' => null],
			$this->getRow('posts', 1, ['title', 'updated_by', 'deleted_at'], $this->admin)
		);
		$this->deleteRow('posts', 1, $this->admin);
		SoftDeletes::forceDelete($this->forUser($purger), $posts, 1);
		$this->assertSame([['title' => 'Protected']], $this->applySelection(SoftDeletes::trashed($this->forUser($this->admin), $posts), ['title'])->fetchAll());
	}

	public function testUnansweredPermissionCannotFallBackToAnAllowedCrudMethod(): void
	{
		$posts = $this->col('posts');
		$this->createRow('posts', ['title' => 'Original'], $this->admin);
		$this->testApp()->fake(TrashPolicy::class, new class () extends TrashPolicy {
			public function before(OperationContext $operation): ?bool
			{
				return null;
			}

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

		$this->updateRow('posts', 1, ['title' => 'Edited'], $this->admin);
		$this->assertSame([['title' => 'Edited']], $this->listRows('posts', ['title'], $this->admin));
		$this->deleteRow('posts', 1, $this->admin);
		$this->denied(fn () => SoftDeletes::trashed($this->forUser($this->admin), $posts)->fetchAll());
		$this->denied(fn () => SoftDeletes::restore($this->forUser($this->admin), $posts, 1));
		$this->denied(fn () => SoftDeletes::forceDelete($this->forUser($this->admin), $posts, 1));
	}

	public function testBehaviorActionsRejectMismatchedReadAndWriteEntryPoints(): void
	{
		$posts = $this->col('posts');
		$this->denied(fn () => $this->forUser($this->admin)->query($posts, permission: SoftDeletePermission::Restore)->fetchAll());
		$this->denied(fn () => $this->forUser($this->admin)->query($posts, permission: SoftDeletePermission::ForceDelete)->fetchAll());
		$this->denied(function () use ($posts): void {
			$session = $this->forUser($this->admin)->session();
			$session->perform($posts, SoftDeletePermission::ViewTrashed, 1);
			$session->flush();
		});
	}

	public function testTrashViewRequiresExplicitCoverageForRestrictedRelations(): void
	{
		$posts = $this->col('posts');
		$this->createRow('posts', ['title' => 'Post', 'comments' => [['title' => 'Reply']]], $this->admin);
		$this->deleteRow('posts', 1, $this->admin);
		$viewer = new StandardUser(['id' => 9, 'tenant' => 1, 'permission' => SoftDeletePermission::ViewTrashed]);
		$fields = ['comments' => ['title']];
		$this->denied(fn () => $this->applySelection(SoftDeletes::trashed($this->forUser($viewer), $posts), $fields)->fetchAll());
		$viewer->includeComments = true;
		$this->assertSame([['comments' => [['title' => 'Reply']]]], $this->applySelection(SoftDeletes::trashed($this->forUser($viewer), $posts), $fields)->fetchAll());
		$this->denied(fn () => $this->applySelection(SoftDeletes::trashed($this->forUser($viewer), $posts), ['comments' => ['tenant_id']])->fetchAll());
		$this->denied(fn () => $this->listRows('comments', ['title'], $viewer));
	}

	public function testSlugsHandleStoredPendingAndSelfCollisionsAndPartialChanges(): void
	{
		$this->createRow('posts', ['title' => 'Olá, Mundo!', 'comments' => [['title' => 'Hi'], ['title' => 'Hi']]], $this->admin);
		$this->assertSame(['hi', 'hi-2'], array_column($this->listRows('comments', ['slug'], $this->admin), 'slug'));
		$this->createRow('posts', ['title' => 'Ola Mundo'], $this->admin);
		$this->updateRow('posts', 2, ['title' => 'OLA MUNDO'], $this->admin);
		$this->assertSame(['ola-mundo', 'ola-mundo-2'], array_column($this->listRows('posts', ['slug'], $this->admin), 'slug'));
		$this->deleteRow('posts', 1, $this->admin);
		$this->createRow('posts', ['title' => 'ola mundo'], $this->admin);
		$this->assertSame('ola-mundo-3', $this->getRow('posts', 3, user: $this->admin)['slug']);
		$this->createRow('notes', ['title' => 'News', 'section' => 'Tech']);
		$this->updateRow('notes', 1, ['title' => 'New version']);
		$this->assertSame('tech-new-version', $this->getRow('notes', 1)['path']);
		$this->denied(fn () => $this->updateRow('notes', 1, ['path' => 'forged']));
	}

	public function testStrictLogsShareFlushAndResolveGeneratedIdsWhileOptionalLogsFollowCommit(): void
	{
		$transactions = [];
		$this->pdo->sqliteCreateFunction('capture_transaction', function ($collection) use (&$transactions) {
			$transactions[$collection] = $this->pdo->inTransaction();
		});
		$this->pdo->exec('CREATE TRIGGER audit_insert BEFORE INSERT ON audit_logs
			BEGIN SELECT capture_transaction(NEW.collection); END');
		$result = $this->createRow('posts', [
			'title' => 'Post', 'comments' => [['title' => 'Reply']],
		], $this->admin);
		$this->assertCount(3, $result->getExecutedWrites());
		$this->assertSame(['posts' => true, 'comments' => false], $transactions);
		$this->assertSame(['posts', 'comments'], $this->pdo->query('SELECT collection FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
		$this->assertSame(['1', '1'], $this->pdo->query('SELECT record_id FROM audit_logs')->fetchAll(PDO::FETCH_COLUMN));
		$this->assertSame(['7', '7'], $this->pdo->query('SELECT actor_id FROM audit_logs')->fetchAll(PDO::FETCH_COLUMN));
		$this->updateRow('posts', 1, ['title' => 'Revision'], $this->admin);
		$this->assertSame('update', $this->pdo->query('SELECT action FROM audit_logs WHERE id = 3')->fetchColumn());
	}

	public function testAuditFailureAbortsStrictGraphButNotBestEffortWrite(): void
	{
		$this->pdo->exec('DROP TABLE audit_logs');

		try {
			$this->createRow('posts', ['title' => 'Root', 'comments' => [['title' => 'Reply']]], $this->admin);
			$this->fail('Expected strict audit failure.');
		} catch (Throwable $error) {
			$this->assertStringContainsString('audit_logs', $error->getMessage());
		}
		$this->assertFalse($this->pdo->inTransaction());
		$this->assertSame([], $this->listRows('posts', user: $this->admin));
		$this->assertSame([], $this->listRows('comments', user: $this->admin));
		$this->createRow('notes', ['title' => 'Still committed']);
		$this->assertSame('Still committed', $this->getRow('notes', 1)['title']);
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
			$this->createRow('posts', ['title' => 'Root', 'comments' => [['title' => '']]], $this->admin);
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
		$this->createRow('posts', ['title' => 'Live Parent'], $this->admin);
		$this->createRow('posts', ['title' => 'Trashed Parent'], $this->admin);
		$this->createRow('posts', ['title' => 'Child Of Live', 'parent_id' => 1], $this->admin);
		$this->createRow('posts', ['title' => 'Child Of Trashed', 'parent_id' => 2], $this->admin);

		$this->deleteRow('posts', 2, $this->admin);
		$this->deleteRow('posts', 3, $this->admin);
		$this->deleteRow('posts', 4, $this->admin);

		$trashed = $this->listRows(
			'posts',
			['id', 'title', 'parent' => ['id', 'title']],
			$this->admin,
			SoftDeletePermission::ViewTrashed,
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
		$probeA = new FlushLifecycleProbeA('A', $log, createCompanion: true);
		$probeB = new FlushLifecycleProbeB('B', $log, createCompanion: false);

		$app = $this->bootApp(static function (TestApplicationBuilder $builder) use ($probeA, $probeB): void {
			$builder->withSqlite()
				->fake(FlushLifecycleProbeA::class, $probeA)
				->fake(FlushLifecycleProbeB::class, $probeB)
				->withCollections(static function (Definitions $definitions, Application $app): void {
					$definitions->collection('companion')->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('tag', 'string')->end();

					$definitions->collection('probe_parent')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->validation('required')->end()
						->hasMany('children', 'probe_child')->innerKey('id')->outerKey('parent_id');

					$definitions->collection('probe_child')
						->policy(AllowAllPolicy::class)
						->use(FlushLifecycleProbeA::class)
						->use(FlushLifecycleProbeB::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('parent_id', 'int')->end()
						->field('companion_id', 'int')->nullable(true)->end()
						->field('label', 'string')->validation('required')->end();
				});
		});

		$runtime = $app->dataRuntime()->forUser(null)->withValidator($app->service(ExecutedWriteValidator::class));
		$parentCol = $app->registry()->getCollection('probe_parent');

		// 1. Committed nested create: child did not receive handle(), yet beforeFlush staged a companion record.
		$session = $runtime->session();
		$session->create([
			'name' => 'Parent 1',
			'children' => [['label' => 'Child 1']],
		], $parentCol);
		$parent = $session->flush();
		$this->assertNotNull($parent);
		$childRow = $app->pdo()->query('SELECT companion_id FROM probe_child WHERE id = 1')->fetchColumn();
		$this->assertSame(1, (int) $childRow);
		$this->assertSame('Child 1', $app->pdo()->query('SELECT tag FROM companion WHERE id = 1')->fetchColumn());
		$this->assertSame(['before:A', 'before:B'], $log);

		// 2. Rolled-back nested create (child validation fails): afterFlushRollback runs in reverse order without masking ValidationFailedException.
		$log = [];

		try {
			$session = $runtime->session();
			$session->create([
				'name' => 'Parent 2',
				'children' => [['label' => '']],
			], $parentCol);
			$session->flush();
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
		} catch (AccessDeniedException) {
			$this->addToAssertionCount(1);
		}
	}
}

final class BehaviorDefinitions extends AbstractExtension
{
	#[On]
	public function configure(DataDefinitionConfigureEvent $event): void
	{
		$event->definitions->collection('plain')->use(PreviewBehavior::class, ['enabled' => true]);
		foreach (['plain', 'posts', 'comments', 'notes'] as $name) {
			$event->definitions->collection($name)
				->policy(AllowAllPolicy::class)
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->validation('required')->end();
		}
		$event->definitions->collection('posts')
			->field('parent_id', 'int')->nullable(true)->end()
			->belongsTo('parent', 'posts')->innerKey('parent_id')->outerKey('id')->foreignKey(false)->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id');
		$event->definitions->collection('comments')->field('post_id', 'int')->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->foreignKey(false);
		$event->definitions->collection('notes')->field('section', 'string')->nullable(true);
		$event->definitions->use(TenantScoped::class, only: ['posts', 'comments']);
		$event->definitions->use(SoftDeletes::class, only: ['posts', 'comments']);
		$event->definitions->use(Timestamps::class, except: ['plain']);
		$event->definitions->use(Blameable::class, except: ['plain']);
		$event->definitions->use(Slug::class, ['uniqueBy' => 'tenant_id'], except: ['plain']);
		$event->definitions->use(Auditable::class, except: ['plain']);
		$event->definitions->collection('posts')->policy(TrashPolicy::class)->use(Auditable::class, ['failSilently' => false]);
		$event->definitions->collection('comments')->policy(TrashPolicy::class);
		$event->definitions->collection('notes')->use(Slug::class, ['from' => ['section', 'title'], 'field' => 'path']);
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

	public function define(Collection $collection, array $options): void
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

class TrashPolicy extends AbstractPolicy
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

abstract class FlushLifecycleProbeBehavior extends Behavior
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

final class FlushLifecycleProbeA extends FlushLifecycleProbeBehavior
{
}

final class FlushLifecycleProbeB extends FlushLifecycleProbeBehavior
{
}
