<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ON\Application;
use ON\Auth\User\StandardUser;
use ON\Config\ConfigExtension;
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
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\DataIntegration\Behavior\FileUpload;
use ON\RestApi\Action\Directus\ListAction;
use ON\RestApi\Addon\RevisionAddon;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\RestApiConfig;
use ON\RestApi\RestApiExecutor;
use ON\Storage\StorageExtension;
use ON\Storage\StorageManager;
use ON\Testing\Preset\RestApiPreset;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use UnitEnum;

#[RequiresPhpExtension('pdo_sqlite')]
final class RestApiPoliciesAndBehaviorsTest extends TestCase
{
	/** @var list<string> */
	private array $tempDirs = [];

	protected function tearDown(): void
	{
		parent::tearDown();

		foreach ($this->tempDirs as $dir) {
			$this->removeDirectory($dir);
		}
		$this->tempDirs = [];
	}

	public function testDefaultDenyEnforcesUnauthenticatedAndForbiddenAcrossAllRestEndpoints(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)
				->withCollections(static function (Definitions $registry): void {
					$registry->collection('secret')
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->nullable(true)->end()
						->end();
				});
		});

		$this->fixtures()->create('secret', ['title' => 'Locked']);

		// Guest receives 401 UNAUTHENTICATED on every endpoint.
		$this->getJson('/items/secret')->assertUnauthorized()->assertJsonPath('errors.0.extensions.code', 'UNAUTHENTICATED');
		$this->getJson('/items/secret/1')->assertUnauthorized()->assertJsonPath('errors.0.extensions.code', 'UNAUTHENTICATED');
		$this->postJson('/items/secret', ['title' => 'New'])->assertUnauthorized()->assertJsonPath('errors.0.extensions.code', 'UNAUTHENTICATED');
		$this->patchJson('/items/secret/1', ['title' => 'Edit'])->assertUnauthorized()->assertJsonPath('errors.0.extensions.code', 'UNAUTHENTICATED');
		$this->patchJson('/items/secret', [['id' => 1, 'title' => 'Edit']])->assertUnauthorized()->assertJsonPath('errors.0.extensions.code', 'UNAUTHENTICATED');
		$this->deleteJson('/items/secret/1')->assertUnauthorized()->assertJsonPath('errors.0.extensions.code', 'UNAUTHENTICATED');
		$this->deleteJson('/items/secret', [1])->assertUnauthorized()->assertJsonPath('errors.0.extensions.code', 'UNAUTHENTICATED');

		// Authenticated user without a policy receives 403 FORBIDDEN on every endpoint.
		$this->actingAs(new RestTestUser(1, 10));
		$this->getJson('/items/secret')->assertForbidden()->assertJsonPath('errors.0.extensions.code', 'FORBIDDEN');
		$this->getJson('/items/secret/1')->assertForbidden()->assertJsonPath('errors.0.extensions.code', 'FORBIDDEN');
		$this->postJson('/items/secret', ['title' => 'New'])->assertForbidden()->assertJsonPath('errors.0.extensions.code', 'FORBIDDEN');
		$this->patchJson('/items/secret/1', ['title' => 'Edit'])->assertForbidden()->assertJsonPath('errors.0.extensions.code', 'FORBIDDEN');
		$this->patchJson('/items/secret', [['id' => 1, 'title' => 'Edit']])->assertForbidden()->assertJsonPath('errors.0.extensions.code', 'FORBIDDEN');
		$this->deleteJson('/items/secret/1')->assertForbidden()->assertJsonPath('errors.0.extensions.code', 'FORBIDDEN');
		$this->deleteJson('/items/secret', [1])->assertForbidden()->assertJsonPath('errors.0.extensions.code', 'FORBIDDEN');
	}

	public function testExistingChildCanBeEditedThroughItsParentWithoutAllowingADirectEdit(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)
				->withCollections(static function (Definitions $definitions): void {
					$definitions->collection('article')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->end()
						->hasMany('images', 'image')->innerKey('id')->outerKey('article_id')->nullable(true)->end();
					$definitions->collection('image')
						->policy(NestedArticleImagePolicy::class)
						->use(NormalizeImageCaption::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('article_id', 'int')->nullable(true)->end()
						->field('caption', 'string')->end();
				});
		});

		$this->fixtures()->seed([
			'article' => [['id' => 1, 'title' => 'Article']],
			'image' => [
				['id' => 1, 'article_id' => 1, 'caption' => 'Before'],
				['id' => 2, 'article_id' => 1, 'caption' => 'Omitted'],
			],
		]);
		$this->actingAs(new RestTestUser(7, 10));

		$this->patchJson('/items/image/1', ['caption' => 'Direct'])->assertForbidden();
		$this->patchJson('/items/article/1', [
			'images' => ['update' => [['id' => 1, 'caption' => 'Nested']]],
		])->assertOk();
		$this->assertSame('NESTED', $this->testApp()->pdo()->query('SELECT caption FROM image WHERE id = 1')->fetchColumn());

		$this->patchJson('/items/article/1', [
			'images' => [['id' => 1, 'caption' => 'Replacement payload']],
		])->assertOk();
		$this->assertSame('REPLACEMENT PAYLOAD', $this->testApp()->pdo()->query('SELECT caption FROM image WHERE id = 1')->fetchColumn());
		$this->assertNull($this->testApp()->pdo()->query('SELECT article_id FROM image WHERE id = 2')->fetchColumn());

		$this->patchJson('/items/article/1', ['images' => ['delete' => [1]]])->assertOk();
		$this->assertSame(0, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM image WHERE id = 1')->fetchColumn());
	}

	public function testRestResolvesCollectionPolicyWithContainerDependencies(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)
				->fake(RestPolicyGrant::class, new RestPolicyGrant(allowedUserId: 42))
				->withCollections(static function (Definitions $definitions): void {
					$definitions->collection('note')
						->policy(ContainerBackedRestPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->end();
				});
		});

		$this->actingAs(new RestTestUser(7, 10));
		$this->postJson('/items/note', ['title' => 'Denied'])->assertForbidden();

		$this->actingAs(new RestTestUser(42, 10));
		$this->postJson('/items/note', ['title' => 'Created'])
			->assertOk()->assertJsonPath('data.title', 'Created');
		$this->getJson('/items/note?fields=title')
			->assertOk()->assertJsonPath('data.0.title', 'Created');
	}

	public function testReadableWritableFieldsCoversAndPolicyScopesAcrossReadsFiltersAggregatesAndWrites(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('tag')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->end()
						->field('internal_code', 'string')->nullable(true)->end()
						->end();

					$registry->collection('post_tag')
						->policy(AllowAllPolicy::class)
						->use(ActiveMembershipBehavior::class)
						->primaryKey('post_id', 'tag_id')
						->field('post_id', 'int')->end()
						->field('tag_id', 'int')->end()
						->field('active', 'int')->default(1)->end()
						->end();

					$registry->collection('comment')
						->policy(RestCommentPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('post_id', 'int')->end()
						->field('body', 'string')->end()
						->field('secret_ip', 'string')->nullable(true)->end()
						->field('visible', 'int')->default(1)->end()
						->end();

					$registry->collection('post')
						->policy(RestPostPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('owner_id', 'int')->end()
						->field('title', 'string')->end()
						->field('secret_note', 'string')->nullable(true)->end()
						->field('views', 'int')->default(0)->end()
						->hasMany('comments', 'comment')->innerKey('id')->outerKey('post_id')->end()
						->relation('tags', M2MRelation::class)
							->collection('tag')
							->innerKey('id')
							->outerKey('id')
							->through('post_tag')
								->innerKey('post_id')
								->outerKey('tag_id')
								->end()
							->end()
						->end();

					$registry->collection('dropbox')
						->policy(WriteOnlyDropboxPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('message', 'string')->end()
						->end();
				});
		});

		$this->fixtures()->seed([
			'post' => [
				['id' => 1, 'owner_id' => 1, 'title' => 'Alpha', 'secret_note' => 'classified-alpha', 'views' => 10],
				['id' => 2, 'owner_id' => 1, 'title' => 'Beta', 'secret_note' => 'classified-beta', 'views' => 20],
				['id' => 3, 'owner_id' => 2, 'title' => 'Other User Post', 'secret_note' => 'other-secret', 'views' => 100],
			],
			'comment' => [
				['id' => 1, 'post_id' => 1, 'body' => 'Public reply', 'secret_ip' => '10.0.0.1', 'visible' => 1],
				['id' => 2, 'post_id' => 1, 'body' => 'Moderated reply', 'secret_ip' => '10.0.0.2', 'visible' => 0],
				['id' => 3, 'post_id' => 3, 'body' => 'Other reply', 'secret_ip' => '10.0.0.3', 'visible' => 1],
			],
			'tag' => [
				['id' => 1, 'name' => 'ActiveTag', 'internal_code' => 'A1'],
				['id' => 2, 'name' => 'InactiveLinkTag', 'internal_code' => 'I2'],
			],
			'post_tag' => [
				['post_id' => 1, 'tag_id' => 1, 'active' => 1],
				['post_id' => 1, 'tag_id' => 2, 'active' => 0],
			],
		]);

		// Write-only collection: guest create returns 204 without leaking data; direct get is 401.
		$this->postJson('/items/dropbox', ['message' => 'Hello'])->assertNoContent();
		$this->assertSame('Hello', $this->testApp()->pdo()->query('SELECT message FROM dropbox')->fetchColumn());
		$this->getJson('/items/dropbox/1')->assertUnauthorized();

		// Authenticate as user #1.
		$this->actingAs(new RestTestUser(1, 10));

		// Policy scope hides user #2's post; wildcard omits unreadable secret_note; meta respects policy scope.
		$list = $this->getJson('/items/post?meta=total_count,filter_count&filter[title][_eq]=Alpha')
			->assertOk()
			->assertJsonPath('meta.total_count', 2)
			->assertJsonPath('meta.filter_count', 1);
		$this->assertSame([['id' => 1, 'title' => 'Alpha', 'views' => 10]], $list->json('data'));

		// Scoped-out GET returns 404 (no cross-owner existence leak).
		$this->getJson('/items/post/3')->assertNotFound();

		// Explicit unreadable field is rejected on fields, filter, sort, groupBy, aggregate.
		$this->getJson('/items/post?fields=id,secret_note')->assertForbidden();
		$this->getJson('/items/post?filter[secret_note][_eq]=classified-alpha')->assertForbidden();
		$this->getJson('/items/post?sort=secret_note')->assertForbidden();
		$this->getJson('/items/post?groupBy=secret_note&aggregate[count]=id')->assertForbidden();
		$this->getJson('/items/post?aggregate[min]=secret_note')->assertForbidden();

		// Search never probes unreadable secret_note.
		$this->getJson('/items/post?search=classified-alpha')->assertOk()->assertExactJson(['data' => []]);
		$this->getJson('/items/post?search=Alpha')->assertOk()->assertJsonCount(1, 'data');

		// Aggregate respects policy.* row scope (sum of user #1's views = 30, excludes user #2's 100).
		$this->getJson('/items/post?aggregate[sum]=views')
			->assertOk()
			->assertJsonPath('data.0.sum.views', 30);

		// Relation covers() allows nested comments read & filter EXISTS, while direct comment access is 403.
		// Target policy readableFields (omits secret_ip) and row scope (visible=1) still apply!
		// M2M membership scope (active=1) hides tag #2 on both selection and filter EXISTS!
		$this->getJson('/items/comment')->assertForbidden();
		$nested = $this->getJson('/items/post/1?fields=id,title,comments.*,tags.name')
			->assertOk();
		$this->assertSame([['id' => 1, 'body' => 'Public reply']], $nested->json('data.comments'));
		$this->assertSame([['name' => 'ActiveTag']], $nested->json('data.tags'));

		// Unreadable child field in nested selection or filter is forbidden.
		$this->getJson('/items/post/1?fields=id,comments.secret_ip')->assertForbidden();
		$this->getJson('/items/post?filter[comments][secret_ip][_eq]=10.0.0.1')->assertForbidden();

		// M2M membership scope also applies inside relation EXISTS filter.
		$this->getJson('/items/post?filter[tags][name][_eq]=InactiveLinkTag')->assertOk()->assertExactJson(['data' => []]);
		$this->getJson('/items/post?filter[tags][name][_eq]=ActiveTag')->assertOk()->assertJsonCount(1, 'data');

		// Writable fields check rejects secret_note on POST and PATCH.
		$this->postJson('/items/post', ['owner_id' => 1, 'title' => 'Bad', 'secret_note' => 'nope'])->assertForbidden();
		$this->patchJson('/items/post/1', ['secret_note' => 'nope'])->assertForbidden();

		// Relation covers() allows nested comment create on post create/update (target before() veto still applies!).
		$this->postJson('/items/comment', ['post_id' => 1, 'body' => 'Direct'])->assertForbidden();
		$this->postJson('/items/post', [
			'owner_id' => 1,
			'title' => 'With vetoed comment',
			'comments' => [['body' => 'VETO']],
		])->assertForbidden();

		$created = $this->postJson('/items/post', [
			'owner_id' => 1,
			'title' => 'With covered comment',
			'comments' => [['body' => 'Allowed via parent']],
		])->assertOk();
		// Reload response omits unreadable secret_note and owner_id.
		$this->assertSame(['id', 'title', 'views'], array_keys($created->json('data')));

		// Scoped-out update/delete (single & batch) return 404 and leave user #2's row untouched.
		$this->patchJson('/items/post/3', ['title' => 'Hijack'])->assertNotFound();
		$this->patchJson('/items/post', [['id' => 1, 'title' => 'Ok'], ['id' => 3, 'title' => 'Hijack']])->assertNotFound();
		$this->assertSame('Alpha', $this->testApp()->pdo()->query('SELECT title FROM post WHERE id = 1')->fetchColumn());
		$this->assertSame('Other User Post', $this->testApp()->pdo()->query('SELECT title FROM post WHERE id = 3')->fetchColumn());

		$this->deleteJson('/items/post/3')->assertNotFound();
		$this->deleteJson('/items/post', [1, 3])->assertNotFound();
		$this->assertSame(3, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM post WHERE id IN (1, 2, 3)')->fetchColumn());
	}

	public function testAllSixBuiltInBehaviorsAndGenericPerformActionEndToEndThroughRest(): void
	{
		$clock = new RestFrozenClock('2026-05-01 10:00:00');
		$tenants = new RestUserTenantResolver();

		$this->bootApp(static function (TestApplicationBuilder $builder) use ($clock, $tenants): void {
			$builder->with(RestApiPreset::class)
				->fake(Clock::class, $clock)
				->fake(TenantResolverInterface::class, $tenants)
				->withConfig(static function (ConfigExtension $config): void {
					$rest = $config->get(RestApiConfig::class);
					$rest
						->addPermissionAction('trash.list', 'GET', '{collection}/trashed', SoftDeletePermission::ViewTrashed)
						->addPermissionAction('trash.restore', 'POST', '{collection}/{id}/restore', SoftDeletePermission::Restore)
						->addPermissionAction('trash.force', 'DELETE', '{collection}/{id}/force', SoftDeletePermission::ForceDelete)
						->addPermissionAction('article.publish', 'POST', '{collection}/{id}/publish', RestPublishingPermission::Publish);
				})
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('category')
						->policy(AllowAllPolicy::class)
						->use(TenantScoped::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->end()
						->end();

					$registry->collection('article')
						->policy(RestArticlePolicy::class)
						->use(TenantScoped::class)
						->use(SoftDeletes::class)
						->use(Timestamps::class)
						->use(Blameable::class)
						->use(Slug::class, ['from' => ['title'], 'uniqueBy' => 'tenant_id'])
						->use(Auditable::class, ['failSilently' => false])
						->use(RestPublishingBehavior::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('category_id', 'int')->nullable(true)->end()
						->field('title', 'string')->validation('required')->end()
						->field('published', 'bool')->default(false)->end()
						->belongsTo('category', 'category')->innerKey('category_id')->outerKey('id')->nullable(true)->end()
						->end();
				});
		});

		// Seed two tenants' categories directly.
		$this->fixtures()->seed([
			'category' => [
				['id' => 1, 'tenant_id' => 10, 'name' => 'Tenant 10 Cat'],
				['id' => 2, 'tenant_id' => 20, 'name' => 'Tenant 20 Cat'],
			],
		]);

		// Missing tenant (guest with no tenant) is denied.
		$this->getJson('/items/article')->assertUnauthorized();

		// Authenticate as user #7 in tenant #10 (moderator, not admin).
		$tenant10User = new RestTestUser(7, 10, canModerate: true, isAdmin: false);
		$this->actingAs($tenant10User);

		// TenantScoped rejects spoofed tenant_id and cross-tenant belongsTo FK.
		$this->postJson('/items/article', ['title' => 'Spoof', 'tenant_id' => 20])->assertForbidden();
		$this->postJson('/items/article', ['title' => 'Cross Tenant', 'category_id' => 2])->assertForbidden();

		// Behavior guards reject direct writes to slug and deleted_at.
		$this->postJson('/items/article', ['title' => 'Manual Slug', 'slug' => 'manual'])->assertForbidden();
		$this->postJson('/items/article', ['title' => 'Pre-deleted', 'deleted_at' => '2026-05-01 00:00:00'])->assertForbidden();

		// Valid batch create stamps tenant_id, created_at/updated_at, created_by/updated_by, unique slugs, and strict audit logs.
		$batch = $this->postJson('/items/article', [
			['title' => 'Hello World', 'category_id' => 1],
			['title' => 'Hello World', 'category_id' => 1],
		])->assertOk();
		$items = $batch->json('data');
		$this->assertCount(2, $items);
		$this->assertSame('hello-world', $items[0]['slug']);
		$this->assertSame('hello-world-2', $items[1]['slug']);
		$this->assertSame(10, $items[0]['tenant_id']);
		$this->assertSame(7, $items[0]['created_by']);
		$this->assertSame(7, $items[0]['updated_by']);
		$this->assertStringStartsWith('2026-05-01', $items[0]['created_at']);

		// Timestamps/Blameable reject mutating creation fields; normal update refreshes updated_at, updated_by, and slug.
		$clock->set('2026-05-02 12:00:00');
		$this->patchJson('/items/article/1', ['created_at' => '2020-01-01 00:00:00'])->assertForbidden();
		$this->patchJson('/items/article/1', ['created_by' => 99])->assertForbidden();

		$updated = $this->patchJson('/items/article/1', ['title' => 'Renamed Post'])->assertOk();
		$this->assertSame('renamed-post', $updated->json('data.slug'));
		$this->assertStringStartsWith('2026-05-02', $updated->json('data.updated_at'));

		// Generic PerformAction with custom behavior permission (PublishingPermission::Publish).
		// Caller-supplied payload is ignored; behavior supplies published = true.
		$published = $this->postJson('/items/article/1/publish', ['title' => 'IGNORED_OVERRIDE'])->assertOk();
		$this->assertSame('Renamed Post', $published->json('data.title'));
		$this->assertTrue($published->json('data.published'));

		// Unclaimed permission on another collection (category doesn't register Publishing) is denied.
		$this->postJson('/items/category/1/publish')->assertForbidden();

		// Tenant #20 user sees zero articles from tenant #10 (list, get, aggregate, patch, delete).
		$this->actingAs(new RestTestUser(8, 20, canModerate: true, isAdmin: true));
		$this->getJson('/items/article')->assertOk()->assertExactJson(['data' => []]);
		$this->getJson('/items/article/1')->assertNotFound();
		$this->getJson('/items/article?aggregate[count]=id')->assertOk()->assertJsonPath('data.0.count.id', 0);
		$this->patchJson('/items/article/1', ['title' => 'Cross tenant edit'])->assertNotFound();
		$this->deleteJson('/items/article/1')->assertNotFound();
		// Same slug in tenant #20 does not collide thanks to uniqueBy => tenant_id.
		$t20 = $this->postJson('/items/article', ['title' => 'Renamed Post', 'category_id' => 2])->assertOk();
		$this->assertSame('renamed-post', $t20->json('data.slug'));

		// Switch back to tenant #10 moderator: DELETE soft-deletes article #1.
		$this->actingAs($tenant10User);
		$clock->set('2026-05-03 08:00:00');
		$this->deleteJson('/items/article/1')->assertNoContent();

		// Soft-deleted row is excluded from normal GET, list, aggregate, PATCH, DELETE.
		$this->getJson('/items/article/1')->assertNotFound();
		$this->getJson('/items/article')->assertOk()->assertJsonCount(1, 'data');
		$this->patchJson('/items/article/1', ['title' => 'Ghost'])->assertNotFound();
		$this->deleteJson('/items/article/1')->assertNotFound();

		// Opt-in PerformAction: ViewTrashed lists trashed rows in tenant #10 only (with Directus filters).
		$trashed = $this->getJson('/items/article/trashed?fields=id,title,slug')->assertOk();
		$this->assertSame([['id' => 1, 'title' => 'Renamed Post', 'slug' => 'renamed-post']], $trashed->json('data'));

		// Moderator lacks ForceDelete -> 403.
		$this->deleteJson('/items/article/1/force')->assertForbidden();

		// Moderator has Restore -> clears deleted_at and returns restored live row (while ignoring caller payload).
		$clock->set('2026-05-04 09:00:00');
		$restored = $this->postJson('/items/article/1/restore', ['title' => 'IGNORED'])->assertOk();
		$this->assertSame('Renamed Post', $restored->json('data.title'));
		$this->assertNull($restored->json('data.deleted_at'));
		$this->getJson('/items/article/1')->assertOk()->assertJsonPath('data.title', 'Renamed Post');

		// Soft-delete again, then admin force-deletes permanently.
		$this->deleteJson('/items/article/1')->assertNoContent();
		$this->actingAs(new RestTestUser(9, 10, canModerate: true, isAdmin: true));
		$this->deleteJson('/items/article/1/force')->assertNoContent();
		$this->assertFalse($this->testApp()->pdo()->query('SELECT id FROM article WHERE id = 1')->fetch());

		// Strict audit_logs recorded all applied operations including Publish, delete, Restore, ForceDelete.
		$actions = $this->testApp()->pdo()
			->query('SELECT action FROM audit_logs WHERE collection = "article" ORDER BY id')
			->fetchAll(PDO::FETCH_COLUMN);
		$this->assertContains('insert', $actions);
		$this->assertContains('update', $actions);
		$this->assertContains('Publish', $actions);
		$this->assertContains('delete', $actions);
		$this->assertContains('Restore', $actions);
		$this->assertContains('ForceDelete', $actions);
	}

	public function testExecutedWriteValidatorRollsBackStrictAuditAndRevisionOnFailure(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class, [
				'addons' => [
					RevisionAddon::class => ['table' => 'revisions', 'collections' => ['item']],
				],
			])
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('item')
						->policy(AllowAllPolicy::class)
						->use(Auditable::class, ['failSilently' => false])
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->validation('in:1')->end()
						->field('title', 'string')->validation('required')->end()
						->end();
				});
		});

		$this->testApp()->pdo()->exec(
			'CREATE TABLE revisions (id INTEGER PRIMARY KEY AUTOINCREMENT, collection TEXT, item_id TEXT, action TEXT, data TEXT, delta TEXT, parent INTEGER NULL, created_at TEXT)'
		);

		// First insert gets id=1 (passes id validation in:1) -> commits, creates audit + revision.
		$this->postJson('/items/item', ['title' => 'First'])->assertOk()->assertJsonPath('data.id', 1);
		$this->assertSame(1, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM item')->fetchColumn());
		$this->assertSame(1, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn());
		$this->assertSame(1, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM revisions')->fetchColumn());

		// Second insert gets generated id=2 (fails ExecutedWriteValidator in:1 in beforeCommit) -> full rollback!
		$this->postJson('/items/item', ['title' => 'Second'])
			->assertBadRequest()
			->assertJsonPath('errors.0.extensions.code', 'VALIDATION_ERROR')
			->assertJsonPath('errors.0.extensions.field', 'id');

		$this->assertSame(1, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM item')->fetchColumn());
		$this->assertSame(1, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn());
		$this->assertSame(1, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM revisions')->fetchColumn());
	}

	public function testAddPermissionActionRejectsRawCrudAction(): void
	{
		$config = new RestApiConfig();

		$this->expectException(InvalidArgumentException::class);
		$config->addPermissionAction('bad', 'POST', '{collection}/{id}/update', Action::Update);
	}

	public function testBestEffortAuditableLeavesCommittedWriteIntactWhenAuditTableFails(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('note')
						->policy(AllowAllPolicy::class)
						->use(Auditable::class, ['failSilently' => true])
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->validation('required')->end()
						->end();
				});
		});

		// Normal best-effort audit writes after commit.
		$this->postJson('/items/note', ['title' => 'Audited'])->assertOk();
		$this->assertSame(1, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn());

		// Drop audit_logs so best-effort logging fails: the REST write must still commit!
		$this->testApp()->pdo()->exec('DROP TABLE audit_logs');
		$this->postJson('/items/note', ['title' => 'Still committed'])->assertOk();
		$this->assertSame(2, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM note')->fetchColumn());
	}

	public function testRestoreOnlyModeratorSucceedsWithNoContentWithoutGetPermission(): void
	{
		$clock = new RestFrozenClock('2026-05-01 10:00:00');
		$this->bootApp(static function (TestApplicationBuilder $builder) use ($clock): void {
			$builder->with(RestApiPreset::class)
				->fake(Clock::class, $clock)
				->withConfig(static function (ConfigExtension $config): void {
					$config->get(RestApiConfig::class)
						->addPermissionAction('trash.restore', 'POST', '{collection}/{id}/restore', SoftDeletePermission::Restore);
				})
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('doc')
						->policy(RestoreOnlyDocPolicy::class)
						->use(SoftDeletes::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->end()
						->end();
				});
		});

		$this->fixtures()->seed([
			'doc' => [
				['id' => 1, 'title' => 'Deleted doc', 'deleted_at' => new DateTimeImmutable('2026-05-01 08:00:00')],
			],
		]);

		$this->actingAs(new RestTestUser(1, 1, canModerate: true));
		$this->getJson('/items/doc/1')->assertForbidden();
		$this->patchJson('/items/doc/1', ['title' => 'Nope'])->assertForbidden();

		// Restore succeeds with 204 (does not leak unreadable live row) and clears deleted_at.
		$this->postJson('/items/doc/1/restore')->assertNoContent();
		$this->assertNull($this->testApp()->pdo()->query('SELECT deleted_at FROM doc WHERE id = 1')->fetchColumn());
	}

	public function testAfterFlushCommitTestBehaviorReceivesRegistrationsAndRunsEvenWhenReloadDenied(): void
	{
		$recorder = new FlushCommitRecorderBehavior();
		$this->bootApp(static function (TestApplicationBuilder $builder) use ($recorder): void {
			$builder->with(RestApiPreset::class)
				->fake(FlushCommitRecorderBehavior::class, $recorder)
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('parent_item')
						->policy(WriteOnlyParentPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->end()
						->hasMany('children', 'child_item')->innerKey('id')->outerKey('parent_id')->end()
						->end();

					// Only child_item registers the behavior (untracked root + tracked child).
					$registry->collection('child_item')
						->policy(AllowAllPolicy::class)
						->use(FlushCommitRecorderBehavior::class, ['tag' => 'child'])
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('parent_id', 'int')->nullable(true)->end()
						->field('label', 'string')->validation('required|min:3')->end()
						->end();
				});
		});

		// Rolled-back write must NOT invoke afterFlushCommit.
		$this->postJson('/items/parent_item', [
			'name' => 'Rollback',
			'children' => [['label' => 'x']],
		])->assertStatus(400);
		$this->assertSame([], $recorder->calls);

		// Committed write invokes afterFlushCommit once with child registrations, even though root reload is denied (204).
		$this->postJson('/items/parent_item', [
			'name' => 'Saved',
			'children' => [['label' => 'valid-1'], ['label' => 'valid-2']],
		])->assertNoContent();

		$this->assertCount(1, $recorder->calls);
		$this->assertSame(['child_item' => ['tag' => 'child']], $recorder->calls[0]['registrations']);
		$this->assertSame(3, $recorder->calls[0]['writes']);
	}

	public function testUnderscoreRelationAliasInDeepQueryIsAuthorized(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('folder')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->end()
						->hasMany('items', 'folder_item')->innerKey('id')->outerKey('folder_id')->end()
						->end();

					$registry->collection('folder_item')
						->policy(NoSecretItemPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('folder_id', 'int')->end()
						->field('title', 'string')->end()
						->field('secret', 'string')->end()
						->end();
				});
		});

		$this->fixtures()->seed([
			'folder' => [['id' => 1, 'name' => 'Inbox']],
			'folder_item' => [['id' => 1, 'folder_id' => 1, 'title' => 'Public', 'secret' => 'top-secret']],
		]);

		// Filtering on unreadable field via underscore-prefixed alias must be rejected (403).
		$this->actingAs(new RestTestUser(1, 1));
		$this->getJson('/items/folder?fields=id,_items.id&alias[_items]=items&deep[_items][_filter][secret][_eq]=top-secret')
			->assertForbidden();

		// Filtering on readable field via underscore-prefixed alias succeeds.
		$this->getJson('/items/folder?fields=id,_items.id,_items.title&alias[_items]=items&deep[_items][_filter][title][_eq]=Public')
			->assertOk();
	}

	public function testPerformAppliesNestedChildScopesAndExecutorPreservesPermission(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)
				->fake(TenantResolverInterface::class, new RestUserTenantResolver())
				->withConfig(static function (ConfigExtension $config): void {
					$config->get(RestApiConfig::class)
						->addPermissionAction(
							'folder.sync_nested',
							'POST',
							'{collection}/{id}/sync-nested',
							NestedSyncPermission::Sync,
							['permission' => RestPublishingPermission::Publish], // explicit permission arg must win
						);
				})
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('folder')
						->policy(AllowAllPolicy::class)
						->use(TenantScoped::class)
						->use(NestedSyncBehavior::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->end()
						->hasMany('items', 'folder_item')->innerKey('id')->outerKey('folder_id')->end()
						->end();

					$registry->collection('folder_item')
						->policy(AllowAllPolicy::class)
						->use(TenantScoped::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('folder_id', 'int')->end()
						->field('title', 'string')->end()
						->end();
				});
		});

		$this->fixtures()->seed([
			'folder' => [['id' => 1, 'tenant_id' => 1, 'name' => 'T1 Folder']],
			'folder_item' => [
				['id' => 10, 'tenant_id' => 2, 'folder_id' => 1, 'title' => 'Other Tenant Item'],
			],
		]);

		// Tenant 1's perform() writes a nested update targeting item 10 (tenant 2): child scope must hide item 10 -> 404.
		$this->actingAs(new RestTestUser(1, 1));
		$this->postJson('/items/folder/1/sync-nested')->assertStatus(404);
		$this->assertSame('Other Tenant Item', $this->testApp()->pdo()->query('SELECT title FROM folder_item WHERE id = 10')->fetchColumn());

		// Programmatic RestApiExecutor preserves route-configured permission (and explicit permission won over $options).
		$executor = $this->testApp()->container()->get(RestApiExecutor::class);
		$this->testApp()->pdo()->exec('UPDATE folder_item SET tenant_id = 1 WHERE id = 10');
		$result = $executor->execute('folder.sync_nested', ['collection' => 'folder', 'id' => '1'], [], ['user' => new RestTestUser(1, 1)]);
		$this->assertSame('Synced', $this->testApp()->pdo()->query('SELECT title FROM folder_item WHERE id = 10')->fetchColumn());
		$this->assertIsArray($result);

		// Direct ListAction rejects unclaimed custom permission.
		$listAction = $this->testApp()->container()->get(ListAction::class);
		$this->expectException(AccessDeniedException::class);
		$listAction(['collection' => 'folder'], [], ['user' => new RestTestUser(1, 1), 'permission' => RestPublishingPermission::Publish]);
	}

	public function testBatchHandleRunsPerItemAndWriteOnlyBatchReturnsNoContent(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('ticket')
						->policy(WriteOnlyTicketPolicy::class)
						->use(DefaultTagBehavior::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->end()
						->field('tag', 'string')->end()
						->end();
				});
		});

		// Two-item batch create must run DefaultTagBehavior::handle() on BOTH items and return 204 (write-only).
		$this->postJson('/items/ticket', [
			['title' => 'First'],
			['title' => 'Second'],
		])->assertNoContent();

		$rows = $this->testApp()->pdo()->query('SELECT title, tag FROM ticket ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$this->assertSame([
			['title' => 'First', 'tag' => 'auto:First'],
			['title' => 'Second', 'tag' => 'auto:Second'],
		], $rows);
	}

	public function testNestedPolicySeesTypedValuesAndEnforcesWritableFkOnReparentAndUnlink(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('owner')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->end()
						->hasMany('tasks', 'task')->innerKey('id')->outerKey('owner_id')->nullable(true)->end()
						->end();

					$registry->collection('task')
						->policy(TypedAndLockedOwnerTaskPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('owner_id', 'int')->nullable(true)->end()
						->field('title', 'string')->end()
						->field('priority', 'int')->end()
						->end();
				});
		});

		$this->fixtures()->seed([
			'owner' => [
				['id' => 1, 'name' => 'Alice'],
				['id' => 2, 'name' => 'Bob'],
			],
			'task' => [
				['id' => 10, 'owner_id' => 1, 'title' => 'A1', 'priority' => 1],
				['id' => 20, 'owner_id' => 2, 'title' => 'B1', 'priority' => 1],
			],
		]);

		// Nested policy requires strict PHP int priority (wire '5' is normalized to int 5 before authorize).
		$this->actingAs(new RestTestUser(1, 1));
		$this->patchJson('/items/owner/1', [
			'tasks' => [
				'update' => [['id' => 10, 'title' => 'Updated', 'priority' => '5']],
			],
		])->assertOk();
		$this->assertSame(5, (int) $this->testApp()->pdo()->query('SELECT priority FROM task WHERE id = 10')->fetchColumn());

		// Reparenting task 20 from Bob to Alice (implicit list) changes owner_id, which is NOT in writableFields -> 403.
		$this->patchJson('/items/owner/1', [
			'tasks' => [10, ['id' => 20, 'title' => 'Stolen']],
		])->assertForbidden();

		// Nullable unlink of task 10 clears owner_id, which is NOT in writableFields -> 403.
		$this->patchJson('/items/owner/1', [
			'tasks' => [
				'delete' => [10],
			],
		])->assertForbidden();
	}

	public function testValidationHonorsGeneratedFieldsCanonicalScalarsAndStaleIfMatchSkipsUploads(): void
	{
		$storageDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-policy-storage-' . bin2hex(random_bytes(8));
		$this->tempDirs[] = $storageDir;

		$this->bootApp(static function (TestApplicationBuilder $builder) use ($storageDir): void {
			$builder->with(RestApiPreset::class)
				->withExtension(StorageExtension::class, [
					'disks' => ['local' => ['driver' => 'local', 'root' => $storageDir]],
				])
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('doc')
						->policy(AllowAllPolicy::class)
						->use(FileUpload::class, ['field' => 'cover'])
						->primaryKey('id')
						->field('id', 'string')->generator(UuidGenerator::class)->validation('required')->end()
						->field('title', 'string')->validation('required')->end()
						->field('cover', 'string')->nullable(true)->end()
						->end();
				});
		});

		// Required PHP-generated UUID field passes pre-SQL validation and persists.
		$created = $this->postJson('/items/doc', ['title' => 'Valid'])->assertOk()->json('data');
		$this->assertNotEmpty($created['id']);

		// Required string field receiving boolean false (mapper converts false -> '') must fail 400 VALIDATION_ERROR.
		$this->postJson('/items/doc', ['title' => false])->assertStatus(400);

		// Stale If-Match on multipart update must return 412 and write 0 files to storage.
		$file = new UploadedFile((new StreamFactory())->createStream('stale upload'), 12, UPLOAD_ERR_OK, 'cover.txt', 'text/plain');
		$executor = $this->testApp()->container()->get(RestApiExecutor::class);

		try {
			$executor->execute('directus.update', ['collection' => 'doc', 'id' => (string) $created['id']], [
				'headers' => ['If-Match' => '"stale-etag"'],
				'body' => ['title' => 'Changed'],
				'files' => ['cover' => $file],
			]);
			$this->fail('Expected 412 precondition failure.');
		} catch (RestApiError $error) {
			$this->assertSame(412, $error->getHttpStatus());
		}

		$this->assertSame([], $this->testApp()->service(StorageManager::class)->listContents());
	}

	public function testRegistryBehaviorScopesTransformsAndAfterFlushCommitThroughRest(): void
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
					if (! $collection->hasField('env')) {
						$collection->field('env', 'string')->nullable(true);
					}
				}
			}

			public function scope(CollectionInterface $collection, mixed $user, ScopeContext $scope, array $options): ?Scope
			{
				return $collection->hasField('env')
					? new Scope('env_filter', static fn (FieldSourceInterface $row) => x()->eq($row->field('env'), $options['env']))
					: null;
			}

			public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
			{
				$effect = $draft->get($id);
				if ($effect->operation === RowEffectOperation::Insert) {
					$draft->replace($id, $effect->withValue('env', $options['env']));
				}
			}

			public function afterFlushCommit(FlushResult $result, OperationContext $context, array $options): void
			{
				$this->committed[] = $context->collection->getName() . ':' . $options['env'];
			}
		};

		$this->bootApp(static function (TestApplicationBuilder $builder) use ($registryBehavior): void {
			$builder->with(RestApiPreset::class)
				->fake($registryBehavior::class, $registryBehavior)
				->withCollections(static function (Definitions $registry) use ($registryBehavior): void {
					$registry->use($registryBehavior::class, ['env' => 'prod']);
					$registry->collection('article')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->validation('required')->end();
				});
		});

		$this->fixtures()->seed([
			'article' => [
				['id' => 1, 'title' => 'Prod Article', 'env' => 'prod'],
				['id' => 2, 'title' => 'Draft Article', 'env' => 'dev'],
			],
		]);

		$this->getJson('/items/article')
			->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.title', 'Prod Article');

		$this->postJson('/items/article', ['title' => 'Created Article'])
			->assertOk()
			->assertJsonPath('data.env', 'prod');

		$this->assertSame(['article:prod'], $committed);
	}

	public function testListWithMetaAndMutationsRunBehaviorLifecycleOnceWithoutDoubleHooks(): void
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

		$this->bootApp(static function (TestApplicationBuilder $builder) use ($counter): void {
			$builder->with(RestApiPreset::class)
				->fake($counter::class, $counter)
				->withCollections(static function (Definitions $registry) use ($counter): void {
					$registry->collection('article')
						->policy(AllowAllPolicy::class)
						->use($counter::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->end();
				});
		});

		$this->fixtures()->seed([
			'article' => [
				['id' => 1, 'title' => 'First'],
				['id' => 2, 'title' => 'Second'],
				['id' => 3, 'title' => 'Hidden'],
			],
		]);

		$this->getJson('/items/article?meta=total_count,filter_count&filter[title][_eq]=First')
			->assertOk()
			->assertJsonPath('meta.total_count', 2)
			->assertJsonPath('meta.filter_count', 1);
		$this->assertSame(['list'], $hooks);

		$hooks = [];
		$this->patchJson('/items/article/1', ['title' => 'Updated'])
			->assertOk()
			->assertJsonPath('data.title', 'Updated');
		$this->assertSame(['update', 'get'], $hooks);

		$hooks = [];
		$this->deleteJson('/items/article/1')
			->assertNoContent();
		$this->assertSame(['delete'], $hooks);
	}

	private function removeDirectory(string $directory): void
	{
		if (! is_dir($directory)) {
			return;
		}
		foreach (scandir($directory) ?: [] as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$path = $directory . DIRECTORY_SEPARATOR . $entry;
			if (is_dir($path) && ! is_link($path)) {
				$this->removeDirectory($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($directory);
	}
}

final class RestTestUser extends StandardUser
{
	public function __construct(
		public readonly int $numericId,
		public readonly int $tenantId,
		public readonly bool $canModerate = false,
		public readonly bool $isAdmin = false,
	) {
		parent::__construct((string) $numericId);
	}

	public function getId(): int
	{
		return $this->numericId;
	}
}

final class RestUserTenantResolver implements TenantResolverInterface
{
	public function resolve(mixed $user): int|string|null
	{
		return $user instanceof RestTestUser ? $user->tenantId : null;
	}
}

final class RestFrozenClock extends Clock
{
	private DateTimeImmutable $now;

	public function __construct(string $datetime)
	{
		$this->now = new DateTimeImmutable($datetime);
	}

	public function set(string $datetime): void
	{
		$this->now = new DateTimeImmutable($datetime);
	}

	public function now(): DateTimeImmutable
	{
		return $this->now;
	}
}

final class RestPostPolicy extends AbstractPolicy
{
	public function list(OperationContext $context): bool
	{
		return $context->user instanceof RestTestUser;
	}

	public function get(OperationContext $context): bool
	{
		return $context->user instanceof RestTestUser;
	}

	public function create(OperationContext $context): bool
	{
		return $context->user instanceof RestTestUser;
	}

	public function update(OperationContext $context): bool
	{
		return $context->user instanceof RestTestUser;
	}

	public function delete(OperationContext $context): bool
	{
		return $context->user instanceof RestTestUser;
	}

	public function readableFields(OperationContext $context): array
	{
		return ['id', 'title', 'views', 'comments', 'tags'];
	}

	public function writableFields(OperationContext $context): array
	{
		return ['owner_id', 'title', 'views', 'comments', 'tags'];
	}

	public function covers(OperationContext $context): array
	{
		return ['comments'];
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		$ownerId = $user instanceof RestTestUser ? $user->numericId : -1;

		return new Scope('owner', static fn (FieldSourceInterface $row) => x()->eq($row->field('owner_id'), $ownerId));
	}
}

final class RestCommentPolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		if ($context->operation === Action::Create && ($context->data['body'] ?? null) === 'VETO') {
			return false;
		}

		return null;
	}

	public function readableFields(OperationContext $context): array
	{
		return ['id', 'body'];
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('visible', static fn (FieldSourceInterface $row) => x()->eq($row->field('visible'), 1));
	}
}

final class ActiveMembershipBehavior extends Behavior
{
	public function scope(mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		return new Scope('active_link', static fn (FieldSourceInterface $row) => x()->eq($row->field('active'), 1));
	}
}

final class WriteOnlyDropboxPolicy extends AbstractPolicy
{
	public function create(OperationContext $context): bool
	{
		return true;
	}
}

enum RestPublishingPermission
{
	case Publish;
}

final class RestPublishingBehavior extends Behavior
{
	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		return $permission === RestPublishingPermission::Publish ? Action::Update : null;
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if ($context->permission === RestPublishingPermission::Publish) {
			$context->data = ['published' => true];
		}

		return $next();
	}
}

final class RestArticlePolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		if (! $context->user instanceof RestTestUser) {
			return false;
		}

		return match ($context->permission) {
			SoftDeletePermission::ViewTrashed,
			SoftDeletePermission::Restore => $context->user->canModerate,
			SoftDeletePermission::ForceDelete => $context->user->isAdmin,
			RestPublishingPermission::Publish => $context->user->canModerate,
			default => null,
		};
	}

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

	public function update(OperationContext $context): bool
	{
		return true;
	}

	public function delete(OperationContext $context): bool
	{
		return true;
	}
}

final class RestoreOnlyDocPolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		return match ($context->permission) {
			SoftDeletePermission::Restore => $context->user instanceof RestTestUser && $context->user->canModerate,
			default => null,
		};
	}
}

final class FlushCommitRecorderBehavior extends Behavior
{
	/** @var list<array{registrations: array<string, array<string, mixed>>, writes: int}> */
	public array $calls = [];

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
		$this->calls[] = [
			'registrations' => $registrations,
			'writes' => count($result->getExecutedWrites()),
		];
	}
}

final class WriteOnlyParentPolicy extends AbstractPolicy
{
	public function create(OperationContext $context): bool
	{
		return true;
	}
}

final class NoSecretItemPolicy extends AbstractPolicy
{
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
		return ['id', 'folder_id', 'title'];
	}
}

enum NestedSyncPermission
{
	case Sync;
}

final class NestedSyncBehavior extends Behavior
{
	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		return $permission === NestedSyncPermission::Sync ? Action::Update : null;
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if ($context->permission === NestedSyncPermission::Sync) {
			$context->data = ['name' => 'Synced Folder'];
		}

		return $next();
	}

	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
		if ($context->permission !== NestedSyncPermission::Sync) {
			return;
		}
		$itemCol = $context->collection->getRegistry()->getCollection('folder_item');
		if ($itemCol === null) {
			return;
		}
		$session->update(['id' => 10, 'title' => 'Synced'], $itemCol);
	}
}

final class WriteOnlyTicketPolicy extends AbstractPolicy
{
	public function create(OperationContext $context): bool
	{
		return true;
	}
}

final class DefaultTagBehavior extends Behavior
{
	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if ($context->operation === Action::Create && ! isset($context->data['tag'])) {
			$context->data['tag'] = 'auto:' . ($context->data['title'] ?? '');
		}

		return $next();
	}
}

final class TypedAndLockedOwnerTaskPolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function update(OperationContext $context): bool
	{
		if (array_key_exists('priority', $context->data) && ! is_int($context->data['priority'])) {
			return false;
		}

		return true;
	}

	public function writableFields(OperationContext $context): array
	{
		return ['title', 'priority'];
	}
}

final class NormalizeImageCaption extends Behavior
{
	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if (isset($context->data['caption'])) {
			$context->data['caption'] = strtoupper($context->data['caption']);
		}

		return $next();
	}
}

final class NestedArticleImagePolicy extends AbstractPolicy
{
	public function delete(OperationContext $context): bool
	{
		return $this->update($context);
	}

	public function update(OperationContext $context): bool
	{
		return $context->parent?->collection->getName() === 'article' && $context->relation === 'images';
	}
}

final readonly class RestPolicyGrant
{
	public function __construct(public int $allowedUserId)
	{
	}
}

final class ContainerBackedRestPolicy extends AbstractPolicy
{
	public function __construct(private readonly RestPolicyGrant $grant)
	{
	}

	public function before(OperationContext $context): ?bool
	{
		return $context->user instanceof RestTestUser && $context->user->numericId === $this->grant->allowedUserId;
	}
}
