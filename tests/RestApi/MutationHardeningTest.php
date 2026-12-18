<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use Closure;
use ON\Data\Behavior\Behavior;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\Mutation\Payload\DirectusPayloadParser;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\RestApi\Support\PdoSqliteTestDatabase;
use Tests\ON\RestApi\Support\RestApiTestFixtures;

#[RequiresPhpExtension('pdo_sqlite')]
final class MutationHardeningTest extends TestCase
{
	use RestApiTestFixtures;

	public function testMissingToOneScalarTargetFailsBeforeFlush(): void
	{
		[$service, $db] = $this->ops();
		$postsBefore = $this->countRows($db, 'post');

		try {
			$service->create('post', [
				'user_id' => 1,
				'title' => 'X',
				'content' => 'Y',
				'status' => 'draft',
				'author' => 999,
			], ['dispatchEvents' => false]);
			$this->fail('Expected RELATED_NOT_FOUND');
		} catch (RestApiError $error) {
			$this->assertSame('RELATED_NOT_FOUND', $error->getErrorCode());
			$this->assertSame('author', $error->getField());
			$this->assertArrayHasKey('author', $error->getValidationErrors());
		}

		$this->assertSame($postsBefore, $this->countRows($db, 'post'));
	}

	public function testMissingImplicitExistingItemFails(): void
	{
		[$service] = $this->ops();

		try {
			$service->create('post', [
				'user_id' => 1,
				'title' => 'X',
				'content' => 'Y',
				'status' => 'draft',
				'tags' => [999],
			], ['dispatchEvents' => false]);
			$this->fail('Expected RELATED_NOT_FOUND');
		} catch (RestApiError $error) {
			$this->assertSame('RELATED_NOT_FOUND', $error->getErrorCode());
			$this->assertSame('tags.0', $error->getField());
		}
	}

	public function testMissingImplicitExistingItemWithUpdatesCreatesRelated(): void
	{
		[$service, $db] = $this->ops();

		$result = $service->create('post', [
			'user_id' => 1,
			'title' => 'X',
			'content' => 'Y',
			'status' => 'draft',
			'tags' => [['id' => 999, 'name' => 'Nope']],
		], ['dispatchEvents' => false]);

		$this->assertGreaterThan(0, (int) ($result['id'] ?? 0));
		$tag = $db->database()->query('SELECT id, name FROM tag WHERE id = 999')->fetch();
		$this->assertNotFalse($tag);
		$this->assertSame('Nope', $tag['name']);
		$link = $db->database()->query('SELECT post_id, tag_id FROM post_tag WHERE tag_id = 999')->fetch();
		$this->assertNotFalse($link);
		$this->assertSame((int) $result['id'], (int) $link['post_id']);
	}

	public function testMissingToOneObjectTargetCreatesRelated(): void
	{
		[$service, $db] = $this->ops();

		$result = $service->create('post', [
			'title' => 'X',
			'content' => 'Y',
			'status' => 'draft',
			'author' => ['id' => 999, 'name' => 'Ghost'],
		], ['dispatchEvents' => false]);

		$this->assertSame(999, (int) ($result['user_id'] ?? 0));
		$user = $db->database()->query('SELECT id, name FROM user WHERE id = 999')->fetch();
		$this->assertNotFalse($user);
		$this->assertSame('Ghost', $user['name']);
	}

	public function testMissingExplicitUpdateItemFails(): void
	{
		[$service] = $this->attachmentOps();

		try {
			$service->update('post', '1', [
				'attachments' => [
					'update' => [['id' => 999, 'title' => 'Ghost']],
				],
			], ['dispatchEvents' => false]);
			$this->fail('Expected RELATED_NOT_FOUND');
		} catch (RestApiError $error) {
			$this->assertSame('RELATED_NOT_FOUND', $error->getErrorCode());
			$this->assertSame('attachments.update.0', $error->getField());
		}
	}

	public function testMissingExplicitDeleteItemFails(): void
	{
		[$service] = $this->attachmentOps();

		try {
			$service->update('post', '1', [
				'attachments' => [
					'delete' => [999],
				],
			], ['dispatchEvents' => false]);
			$this->fail('Expected RELATED_NOT_FOUND');
		} catch (RestApiError $error) {
			$this->assertSame('RELATED_NOT_FOUND', $error->getErrorCode());
			$this->assertSame('attachments.delete.0', $error->getField());
		}
	}

	public function testExplicitO2MUpdateOutOfScopeFails(): void
	{
		[$service, $db] = $this->twoParentAttachmentOps();

		try {
			$service->update('post', '1', [
				'attachments' => [
					'update' => [['id' => 20, 'title' => 'Hijack']],
				],
			], ['dispatchEvents' => false]);
			$this->fail('Expected INVALID_RELATION_TARGET');
		} catch (RestApiError $error) {
			$this->assertSame('INVALID_RELATION_TARGET', $error->getErrorCode());
			$this->assertSame('attachments.update.0', $error->getField());
		}

		$stmt = $db->database()->query('SELECT title FROM post_attachment WHERE id = 20');
		$row = $stmt->fetch();
		$stmt->close();
		$this->assertSame('Other', $row['title']);
	}

	public function testExplicitO2MDeleteOutOfScopeFails(): void
	{
		[$service, $db] = $this->twoParentAttachmentOps();

		try {
			$service->update('post', '1', [
				'attachments' => [
					'delete' => [20],
				],
			], ['dispatchEvents' => false]);
			$this->fail('Expected INVALID_RELATION_TARGET');
		} catch (RestApiError $error) {
			$this->assertSame('INVALID_RELATION_TARGET', $error->getErrorCode());
			$this->assertSame('attachments.delete.0', $error->getField());
		}

		$this->assertSame(1, $this->countRows($db, 'post_attachment', 'id = 20'));
	}

	public function testExplicitO2MInScopeUpdateAndDeleteSucceed(): void
	{
		[$service, $db] = $this->twoParentAttachmentOps();

		$service->update('post', '1', [
			'attachments' => [
				'update' => [['id' => 10, 'title' => 'Updated']],
				'delete' => [11],
			],
		], ['dispatchEvents' => false]);

		$stmt = $db->database()->query('SELECT id, title FROM post_attachment WHERE post_id = 1 ORDER BY id');
		$rows = $stmt->fetchAll();
		$stmt->close();
		$this->assertCount(1, $rows);
		$this->assertSame(10, (int) $rows[0]['id']);
		$this->assertSame('Updated', $rows[0]['title']);
		$this->assertSame(1, $this->countRows($db, 'post_attachment', 'id = 20'));
	}

	public function testExplicitM2MUpdateOutOfScopeFails(): void
	{
		[$service] = $this->ops();

		try {
			// Tag 3 exists but is not linked to post 1 (post 1 has tags 1,2).
			$service->update('post', '1', [
				'tags' => [
					'update' => [['id' => 3, 'name' => 'Hijack']],
				],
			], ['dispatchEvents' => false]);
			$this->fail('Expected INVALID_RELATION_TARGET');
		} catch (RestApiError $error) {
			$this->assertSame('INVALID_RELATION_TARGET', $error->getErrorCode());
			$this->assertSame('tags.update.0', $error->getField());
		}
	}

	public function testExplicitM2MDeleteOutOfScopeFails(): void
	{
		[$service, $db] = $this->ops();

		try {
			$service->update('post', '1', [
				'tags' => [
					'delete' => [3],
				],
			], ['dispatchEvents' => false]);
			$this->fail('Expected INVALID_RELATION_TARGET');
		} catch (RestApiError $error) {
			$this->assertSame('INVALID_RELATION_TARGET', $error->getErrorCode());
			$this->assertSame('tags.delete.0', $error->getField());
		}

		$this->assertSame(1, $this->countRows($db, 'tag', 'id = 3'));
	}

	public function testImplicitAssignsUnrelatedExistingItem(): void
	{
		[$service, $db] = $this->ops();

		$service->update('post', '1', [
			'tags' => [1, 2, 3],
		], ['dispatchEvents' => false]);

		$stmt = $db->database()->query('SELECT tag_id FROM post_tag WHERE post_id = 1 ORDER BY tag_id');
		$ids = array_map('intval', array_column($stmt->fetchAll(), 'tag_id'));
		$stmt->close();
		$this->assertSame([1, 2, 3], $ids);
	}

	public function testImplicitOmitsUnlinkWithoutDelete(): void
	{
		[$service, $db] = $this->ops();

		$service->update('post', '1', [
			'tags' => [2],
		], ['dispatchEvents' => false]);

		$stmt = $db->database()->query('SELECT tag_id FROM post_tag WHERE post_id = 1 ORDER BY tag_id');
		$ids = array_map('intval', array_column($stmt->fetchAll(), 'tag_id'));
		$stmt->close();
		$this->assertSame([2], $ids);
		$this->assertSame(1, $this->countRows($db, 'tag', 'id = 1'));
	}

	public function testImplicitExistingItemWithUpdatesAssignsAndUpdates(): void
	{
		[$service, $db] = $this->ops();

		$service->update('post', '1', [
			'tags' => [
				['id' => 3, 'name' => 'REST Updated'],
			],
		], ['dispatchEvents' => false]);

		$stmt = $db->database()->query('SELECT tag_id FROM post_tag WHERE post_id = 1 ORDER BY tag_id');
		$ids = array_map('intval', array_column($stmt->fetchAll(), 'tag_id'));
		$stmt->close();
		$this->assertSame([3], $ids);

		$stmt = $db->database()->query('SELECT name FROM tag WHERE id = 3');
		$row = $stmt->fetch();
		$stmt->close();
		$this->assertSame('REST Updated', $row['name']);
	}

	public function testDuplicateImplicitScalarIdentitiesRejected(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$parser = new DirectusPayloadParser();

		try {
			$parser->parse($registry->getCollection('post'), [
				'title' => 'X',
				'tags' => [1, 1],
			]);
			$this->fail('Expected DUPLICATE_RELATED_IDENTITY');
		} catch (RestApiError $error) {
			$this->assertSame('DUPLICATE_RELATED_IDENTITY', $error->getErrorCode());
			$this->assertSame('tags.1', $error->getField());
		}
	}

	public function testDuplicateImplicitScalarAndObjectRejected(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$parser = new DirectusPayloadParser();

		try {
			$parser->parse($registry->getCollection('post'), [
				'tags' => [3, ['id' => 3, 'name' => 'Updated']],
			]);
			$this->fail('Expected DUPLICATE_RELATED_IDENTITY');
		} catch (RestApiError $error) {
			$this->assertSame('DUPLICATE_RELATED_IDENTITY', $error->getErrorCode());
			$this->assertSame('tags.1', $error->getField());
		}
	}

	public function testDuplicateExplicitUpdateAndDeleteRejected(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$definitions->collection('post_attachment')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('post_id', 'int')->type('int')->nullable(false)->end()
			->field('title', 'string')->type('string')->nullable(true)->end()
			->end();
		$definitions->collection('post')->hasMany('attachments', 'post_attachment')
			->innerKey('id')->outerKey('post_id')->end();
		$registry = $this->buildRegistry($definitions);

		$parser = new DirectusPayloadParser();

		try {
			$parser->parse($registry->getCollection('post'), [
				'attachments' => [
					'update' => [
						['id' => 3, 'title' => 'A'],
						['id' => 3, 'title' => 'B'],
					],
				],
			]);
			$this->fail('Expected duplicate update rejection');
		} catch (RestApiError $error) {
			$this->assertSame('DUPLICATE_RELATED_IDENTITY', $error->getErrorCode());
			$this->assertSame('attachments.update.1', $error->getField());
		}

		try {
			$parser->parse($registry->getCollection('post'), [
				'attachments' => [
					'delete' => [4, 4],
				],
			]);
			$this->fail('Expected duplicate delete rejection');
		} catch (RestApiError $error) {
			$this->assertSame('DUPLICATE_RELATED_IDENTITY', $error->getErrorCode());
			$this->assertSame('attachments.delete.1', $error->getField());
		}

		try {
			$parser->parse($registry->getCollection('post'), [
				'attachments' => [
					'update' => [['id' => 5, 'title' => 'A']],
					'delete' => [5],
				],
			]);
			$this->fail('Expected update/delete overlap rejection');
		} catch (RestApiError $error) {
			$this->assertSame('DUPLICATE_RELATED_IDENTITY', $error->getErrorCode());
			$this->assertSame('attachments.delete.0', $error->getField());
		}
	}

	public function testCompositeKeyFieldOrderNormalizesForDuplicateDetection(): void
	{
		$definitions = new Definitions();
		$definitions->collection('junction')
			->primaryKey('left_id', 'right_id')
			->field('left_id', 'int')->type('int')->nullable(false)->end()
			->field('right_id', 'int')->type('int')->nullable(false)->end()
			->end();
		$registry = $this->buildRegistry($definitions);

		$collection = $registry->getCollection('junction');
		$first = new Key($collection, ['left_id' => 1, 'right_id' => 2]);
		$second = new Key($collection, ['right_id' => 2, 'left_id' => 1]);

		$this->assertTrue($first->equals($second));
		$this->assertSame($first->getHash(), $second->getHash());
	}

	public function testBehaviorTransformScalarChangePersists(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$definitions->collection('user')->use(ForceUserNameBehavior::class);
		$registry = $this->buildRegistry($definitions);

		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$service = $this->createDirectusOperations($registry, $runtime);

		$created = $service->create('user', [
			'name' => 'Original',
			'email' => 'hook@test.com',
		]);

		$this->assertSame('Hooked', $created['name']);
	}

	public function testBehaviorTransformCanPersistScalarAbsentFromCreatePayload(): void
	{
		$definitions = new Definitions();
		$this->createUserCollection($definitions);

		$definitions->collection('article')
			->table('article')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('title', 'string')->type('string')->nullable(false)->end()
			->field('createdby_id', 'int')->type('int')->column('createdby')->nullable(false)->end()
			->belongsTo('createdby', 'user')
				->innerKey('createdby_id')
				->outerKey('id')
				->end()
			->use(StampArticleCreatorBehavior::class);
		$registry = $this->buildRegistry($definitions);

		$db = new PdoSqliteTestDatabase([
			'user' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'name' => 'TEXT',
					'email' => 'TEXT',
					'password' => 'TEXT',
				],
				'rows' => [
					['id' => 1, 'name' => 'Creator', 'email' => 'creator@test.com', 'password' => 'secret'],
				],
			],
			'article' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'title' => 'TEXT NOT NULL',
					'createdby' => 'INTEGER NOT NULL',
				],
				'rows' => [],
			],
		]);

		$runtime = $this->createItems($registry, $db);
		$service = $this->createDirectusOperations($registry, $runtime);

		$created = $service->create('article', [
			'title' => 'Hooked metadata',
		]);

		$this->assertSame(1, (int) $created['createdby_id']);

		$stmt = $db->database()->query('SELECT createdby FROM article WHERE id = ?', [(int) $created['id']]);
		$row = $stmt->fetch();
		$stmt->close();
		$this->assertSame(1, (int) $row['createdby']);
	}

	public function testDeniedPolicySkipsFlushAndAfterCommit(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$recorder = new HardeningWriteRecorderBehavior();
		$definitions->collection('user')
			->policy(DenyUserCreatePolicy::class)
			->use(HardeningWriteRecorderBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);

		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$service = $this->createDirectusOperations($registry, $runtime, services: [HardeningWriteRecorderBehavior::class => $recorder]);
		$before = $this->countRows($db, 'user');

		try {
			$service->create('user', ['name' => 'Nope', 'email' => 'nope@test.com']);
			$this->fail('Expected AccessDeniedException');
		} catch (AccessDeniedException) {
		}

		$this->assertSame([], $recorder->events);
		$this->assertSame($before, $this->countRows($db, 'user'));
	}

	public function testBehaviorHandleTransformAndAfterCommitRunForParentAndChild(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$recorder = new HardeningWriteRecorderBehavior();

		$definitions->collection('user')->use(HardeningWriteRecorderBehavior::class);
		$definitions->collection('post')->use(HardeningWriteRecorderBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);

		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$service = $this->createDirectusOperations($registry, $runtime, services: [HardeningWriteRecorderBehavior::class => $recorder]);

		$service->create('user', [
			'name' => 'Nested',
			'email' => 'nested@test.com',
			'posts' => [
				['title' => 'Child', 'content' => 'Body', 'status' => 'draft'],
			],
		]);

		$this->assertSame('handle:in:user', $recorder->events[0]);
		$this->assertContains('transform:user:insert', $recorder->events);
		$this->assertContains('transform:post:insert', $recorder->events);
		$this->assertContains('after:user:insert', $recorder->events);
		$this->assertContains('after:post:insert', $recorder->events);
		$this->assertSame('handle:out:user', $recorder->events[count($recorder->events) - 1]);
	}

	public function testBatchRollsBackWhenLaterItemHasMissingRelatedIdentity(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$coordinator = $this->coordinator($registry, $runtime);
		$before = $this->countRows($db, 'post');

		try {
			$coordinator->batchCreate($registry->getCollection('post'), [
				[
					'user_id' => 1,
					'title' => 'Ok',
					'content' => 'Body',
					'status' => 'draft',
				],
				[
					'user_id' => 1,
					'title' => 'Bad',
					'content' => 'Body',
					'status' => 'draft',
					'author' => 999,
				],
			]);
			$this->fail('Expected RELATED_NOT_FOUND');
		} catch (RestApiError $error) {
			$this->assertSame('RELATED_NOT_FOUND', $error->getErrorCode());
		}

		$this->assertSame($before, $this->countRows($db, 'post'));
	}

	public function testBatchNoAfterCommitOnFailure(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$recorder = new HardeningWriteRecorderBehavior();
		$definitions->collection('post')->use(HardeningWriteRecorderBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);

		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$coordinator = $this->coordinator($registry, $runtime, [HardeningWriteRecorderBehavior::class => $recorder]);

		try {
			$coordinator->batchCreate($registry->getCollection('post'), [
				[
					'user_id' => 1,
					'title' => 'Ok',
					'content' => 'Body',
					'status' => 'draft',
				],
				[
					'user_id' => 1,
					'title' => 'Bad',
					'content' => 'Body',
					'status' => 'draft',
					'tags' => [999],
				],
			]);
			$this->fail('Expected RELATED_NOT_FOUND');
		} catch (RestApiError) {
			// expected
		}

		$afterEvents = array_filter($recorder->events, static fn (string $e): bool => str_starts_with($e, 'after:'));
		$this->assertSame([], $afterEvents);
	}

	public function testBatchItemUpdatesRelatedThenAnotherRootReferencesIt(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$coordinator = $this->coordinator($registry, $runtime);

		$results = $coordinator->batchUpdate($registry->getCollection('post'), [
			[
				'identity' => '1',
				'input' => [
					'tags' => [
						'update' => [['id' => 1, 'name' => 'PHP Batch']],
					],
				],
			],
			[
				'identity' => '2',
				'input' => [
					'tags' => [1],
				],
			],
		]);

		$this->assertCount(2, $results);

		$stmt = $db->database()->query('SELECT name FROM tag WHERE id = 1');
		$row = $stmt->fetch();
		$stmt->close();
		$this->assertSame('PHP Batch', $row['name']);

		$stmt = $db->database()->query('SELECT tag_id FROM post_tag WHERE post_id = 2 ORDER BY tag_id');
		$ids = array_map('intval', array_column($stmt->fetchAll(), 'tag_id'));
		$stmt->close();
		$this->assertSame([1], $ids);
	}

	public function testBatchRetainedAndExplicitPatchesToTheSameFieldConflict(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$tag = $registry->getCollection('tag');

		try {
			$this->coordinator($registry, $runtime)->batchUpdate($registry->getCollection('post'), [
				['identity' => 1, 'input' => ['tags' => [1, ['id' => 2, 'name' => 'First']]]],
				['identity' => 3, 'input' => ['tags' => ['update' => [['id' => 2, 'name' => 'Second']]]]],
			]);
			$this->fail('Expected conflicting representations of the same tag');
		} catch (SyncException) {
			$this->assertSame('GraphQL', $this->findRow($runtime, $tag, 2)['name']);
		}
	}

	public function testBatchExplicitDeleteOfAnAlreadyRemovedMemberFailsAtTheSecondPath(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);

		try {
			$this->coordinator($registry, $runtime)->batchUpdate($registry->getCollection('post'), [
				['identity' => 1, 'input' => ['title' => 'Rolled back', 'tags' => ['delete' => [2]]]],
				['identity' => 3, 'input' => ['tags' => ['delete' => [3, 2]]]],
			]);
			$this->fail('Expected RELATED_NOT_FOUND for the second delete of tag 2');
		} catch (RestApiError $error) {
			$this->assertSame('RELATED_NOT_FOUND', $error->getErrorCode());
			$this->assertSame('tags.delete.1', $error->getField());
		}

		$this->assertSame(3, $this->countRows($db, 'tag'));
		$this->assertSame(0, $this->countRows($db, 'post', "title = 'Rolled back'"));
	}

	public function testBatchRepeatingAnExclusiveOmissionDeletesOnce(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$definitions->collection('user')->hasMany('posts')->exclusive(true);
		$recorder = new HardeningWriteRecorderBehavior();
		$definitions->collection('post')->use(HardeningWriteRecorderBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);
		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$user = $registry->getCollection('user');

		$this->coordinator($registry, $runtime, [HardeningWriteRecorderBehavior::class => $recorder])->batchUpdate($user, [
			['identity' => 1, 'input' => ['posts' => [1]]],
			['identity' => 1, 'input' => ['posts' => [1]]],
		]);

		$this->assertSame([2], $recorder->deletedIds('post'));
		$this->assertSame([], $recorder->updatedIds('post'));
		$this->assertSame(0, $this->countRows($db, 'post', 'id = 2'));
		$this->assertSame(1, $this->countRows($db, 'post', 'id = 1 AND user_id = 1'));
	}

	public function testBatchItemDeletesRelatedThenAnotherRootReferencingItFailsCleanly(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$db = $this->createFullDatabase();
		$items = $this->createItems($registry, $db);
		$coordinator = $this->coordinator($registry, $items);
		$beforeTags = $this->countRows($db, 'tag');

		try {
			$coordinator->batchUpdate($registry->getCollection('post'), [
				[
					'identity' => '1',
					'input' => [
						'tags' => [
							'delete' => [2],
						],
					],
				],
				[
					'identity' => '2',
					'input' => [
						'tags' => [2],
					],
				],
			]);
			$this->fail('Expected RELATED_NOT_FOUND after earlier batch root deleted the identity');
		} catch (RestApiError $error) {
			$this->assertSame('RELATED_NOT_FOUND', $error->getErrorCode());
			$this->assertSame('tags.0', $error->getField());
		}

		$this->assertSame($beforeTags, $this->countRows($db, 'tag'));
	}

	public function testBatchTwoRootsAssignSameRelatedItem(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$db = $this->createFullDatabase();
		$items = $this->createItems($registry, $db);
		$coordinator = $this->coordinator($registry, $items);

		$coordinator->batchUpdate($registry->getCollection('post'), [
			[
				'identity' => '1',
				'input' => ['tags' => [1, 3]],
			],
			[
				'identity' => '2',
				'input' => ['tags' => [3]],
			],
		]);

		$stmt = $db->database()->query('SELECT tag_id FROM post_tag WHERE post_id = 1 ORDER BY tag_id');
		$this->assertSame([1, 3], array_map('intval', array_column($stmt->fetchAll(), 'tag_id')));
		$stmt->close();

		$stmt = $db->database()->query('SELECT tag_id FROM post_tag WHERE post_id = 2 ORDER BY tag_id');
		$this->assertSame([3], array_map('intval', array_column($stmt->fetchAll(), 'tag_id')));
		$stmt->close();
	}

	public function testBatchCannotReferenceIdentityCreatedByEarlierRootInSameBatch(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$db = $this->createFullDatabase();
		$items = $this->createItems($registry, $db);
		$coordinator = $this->coordinator($registry, $items);

		try {
			$coordinator->batchCreate($registry->getCollection('user'), [
				[
					'id' => 50,
					'name' => 'Manual',
					'email' => 'manual@test.com',
				],
				[
					'name' => 'ChildOwner',
					'email' => 'child@test.com',
					'posts' => [
						[
							'title' => 'Needs author 50',
							'content' => 'Body',
							'status' => 'draft',
							'author' => 50,
						],
					],
				],
			]);
			$this->fail('Expected RELATED_NOT_FOUND for cross-root create-then-reference');
		} catch (RestApiError $error) {
			$this->assertSame('RELATED_NOT_FOUND', $error->getErrorCode());
		}

		$this->assertSame(0, $this->countRows($db, 'user', 'id = 50'));
	}

	public function testBelongsToBareReferencesDoNotUpdateTargetWhileEditsDo(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$recorder = new HardeningWriteRecorderBehavior();
		$definitions->collection('user')->use(HardeningWriteRecorderBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);
		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$post = $registry->getCollection('post');
		$user = $registry->getCollection('user');

		$coordinator = $this->coordinator($registry, $runtime, [HardeningWriteRecorderBehavior::class => $recorder]);
		$coordinator->update($post, 1, ['author' => 2]);
		$coordinator->update($post, 1, ['author' => ['id' => 3]]);
		$this->assertSame([], $recorder->updatedIds('user'));
		$this->assertSame(3, (int) $this->findRow($runtime, $post, 1)['user_id']);

		$coordinator->update($post, 1, ['author' => ['id' => 2, 'name' => 'Ada']]);
		$this->assertSame([2], $recorder->updatedIds('user'));
		$this->assertSame('Ada', $this->findRow($runtime, $user, 2)['name']);
	}

	public function testManyToManyBareReferencesDoNotUpdateTargetWhileEditsDo(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$recorder = new HardeningWriteRecorderBehavior();
		$definitions->collection('tag')->use(HardeningWriteRecorderBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);
		$db = $this->createFullDatabase();
		$runtime = $this->createItems($registry, $db);
		$post = $registry->getCollection('post');
		$tag = $registry->getCollection('tag');

		$coordinator = $this->coordinator($registry, $runtime, [HardeningWriteRecorderBehavior::class => $recorder]);
		$coordinator->update($post, 1, ['tags' => [1, 3]]);
		$coordinator->update($post, 1, ['tags' => [['id' => 1], ['id' => 2]]]);
		$this->assertSame([], $recorder->updatedIds('tag'));

		$coordinator->update($post, 1, ['tags' => [1, ['id' => 2, 'name' => 'GraphQL Edited']]]);
		$this->assertSame([2], $recorder->updatedIds('tag'));
		$this->assertSame('GraphQL Edited', $this->findRow($runtime, $tag, 2)['name']);
	}

	public function testHasManyRetainedBareRefsAreSilentWhileReparentAndNullableUnlinkEnforceChildUpdatePolicy(): void
	{
		$definitions = new Definitions();
		$this->createUserCollection($definitions);
		$this->createPostCollection($definitions);
		$definitions->collection('post')->field('user_id')->nullable(true);
		$definitions->collection('user')->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->nullable(true)->end();
		$recorder = new HardeningWriteRecorderBehavior();
		$definitions->collection('post')->use(HardeningWriteRecorderBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);
		$user = $registry->getCollection('user');
		$post = $registry->getCollection('post');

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
					['id' => 1, 'user_id' => 1, 'title' => 'P1', 'content' => 'B1', 'status' => 'published', 'created_at' => null],
					['id' => 2, 'user_id' => 1, 'title' => 'P2', 'content' => 'B2', 'status' => 'draft', 'created_at' => null],
					['id' => 3, 'user_id' => 2, 'title' => 'P3', 'content' => 'B3', 'status' => 'published', 'created_at' => null],
				],
			],
		]);
		$runtime = $this->createItems($registry, $db);

		$coordinator = $this->coordinator($registry, $runtime, [HardeningWriteRecorderBehavior::class => $recorder]);
		$coordinator->update($user, 1, ['posts' => [1, 2]]);
		$this->assertSame([], $recorder->updatedIds('post'));

		$coordinator->update($user, 1, ['posts' => [1, 3]]);
		$updatedIds = $recorder->updatedIds('post');
		sort($updatedIds);
		$this->assertSame([2, 3], $updatedIds);
		$this->assertNull($this->findRow($runtime, $post, 2)['user_id']);
		$this->assertSame(1, (int) $this->findRow($runtime, $post, 3)['user_id']);

		// Child update policy can deny both reparenting and nullable unlinking.
		$definitions->collection('post')->policy(DenyChildUpdatePolicy::class);
		$strictRegistry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);
		$strictUser = $strictRegistry->getCollection('user');
		$strictCoordinator = $this->coordinator($strictRegistry, $runtime, [HardeningWriteRecorderBehavior::class => $recorder]);

		try {
			$strictCoordinator->update($strictUser, 1, ['posts' => [1, 2, 3]]);
			$this->fail('Expected AccessDeniedException on reparent');
		} catch (AccessDeniedException) {
		}

		try {
			$strictCoordinator->update($strictUser, 1, ['posts' => [1]]);
			$this->fail('Expected AccessDeniedException on unlink');
		} catch (AccessDeniedException) {
		}
	}

	public function testHasOneBareReferenceAndExclusiveOrNullableLifecycle(): void
	{
		$definitions = new Definitions();
		$this->createUserCollection($definitions);
		$definitions->collection('profile')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('user_id', 'int')->type('int')->nullable(true)->end()
			->field('displayName', 'string')->type('string')->column('display_name')->nullable(true)->end()
			->use(HardeningWriteRecorderBehavior::class);
		$definitions->collection('user')->hasOne('profile', 'profile')->innerKey('id')->outerKey('user_id')->nullable(true)->end();
		$recorder = new HardeningWriteRecorderBehavior();
		$registry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);
		$user = $registry->getCollection('user');
		$profile = $registry->getCollection('profile');

		$db = new PdoSqliteTestDatabase([
			'user' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT', 'email' => 'TEXT', 'password' => 'TEXT'],
				'rows' => [
					['id' => 1, 'name' => 'John', 'email' => 'john@test.com', 'password' => 'secret1'],
					['id' => 2, 'name' => 'Jane', 'email' => 'jane@test.com', 'password' => 'secret2'],
				],
			],
			'profile' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'user_id' => 'INTEGER NULL', 'display_name' => 'TEXT'],
				'rows' => [
					['id' => 1, 'user_id' => 1, 'display_name' => 'John Profile'],
					['id' => 2, 'user_id' => null, 'display_name' => 'Spare Profile'],
					['id' => 3, 'user_id' => 2, 'display_name' => 'Jane Profile'],
				],
			],
		]);
		$runtime = $this->createItems($registry, $db);

		$coordinator = $this->coordinator($registry, $runtime, [HardeningWriteRecorderBehavior::class => $recorder]);

		// Retained bare references (scalar and ID-only object) stay silent.
		$coordinator->update($user, 1, ['profile' => 1]);
		$coordinator->update($user, 1, ['profile' => ['id' => 1]]);
		$this->assertSame([], $recorder->updatedIds('profile'));

		// Reparenting profile #2 onto user #1 updates both #2 (new owner) and #1 (nullable unlink).
		$coordinator->update($user, 1, ['profile' => 2]);
		$updatedIds = $recorder->updatedIds('profile');
		sort($updatedIds);
		$this->assertSame([1, 2], $updatedIds);
		$this->assertNull($this->findRow($runtime, $profile, 1)['user_id']);
		$this->assertSame(1, (int) $this->findRow($runtime, $profile, 2)['user_id']);

		// Clearing nullable has-one updates the unlinked child.
		$recorder->reset();
		$coordinator->update($user, 1, ['profile' => null]);
		$this->assertSame([2], $recorder->updatedIds('profile'));
		$this->assertNull($this->findRow($runtime, $profile, 2)['user_id']);

		// Exclusive has-one: retained scalar edit updates without deleting; replacing/clearing deletes previous.
		$definitions->collection('user')->hasOne('profile')->exclusive(true);
		$exclusiveRegistry = $this->buildRegistry($definitions, services: [HardeningWriteRecorderBehavior::class => $recorder]);
		$exclusiveUser = $exclusiveRegistry->getCollection('user');
		$exclusiveProfile = $exclusiveRegistry->getCollection('profile');
		$exclusiveCoordinator = $this->coordinator($exclusiveRegistry, $runtime, [HardeningWriteRecorderBehavior::class => $recorder]);
		$recorder->reset();
		$exclusiveCoordinator->update($exclusiveUser, 2, ['profile' => ['id' => 3, 'displayName' => 'Jane Edited']]);
		$this->assertSame([3], $recorder->updatedIds('profile'));
		$this->assertSame([], $recorder->deletedIds('profile'));
		$this->assertSame('Jane Edited', $this->findRow($runtime, $exclusiveProfile, 3)['displayName']);
		$this->assertSame(2, (int) $this->findRow($runtime, $exclusiveProfile, 3)['user_id']);

		$recorder->reset();
		$exclusiveCoordinator->update($exclusiveUser, 2, ['profile' => ['id' => 1]]);
		$this->assertSame([1], $recorder->updatedIds('profile'));
		$this->assertSame([3], $recorder->deletedIds('profile'));
		$this->assertNull($this->findRow($runtime, $exclusiveProfile, 3));

		$recorder->reset();
		$exclusiveCoordinator->update($exclusiveUser, 2, ['profile' => null]);
		$this->assertSame([1], $recorder->deletedIds('profile'));
		$this->assertNull($this->findRow($runtime, $exclusiveProfile, 1));
	}

	/**
	 * @return array{0: object, 1: PdoSqliteTestDatabase}
	 */
	private function ops(): array
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$registry = $this->buildRegistry($definitions);
		$db = $this->createFullDatabase();
		$items = $this->createItems($registry, $db);

		return [$this->createDirectusOperations($registry, $items), $db];
	}

	/**
	 * @return array{0: object, 1: PdoSqliteTestDatabase}
	 */
	private function attachmentOps(): array
	{
		return $this->twoParentAttachmentOps(singleParent: true);
	}

	/**
	 * @return array{0: object, 1: PdoSqliteTestDatabase}
	 */
	private function twoParentAttachmentOps(bool $singleParent = false): array
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$definitions->collection('post_attachment')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
			->field('post_id', 'int')->type('int')->nullable(false)->end()
			->field('title', 'string')->type('string')->nullable(true)->end()
			->end();
		$definitions->collection('post')->hasMany('attachments', 'post_attachment')
			->innerKey('id')->outerKey('post_id')->end();
		$registry = $this->buildRegistry($definitions);

		$rows = [
			['id' => 10, 'post_id' => 1, 'title' => 'Keep'],
			['id' => 11, 'post_id' => 1, 'title' => 'Remove'],
		];
		if (! $singleParent) {
			$rows[] = ['id' => 20, 'post_id' => 2, 'title' => 'Other'];
		}

		$db = new PdoSqliteTestDatabase([
			'user' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT', 'email' => 'TEXT', 'password' => 'TEXT'],
				'rows' => [['id' => 1, 'name' => 'John', 'email' => 'john@test.com', 'password' => 'secret1']],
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
					['id' => 1, 'user_id' => 1, 'title' => 'Post', 'content' => 'Body', 'status' => 'published', 'created_at' => null],
					['id' => 2, 'user_id' => 1, 'title' => 'Other', 'content' => 'Body', 'status' => 'published', 'created_at' => null],
				],
			],
			'post_attachment' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'post_id' => 'INTEGER NOT NULL',
					'title' => 'TEXT',
				],
				'rows' => $rows,
			],
			'comment' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'post_id' => 'INTEGER NOT NULL', 'body' => 'TEXT', 'author' => 'TEXT'],
				'rows' => [],
			],
			'tag' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT'],
				'rows' => [],
			],
			'post_tag' => [
				'columns' => ['post_id' => 'INTEGER NOT NULL', 'tag_id' => 'INTEGER NOT NULL'],
				'rows' => [],
			],
		]);

		$items = $this->createItems($registry, $db);

		return [$this->createDirectusOperations($registry, $items), $db];
	}

	/**
	 * @param array<string, object> $services
	 */
	private function coordinator(Registry $registry, DataRuntime $runtime, array $services = []): MutationCoordinator
	{
		return $this->createMutationCoordinator($registry, $runtime, services: $services);
	}

	private function countRows(PdoSqliteTestDatabase $db, string $table, ?string $where = null): int
	{
		$sql = 'SELECT COUNT(*) AS c FROM ' . $table;
		if ($where !== null) {
			$sql .= ' WHERE ' . $where;
		}
		$stmt = $db->database()->query($sql);
		$row = $stmt->fetch();
		$stmt->close();

		return (int) ($row['c'] ?? 0);
	}
}

final class ForceUserNameBehavior extends Behavior
{
	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		if ($effect->operation === RowEffectOperation::Insert) {
			$draft->replace($id, $effect->withValue('name', 'Hooked'));
		}
	}
}

final class StampArticleCreatorBehavior extends Behavior
{
	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		if ($effect->operation === RowEffectOperation::Insert) {
			$draft->replace($id, $effect->withValue('createdby_id', 1));
		}
	}
}

final class DenyUserCreatePolicy extends AbstractPolicy
{
	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function get(OperationContext $context): bool
	{
		return true;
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

final class DenyChildUpdatePolicy extends AbstractPolicy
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
		return true;
	}

	public function delete(OperationContext $context): bool
	{
		return true;
	}
}

final class HardeningWriteRecorderBehavior extends Behavior
{
	/** @var list<string> */
	public array $events = [];

	/** @var list<ExecutedWrite> */
	public array $writes = [];

	public function reset(): void
	{
		$this->events = [];
		$this->writes = [];
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		$this->events[] = 'handle:in:' . $context->collection->getName();
		$result = $next();
		$this->events[] = 'handle:out:' . $context->collection->getName();

		return $result;
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		$this->events[] = 'transform:' . $effect->collection->getName() . ':' . $effect->operation->value;
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->events[] = 'after:' . $write->collection->getName() . ':' . $write->operation->value;
		$this->writes[] = $write;
	}

	/** @return list<int> */
	public function updatedIds(string $collection): array
	{
		$ids = [];
		foreach ($this->writes as $write) {
			if ($write->collection->getName() === $collection && $write->operation === RowEffectOperation::Update) {
				$ids[] = (int) $write->getKey()?->getValue();
			}
		}

		return $ids;
	}

	/** @return list<int> */
	public function deletedIds(string $collection): array
	{
		$ids = [];
		foreach ($this->writes as $write) {
			if ($write->collection->getName() === $collection && $write->operation === RowEffectOperation::Delete) {
				$ids[] = (int) $write->getKey()?->getValue();
			}
		}

		return $ids;
	}
}
