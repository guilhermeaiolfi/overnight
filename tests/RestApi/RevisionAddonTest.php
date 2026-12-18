<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\SQLite\MemoryConnectionConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\DatabaseManager as CycleDatabaseManager;
use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\DB\DatabaseManager;
use ON\RestApi\Addon\RevisionAddon;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\PrimaryKey;
use PHPUnit\Framework\TestCase;
use Tests\ON\RestApi\Support\PdoSqliteTestDatabase;
use Tests\ON\RestApi\Support\RestApiTestFixtures;
use Throwable;

final class RevisionAddonTest extends TestCase
{
	use RestApiTestFixtures;

	public function testRecordsSuccessfulMutationsWithSafeSnapshotsAndGeneratedIds(): void
	{
		if (! class_exists(CycleDatabaseManager::class)) {
			$this->markTestSkipped('Requires optional cycle/orm and cycle/database packages.');
		}

		$cycle = new CycleDatabaseManager(new DatabaseConfig([
			'databases' => ['audit' => ['connection' => 'sqlite']],
			'connections' => ['sqlite' => new SQLiteDriverConfig(connection: new MemoryConnectionConfig())],
		]));
		$audit = $cycle->database('audit');
		$audit->execute('CREATE TABLE activity (id INTEGER PRIMARY KEY AUTOINCREMENT, collection TEXT, item_id TEXT, action TEXT, data TEXT, delta TEXT, parent INTEGER NULL, created_at TEXT)');
		$manager = $this->createMock(DatabaseManager::class);
		$manager->expects($this->exactly(3))->method('getDatabaseConnection')->with('custom')->willReturn($cycle);

		$db = new PdoSqliteTestDatabase([
			'notes' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'title' => 'TEXT NOT NULL UNIQUE', 'internal' => 'TEXT'],
				'rows' => [],
			],
			'labels' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'title' => 'TEXT NOT NULL'],
				'rows' => [],
			],
		]);
		$definitions = new Definitions();
		$definitions->collection('notes')
			->policy(RevisionNotePolicy::class)
			->primaryKey('id')
			->field('id', 'primary')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('internal', 'string')->hidden(true)->end()
			->end();
		$definitions->collection('labels')
			->primaryKey('id')
			->field('id', 'primary')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->end();
		$registry = $this->buildRegistry($definitions);

		$runtime = $this->createItems($registry, $db);
		$addon = new RevisionAddon($registry, $manager, $runtime, config: new RestApiConfig([
			'database' => 'custom',
			'cycleDatabase' => 'audit',
		]));
		$addon->register(['table' => 'activity', 'collections' => ['notes']]);

		$operations = $this->createDirectusOperations($registry, $runtime, services: [RevisionAddon::class => $addon]);

		$created = $operations->create('notes', ['title' => 'Draft', 'internal' => 'private']);
		$id = (string) $created['id'];
		$failure = null;

		try {
			$operations->create('notes', ['title' => 'Draft']);
		} catch (Throwable $error) {
			$failure = $error;
		}
		$this->assertNotNull($failure);
		$this->assertMatchesRegularExpression('/UNIQUE|already exists/i', $failure->getMessage());
		$operations->update('notes', $id, ['title' => 'Published']);
		$operations->delete('notes', $id);

		try {
			$operations->create('notes', ['title' => 'Canceled']);
			$this->fail('Expected AccessDeniedException for denied note.');
		} catch (AccessDeniedException) {
		}
		$operations->create('labels', ['title' => 'Untracked']);

		$rows = $audit->query('SELECT id, collection, item_id, action, data, delta, parent FROM activity ORDER BY id')->fetchAll();
		$this->assertSame(['create', 'update', 'delete'], array_column($rows, 'action'));
		$this->assertSame([$id, $id, $id], array_column($rows, 'item_id'));
		$this->assertSame(['notes', 'notes', 'notes'], array_column($rows, 'collection'));
		$this->assertSame([null, null, null], array_column($rows, 'parent'));
		$this->assertSame(['id' => (int) $id, 'title' => 'Draft'], json_decode($rows[0]['data'], true));
		$this->assertSame(['id' => (int) $id, 'title' => 'Draft'], json_decode($rows[0]['delta'], true));
		$this->assertSame(['id' => (int) $id, 'title' => 'Published'], json_decode($rows[1]['data'], true));
		$this->assertSame(['title' => 'Published'], json_decode($rows[1]['delta'], true));
		$this->assertSame(['id' => (int) $id, 'title' => 'Published'], json_decode($rows[2]['data'], true));
		$this->assertNull($rows[2]['delta']);
	}

	public function testSkipsNoOpScalarUpdatesAndTracksBelongsToChanges(): void
	{
		[$operations, $audit] = $this->setupRevisionHarness();

		// No-op update produces zero revisions.
		$operations->update('post', '1', ['title' => 'PHP Tips']);
		$this->assertSame([], $this->fetchRevisions($audit));

		// BelongsTo bare scalar/ID-only updates post.user_id without touching user revisions.
		$operations->update('post', '1', ['author' => 2]);
		$operations->update('post', '1', ['author' => ['id' => 3]]);

		$rows = $this->fetchRevisions($audit);
		$this->assertCount(2, $rows);
		$this->assertSame(['post', 'post'], array_column($rows, 'collection'));
		$this->assertSame(['1', '1'], array_column($rows, 'item_id'));
		$this->assertSame(['user_id' => 2], json_decode($rows[0]['delta'], true));
		$this->assertSame(['user_id' => 3], json_decode($rows[1]['delta'], true));

		// BelongsTo object with field edits creates a child revision linked via parent.
		$operations->update('post', '1', ['author' => ['id' => 2, 'name' => 'Jane Updated']]);
		$all = $this->fetchRevisions($audit);
		$this->assertCount(4, $all);
		$userRev = $all[2];
		$postRev = $all[3];
		$this->assertSame('user', $userRev['collection']);
		$this->assertSame('2', $userRev['item_id']);
		$this->assertSame(['name' => 'Jane Updated'], json_decode($userRev['delta'], true));
		$this->assertSame('post', $postRev['collection']);
		$this->assertSame(['user_id' => 2], json_decode($postRev['delta'], true));
		$this->assertSame((int) $postRev['id'], (int) $userRev['parent']);
		$this->assertNull($postRev['parent']);
	}

	public function testTracksManyToManyJunctionChangesWithParentLinkage(): void
	{
		[$operations, $audit, $registry] = $this->setupRevisionHarness();
		$postTag = $registry->getCollection('post_tag');
		$pk = PrimaryKey::of($postTag);

		// Unchanged M2M list produces zero revisions.
		$operations->update('post', '1', ['tags' => [1, 2]]);
		$this->assertSame([], $this->fetchRevisions($audit));

		// Replacing [1, 2] with [1, 3] creates junction create (1,3) and delete (1,2) under post parent.
		$operations->update('post', '1', ['tags' => [1, 3]]);
		$rows = $this->fetchRevisions($audit);
		$this->assertCount(3, $rows);

		$postRev = $rows[2];
		$this->assertSame('post', $postRev['collection']);
		$this->assertSame('1', $postRev['item_id']);
		$this->assertSame('update', $postRev['action']);
		$this->assertSame([], json_decode($postRev['delta'], true));
		$this->assertNull($postRev['parent']);

		$junctionByAction = [];
		foreach (array_slice($rows, 0, 2) as $jRow) {
			$this->assertSame('post_tag', $jRow['collection']);
			$this->assertSame((int) $postRev['id'], (int) $jRow['parent']);
			$junctionByAction[$jRow['action']] = $jRow;
		}
		$this->assertArrayHasKey('create', $junctionByAction);
		$this->assertArrayHasKey('delete', $junctionByAction);
		$this->assertSame(
			$pk->toUrlId($postTag->getKey(['post_id' => 1, 'tag_id' => 3])),
			$junctionByAction['create']['item_id'],
		);
		$this->assertSame(['post_id' => 1, 'tag_id' => 3], json_decode($junctionByAction['create']['data'], true));
		$this->assertSame(['post_id' => 1, 'tag_id' => 3], json_decode($junctionByAction['create']['delta'], true));
		$this->assertSame(
			$pk->toUrlId($postTag->getKey(['post_id' => 1, 'tag_id' => 2])),
			$junctionByAction['delete']['item_id'],
		);
		$this->assertSame(['post_id' => 1, 'tag_id' => 2], json_decode($junctionByAction['delete']['data'], true));
		$this->assertNull($junctionByAction['delete']['delta']);

		// Creating a new post with M2M tags resolves generated post_id into post_tag revisions.
		$created = $operations->create('post', [
			'user_id' => 1,
			'title' => 'With Tags',
			'content' => 'Body',
			'status' => 'draft',
			'tags' => [1, 2],
		]);
		$newId = (int) $created['id'];
		$afterCreate = array_slice($this->fetchRevisions($audit), 3);
		$this->assertCount(3, $afterCreate);
		$createdPostRev = $afterCreate[2];
		$this->assertSame('post', $createdPostRev['collection']);
		$this->assertSame((string) $newId, $createdPostRev['item_id']);
		$this->assertSame('create', $createdPostRev['action']);
		$this->assertSame(['post_tag', 'post_tag'], array_column(array_slice($afterCreate, 0, 2), 'collection'));
		$this->assertSame(
			[(int) $createdPostRev['id'], (int) $createdPostRev['id']],
			array_map('intval', array_column(array_slice($afterCreate, 0, 2), 'parent')),
		);
		$this->assertSame(['post_id' => $newId, 'tag_id' => 1], json_decode($afterCreate[0]['data'], true));
		$this->assertSame(['post_id' => $newId, 'tag_id' => 2], json_decode($afterCreate[1]['data'], true));
	}

	public function testTracksHasManyReparentNullableUnlinkAndExclusiveDeleteUnderParent(): void
	{
		[$operations, $audit, $registry, $db] = $this->setupRevisionHarness(nullablePostUserId: true);

		// Reparenting post #3 from user #2 -> user #1 and unlinking post #2 (user_id -> null); post #1 untouched.
		$operations->update('user', '1', ['posts' => [1, 3]]);
		$rows = $this->fetchRevisions($audit);
		$this->assertCount(3, $rows);

		$userRev = $rows[2];
		$this->assertSame('user', $userRev['collection']);
		$this->assertSame('1', $userRev['item_id']);
		$this->assertSame([], json_decode($userRev['delta'], true));
		$this->assertNull($userRev['parent']);

		$childRevs = array_slice($rows, 0, 2);
		$byItem = [];
		foreach ($childRevs as $rev) {
			$byItem[(int) $rev['item_id']] = $rev;
		}
		$this->assertArrayNotHasKey(1, $byItem);
		$this->assertSame(['user_id' => 1], json_decode($byItem[3]['delta'], true));
		$this->assertSame(['user_id' => null], json_decode($byItem[2]['delta'], true));
		$this->assertSame((int) $userRev['id'], (int) $byItem[3]['parent']);
		$this->assertSame((int) $userRev['id'], (int) $byItem[2]['parent']);

		// Exclusive HasMany omission records delete revision under parent.
		[$exclusiveOps, $exclusiveAudit, , $exclusiveDb] = $this->setupRevisionHarness(nullablePostUserId: true, exclusivePosts: true);
		$exclusiveOps->update('user', '1', ['posts' => [1]]);

		$exclusiveRows = $this->fetchRevisions($exclusiveAudit);
		$this->assertCount(2, $exclusiveRows);
		$this->assertSame('post', $exclusiveRows[0]['collection']);
		$this->assertSame('2', $exclusiveRows[0]['item_id']);
		$this->assertSame('delete', $exclusiveRows[0]['action']);
		$this->assertNull($exclusiveRows[0]['delta']);
		$this->assertSame('user', $exclusiveRows[1]['collection']);
		$this->assertSame((int) $exclusiveRows[1]['id'], (int) $exclusiveRows[0]['parent']);
		$this->assertFalse($exclusiveDb->database()->query('SELECT id FROM post WHERE id = 2')->fetch());
	}

	public function testLinksMultiLevelNestedRevisionsToImmediateEmittingParent(): void
	{
		[$operations, $audit] = $this->setupRevisionHarness();

		$operations->update('user', '1', [
			'posts' => [
				[
					'id' => 1,
					'title' => 'Updated Post',
					'comments' => [
						['id' => 1, 'body' => 'Edited comment'],
						2,
					],
				],
				2,
			],
		]);

		$rows = $this->fetchRevisions($audit);
		$this->assertCount(3, $rows);

		[$commentRev, $postRev, $userRev] = $rows;
		$this->assertSame('comment', $commentRev['collection']);
		$this->assertSame('post', $postRev['collection']);
		$this->assertSame('user', $userRev['collection']);
		$this->assertSame((int) $postRev['id'], (int) $commentRev['parent']);
		$this->assertSame((int) $userRev['id'], (int) $postRev['parent']);
		$this->assertNull($userRev['parent']);
	}

	public function testSupportsDisablingParentColumnAndRejectsInvalidParentColumn(): void
	{
		$audit = new PdoSqliteTestDatabase([
			'revisions' => [
				'columns' => [
					'collection' => 'TEXT',
					'item_id' => 'TEXT',
					'action' => 'TEXT',
					'data' => 'TEXT',
					'delta' => 'TEXT',
					'created_at' => 'TEXT',
				],
				'rows' => [],
			],
		]);
		$manager = $this->createMock(DatabaseManager::class);
		$manager->method('getDatabaseConnection')->willReturn($audit->pdo());

		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);

		$addon = new RevisionAddon($registry, $manager, $runtime);
		$addon->register(['parentColumn' => null]);

		$operations = $this->createDirectusOperations($registry, $runtime, services: [RevisionAddon::class => $addon]);
		$operations->update('post', '1', ['title' => 'No Parent Column', 'tags' => [1, 3]]);

		$rows = $audit->query('SELECT collection, action FROM revisions ORDER BY rowid')->fetchAll();
		$this->assertCount(3, $rows);
		$this->assertSame(['collection' => 'post', 'action' => 'update'], $rows[2]);
		$this->assertEqualsCanonicalizing([
			['collection' => 'post_tag', 'action' => 'create'],
			['collection' => 'post_tag', 'action' => 'delete'],
		], array_slice($rows, 0, 2));

		$this->expectException(InvalidArgumentException::class);
		$addon->register(['parentColumn' => 'parent id']);
	}

	public function testRejectsAnInvalidRevisionTableName(): void
	{
		$registry = $this->buildRegistry(new Definitions());
		$addon = new RevisionAddon(
			$registry,
			$this->createMock(DatabaseManager::class),
			$this->createItems($registry, new PdoSqliteTestDatabase()),
		);

		$this->expectException(InvalidArgumentException::class);
		$addon->register(['table' => 'audit history']);
	}

	public function testLinksRelationOnlyBatchUpdatesToEachSyntheticOwner(): void
	{
		[$operations, $audit, $registry] = $this->setupRevisionHarness();
		$postTag = $registry->getCollection('post_tag');
		$pk = PrimaryKey::of($postTag);

		// Batch update modifying only M2M tags on two posts (no scalar changes on either post).
		$operations->batchUpdate('post', [
			['id' => 1, 'tags' => [1, 2, 3]],
			['id' => 2, 'tags' => [1, 2]],
		]);

		$rows = $this->fetchRevisions($audit);
		$byCollectionAndItem = [];
		foreach ($rows as $row) {
			$byCollectionAndItem[$row['collection'] . ':' . $row['item_id']] = $row;
		}

		$id13 = 'post_tag:' . $pk->toUrlId($postTag->getKey(['post_id' => 1, 'tag_id' => 3]));
		$id21 = 'post_tag:' . $pk->toUrlId($postTag->getKey(['post_id' => 2, 'tag_id' => 1]));

		$this->assertArrayHasKey('post:1', $byCollectionAndItem);
		$this->assertArrayHasKey('post:2', $byCollectionAndItem);
		$this->assertArrayHasKey($id13, $byCollectionAndItem);
		$this->assertArrayHasKey($id21, $byCollectionAndItem);
		$this->assertNull($byCollectionAndItem['post:1']['parent']);
		$this->assertNull($byCollectionAndItem['post:2']['parent']);
		$this->assertSame((int) $byCollectionAndItem['post:1']['id'], (int) $byCollectionAndItem[$id13]['parent']);
		$this->assertSame((int) $byCollectionAndItem['post:2']['id'], (int) $byCollectionAndItem[$id21]['parent']);
	}

	public function testLinksSelfReferentialCreateToParentRevision(): void
	{
		$audit = new PdoSqliteTestDatabase([
			'revisions' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
					'collection' => 'TEXT',
					'item_id' => 'TEXT',
					'action' => 'TEXT',
					'data' => 'TEXT',
					'delta' => 'TEXT',
					'parent' => 'INTEGER NULL',
					'created_at' => 'TEXT',
				],
				'rows' => [],
			],
		]);
		$manager = $this->createMock(DatabaseManager::class);
		$manager->method('getDatabaseConnection')->willReturn($audit->pdo());

		$definitions = new Definitions();
		$definitions->collection('category')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('parent_id', 'int')->nullable(true)->end()
			->field('name', 'string')->end()
			->hasMany('children', 'category')->innerKey('id')->outerKey('parent_id')->nullable(true)->end()
			->end();
		$registry = $this->buildRegistry($definitions);

		$db = new PdoSqliteTestDatabase([
			'category' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'parent_id' => 'INTEGER NULL', 'name' => 'TEXT'],
				'rows' => [],
			],
		]);

		$runtime = $this->createItems($registry, $db);
		$addon = new RevisionAddon($registry, $manager, $runtime);
		$addon->register();

		$operations = $this->createDirectusOperations($registry, $runtime, services: [RevisionAddon::class => $addon]);
		$created = $operations->create('category', [
			'name' => 'Root Cat',
			'children' => [
				['name' => 'Child Cat'],
			],
		]);

		$rows = $this->fetchRevisions($audit);
		$this->assertCount(2, $rows);
		$byName = [];
		foreach ($rows as $row) {
			$data = json_decode((string) $row['data'], true, 512, JSON_THROW_ON_ERROR);
			$byName[$data['name']] = $row;
		}

		$this->assertSame((string) $created['id'], (string) $byName['Root Cat']['item_id']);
		$this->assertNull($byName['Root Cat']['parent']);
		$this->assertSame((int) $byName['Root Cat']['id'], (int) $byName['Child Cat']['parent']);
	}

	public function testLinksManyToManyTargetEditWithoutMembershipChangeToSyntheticOwner(): void
	{
		[$operations, $audit] = $this->setupRevisionHarness();

		// Post 1 already has tag 1 attached; editing tag 1 without adding/removing membership.
		$operations->update('post', '1', [
			'tags' => [
				'update' => [['id' => 1, 'name' => 'PHP 8.3']],
			],
		]);

		$rows = $this->fetchRevisions($audit);
		$this->assertCount(2, $rows);
		$tagRev = $rows[0];
		$postRev = $rows[1];
		$this->assertSame('tag', $tagRev['collection']);
		$this->assertSame('1', (string) $tagRev['item_id']);
		$this->assertSame('post', $postRev['collection']);
		$this->assertSame('1', (string) $postRev['item_id']);
		$this->assertNull($postRev['parent']);
		$this->assertSame((int) $postRev['id'], (int) $tagRev['parent']);
	}

	/**
	 * @return array{0: object, 1: PdoSqliteTestDatabase, 2: Registry, 3: PdoSqliteTestDatabase}
	 */
	private function setupRevisionHarness(bool $nullablePostUserId = false, bool $exclusivePosts = false): array
	{
		$audit = new PdoSqliteTestDatabase([
			'revisions' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
					'collection' => 'TEXT',
					'item_id' => 'TEXT',
					'action' => 'TEXT',
					'data' => 'TEXT',
					'delta' => 'TEXT',
					'parent' => 'INTEGER NULL',
					'created_at' => 'TEXT',
				],
				'rows' => [],
			],
		]);
		$manager = $this->createMock(DatabaseManager::class);
		$manager->method('getDatabaseConnection')->willReturn($audit->pdo());

		$definitions = new Definitions();
		if ($nullablePostUserId) {
			$this->createUserCollection($definitions);
			$this->createPostCollection($definitions);
			$definitions->collection('post')->field('user_id')->nullable(true);
			$postsRel = $definitions->collection('user')->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->nullable(true);
			if ($exclusivePosts) {
				$postsRel->exclusive(true);
			}
			$postsRel->end();
			$db = new PdoSqliteTestDatabase([
				'user' => [
					'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT', 'email' => 'TEXT', 'password' => 'TEXT'],
					'rows' => [
						['id' => 1, 'name' => 'John', 'email' => 'john@test.com', 'password' => 'secret1'],
						['id' => 2, 'name' => 'Jane', 'email' => 'jane@test.com', 'password' => 'secret2'],
					],
				],
				'post' => [
					'columns' => ['id' => 'INTEGER PRIMARY KEY', 'user_id' => 'INTEGER NULL', 'title' => 'TEXT', 'content' => 'TEXT', 'status' => 'TEXT', 'created_at' => 'TEXT'],
					'rows' => [
						['id' => 1, 'user_id' => 1, 'title' => 'PHP Tips', 'content' => 'Learn PHP', 'status' => 'published', 'created_at' => '2025-01-10 10:00:00'],
						['id' => 2, 'user_id' => 1, 'title' => 'Draft Post', 'content' => 'WIP', 'status' => 'draft', 'created_at' => '2025-02-11 10:00:00'],
						['id' => 3, 'user_id' => 2, 'title' => 'GraphQL Guide', 'content' => 'Learn GraphQL', 'status' => 'published', 'created_at' => '2026-01-12 10:00:00'],
					],
				],
			]);
		} else {
			$this->createFullSchema($definitions);
			$db = $this->createFullDatabase();
		}
		$registry = $this->buildRegistry($definitions);

		$runtime = $this->createItems($registry, $db);
		$addon = new RevisionAddon($registry, $manager, $runtime);
		$addon->register();

		return [
			$this->createDirectusOperations($registry, $runtime, services: [RevisionAddon::class => $addon]),
			$audit,
			$registry,
			$db,
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function fetchRevisions(PdoSqliteTestDatabase $audit): array
	{
		return $audit->query('SELECT id, collection, item_id, action, data, delta, parent FROM revisions ORDER BY id')->fetchAll();
	}
}

final class RevisionNotePolicy extends AbstractPolicy
{
	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function create(OperationContext $context): bool
	{
		return ($context->data['title'] ?? null) !== 'Canceled';
	}

	public function update(OperationContext $context): bool
	{
		return true;
	}

	public function delete(OperationContext $context): bool
	{
		return true;
	}
}
