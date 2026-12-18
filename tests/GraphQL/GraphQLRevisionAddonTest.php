<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL;

use GraphQL\GraphQL;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\SoftDeletePermission;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Policy\AllowAllPolicy;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DB\DatabaseManager;
use ON\RestApi\Addon\RevisionAddon;
use ON\Validation\CollectionValidator;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\GraphQL\Support\GraphQLTestFixtures;
use Tests\ON\GraphQL\Support\SqliteTestDatabase;

#[RequiresPhpExtension('pdo_sqlite')]
final class GraphQLRevisionAddonTest extends TestCase
{
	use GraphQLTestFixtures;

	public function testRevisionAddonLinksNestedGraphQLWritesAndCapturesOriginalDeltas(): void
	{
		$definitions = new Definitions();
		$definitions->collection('tag')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();

		$definitions->collection('post_tag')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();

		$definitions->collection('comment')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('post_id', 'int')->end()
			->field('body', 'string')->end()
			->end();

		$definitions->collection('author')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end();

		$post = $definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('author_id', 'int')->nullable(true)->end()
			->belongsTo('author', 'author')->innerKey('author_id')->outerKey('id')->end()
			->hasMany('comments', 'comment')->innerKey('id')->outerKey('post_id')->end();
		$post->relation('tags', M2MRelation::class)
			->collection('tag')->innerKey('id')->outerKey('id')
			->through('post_tag')->innerKey('post_id')->outerKey('tag_id')->end()
			->end();

		$db = new SqliteTestDatabase([
			'author' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT'], 'rows' => []],
			'post' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'title' => 'TEXT', 'author_id' => 'INTEGER', 'deleted_at' => 'TEXT'], 'rows' => []],
			'comment' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'post_id' => 'INTEGER', 'body' => 'TEXT'], 'rows' => []],
			'tag' => ['columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT'], 'rows' => []],
			'post_tag' => ['columns' => ['post_id' => 'INTEGER', 'tag_id' => 'INTEGER'], 'rows' => []],
			'revisions' => [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
					'collection' => 'TEXT NOT NULL',
					'item_id' => 'TEXT NOT NULL',
					'action' => 'TEXT NOT NULL',
					'data' => 'TEXT',
					'delta' => 'TEXT',
					'parent' => 'INTEGER',
					'created_at' => 'TEXT NOT NULL',
				],
				'rows' => [],
			],
		]);

		$clock = new Clock();
		$buildServices = [
			Clock::class => $clock,
			SoftDeletes::class => new SoftDeletes($clock),
		];
		foreach (['author', 'post', 'comment', 'tag', 'post_tag'] as $name) {
			$definitions->collection($name)->policy(AllowAllPolicy::class);
		}
		$definitions->collection('post')->use(SoftDeletes::class);
		$registry = $this->buildRegistry($definitions, services: $buildServices, allowAllByDefault: false);

		$runtime = $this->createDataRuntime($db, $buildServices);
		$dbManager = $this->createStub(DatabaseManager::class);
		$dbManager->method('getDatabaseConnection')->willReturn($db->getConnection());
		$revisionAddon = new RevisionAddon($registry, $dbManager, $runtime);
		$revisionAddon->register();

		$services = $buildServices + [
			RevisionAddon::class => $revisionAddon,
		];

		$generator = $this->createGenerator($registry, $db, services: $services, allowAllByDefault: false, runtime: $runtime);
		$generator->addPermissionOperation('restore', SoftDeletePermission::Restore);
		$schema = $generator->generate();

		// 1. Nested create with HasMany (comments), BelongsTo (author), and M2M (tags)
		$createRes = GraphQL::executeQuery($schema, 'mutation {
			create_post(input: {
				title: "Launch",
				author: { name: "Ada" },
				comments: [{ body: "First!" }],
				tags: [{ name: "graphql" }]
			}) {
				id
				title
				author { name }
				comments { body }
				tags { name }
			}
		}')->toArray();

		$this->assertArrayNotHasKey('errors', $createRes, json_encode($createRes));
		$this->assertSame('Ada', $createRes['data']['create_post']['author']['name']);
		$this->assertSame([['body' => 'First!']], $createRes['data']['create_post']['comments']);
		$this->assertSame([['name' => 'graphql']], $createRes['data']['create_post']['tags']);

		$revisions = $db->getConnection()->query('SELECT * FROM revisions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$byCollection = [];
		foreach ($revisions as $rev) {
			$byCollection[$rev['collection']][] = $rev;
		}
		$this->assertCount(1, $byCollection['post']);
		$postRevId = (int) $byCollection['post'][0]['id'];
		$this->assertNull($byCollection['post'][0]['parent']);

		// Child comment, nested BelongsTo author, nested M2M tag, and M2M pivot all link to parent post revision!
		$this->assertSame($postRevId, (int) $byCollection['comment'][0]['parent']);
		$this->assertSame($postRevId, (int) $byCollection['author'][0]['parent']);
		$this->assertSame($postRevId, (int) $byCollection['tag'][0]['parent']);
		$this->assertSame($postRevId, (int) $byCollection['post_tag'][0]['parent']);

		// 2. Update computes delta against original values
		$db->getConnection()->exec('DELETE FROM revisions');
		$updateRes = GraphQL::executeQuery($schema, 'mutation {
			update_post(id: "1", input: { title: "Launch v2" }) { id title }
		}')->toArray();
		$this->assertArrayNotHasKey('errors', $updateRes, json_encode($updateRes));

		$updateRevs = $db->getConnection()->query('SELECT * FROM revisions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$this->assertCount(1, $updateRevs);
		$this->assertSame('update', $updateRevs[0]['action']);
		$delta = json_decode((string) $updateRevs[0]['delta'], true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame(['title' => 'Launch v2'], $delta);

		// 3. Relation-only update synthesizes parent update revision and links new child comment
		$db->getConnection()->exec('DELETE FROM revisions');
		$relUpdate = GraphQL::executeQuery($schema, 'mutation {
			update_post(id: "1", input: { comments: [{ body: "Second!" }] }) { id comments { body } }
		}')->toArray();
		$this->assertArrayNotHasKey('errors', $relUpdate, json_encode($relUpdate));
		$this->assertCount(2, $relUpdate['data']['update_post']['comments']);

		$relRevs = $db->getConnection()->query('SELECT * FROM revisions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$relByCollection = [];
		foreach ($relRevs as $rev) {
			$relByCollection[$rev['collection']] = $rev;
		}
		$this->assertArrayHasKey('post', $relByCollection);
		$this->assertArrayHasKey('comment', $relByCollection);
		$this->assertSame((int) $relByCollection['post']['id'], (int) $relByCollection['comment']['parent']);

		// 4. Soft delete records action='delete', restore records action='update'
		$db->getConnection()->exec('DELETE FROM revisions');
		GraphQL::executeQuery($schema, 'mutation { delete_post(id: "1") { id } }');
		$softDelRevs = $db->getConnection()->query('SELECT * FROM revisions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$this->assertCount(1, $softDelRevs);
		$this->assertSame('delete', $softDelRevs[0]['action']);

		$db->getConnection()->exec('DELETE FROM revisions');
		$restoreRes = GraphQL::executeQuery($schema, 'mutation { restore_post(id: "1") { id deleted_at } }')->toArray();
		$this->assertArrayNotHasKey('errors', $restoreRes, json_encode($restoreRes));
		$restoreRevs = $db->getConnection()->query('SELECT * FROM revisions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$this->assertCount(1, $restoreRevs);
		$this->assertSame('update', $restoreRevs[0]['action']);

		// 5. Direct DataRuntime/Session writes also link nested revisions to parent
		$db->getConnection()->exec('DELETE FROM revisions');
		$sessionRuntime = $runtime
			->withServices(new ContainerServiceResolver($this->createTestContainer($services)))
			->forUser(null)
			->withValidator(new ExecutedWriteValidator(new CollectionValidator()));
		$session = $sessionRuntime->session();
		$session->create(['title' => 'From Session', 'comments' => [['body' => 'Session comment']]], $registry->getCollection('post'));
		$session->flush();
		$repoRevs = $db->getConnection()->query('SELECT * FROM revisions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$repoByCollection = [];
		foreach ($repoRevs as $rev) {
			$repoByCollection[$rev['collection']] = $rev;
		}
		$this->assertSame((int) $repoByCollection['post']['id'], (int) $repoByCollection['comment']['parent']);
	}
}
