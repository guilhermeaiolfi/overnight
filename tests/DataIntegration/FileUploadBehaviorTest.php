<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use DateTimeImmutable;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ON\Application;
use ON\Auth\User\StandardUser;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\DataIntegration\Behavior\FileUpload;
use ON\DataIntegration\Behavior\Upload\AbstractUploadStrategy;
use ON\DataIntegration\Behavior\Upload\UploadFieldOptions;
use ON\DataIntegration\DataExtension;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\Storage\StagedUpload;
use ON\Storage\StorageEntry;
use ON\Storage\StorageExtension;
use ON\Storage\StorageManager;
use ON\Storage\UploadedFileStager;
use ON\Testing\TestApplication;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use ON\Validation\ValidationFailedException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Throwable;
use WeakMap;

#[RequiresPhpExtension('pdo_sqlite')]
final class FileUploadBehaviorTest extends TestCase
{
	private const ONE_BY_ONE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

	/** @var list<string> */
	private array $tempDirs = [];

	private TestClock $clock;

	protected function setUp(): void
	{
		parent::setUp();
		$this->clock = new TestClock('2026-06-15 09:30:00');
	}

	protected function tearDown(): void
	{
		parent::tearDown();

		foreach ($this->tempDirs as $dir) {
			$this->removeDirectory($dir);
		}
		$this->tempDirs = [];
	}

	public function testMode1DirectKeyLifecycleReplaceClearDeleteAndOptions(): void
	{
		$primaryDir = $this->makeTempDir('mode1-primary');
		$app = $this->bootWithStorage(
			disks: ['local' => ['driver' => 'local', 'root' => $primaryDir]],
			definitions: static function (Definitions $definitions, Application $app): void {
				$definitions->collection('doc')
					->policy(AllowAllPolicy::class)
					->use(FileUpload::class, [
						'directory' => 'docs/{Y}/{m}',
						'fields' => [
							'file' => [],
							'keep_old' => [
								'directory' => 'kept/{d}',
								'preserveExtension' => false,
								'deleteReplaced' => false,
								'deleteRemoved' => false,
							],
						],
					])
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('title', 'string')->validation('required')->end()
					->field('file', 'string')->nullable(true)->maxLength(255)->end();
			},
		);

		$collection = $app->registry()->getCollection('doc');
		$file = $collection->getField('file');
		$this->assertSame(255, $file->getMaxLength());
		$this->assertTrue($file->getMetadata('upload'));
		$keepOld = $collection->getField('keep_old');
		$this->assertSame('string', $keepOld->getType());
		$this->assertTrue($keepOld->isNullable());
		$this->assertTrue($keepOld->getMetadata('upload'));

		$storage = $app->service(StorageManager::class);

		$result = $this->createRow($app, 'doc', [
			'title' => 'First',
			'file' => $this->uploadedFile('report.txt', 'v1-content'),
			'keep_old' => $this->uploadedFile('archive.bin', 'keep-v1'),
		]);
		$id = $this->createdId($result, 'doc');
		$created = $this->getRow($app, 'doc', $id);
		$this->assertNotNull($created);

		$key1 = $created['file'];
		$keep1 = $created['keep_old'];
		$this->assertStringStartsWith('docs/2026/06/', $key1);
		$this->assertStringEndsWith('.txt', $key1);
		$this->assertStringStartsWith('kept/15/', $keep1);
		$this->assertStringNotContainsString('.bin', $keep1);
		$this->assertSame('v1-content', $storage->get($key1));
		$this->assertSame('keep-v1', $storage->get($keep1));

		// Replace both files: file deletes old post-commit; keep_old preserves old
		$this->updateRow($app, 'doc', $id, [
			'file' => $this->uploadedFile('report.txt', 'v2-content'),
			'keep_old' => $this->uploadedFile('archive.bin', 'keep-v2'),
		]);
		$updated = $this->getRow($app, 'doc', $id);
		$this->assertNotNull($updated);

		$key2 = $updated['file'];
		$keep2 = $updated['keep_old'];
		$this->assertNotSame($key1, $key2);
		$this->assertFalse($storage->exists($key1));
		$this->assertSame('v2-content', $storage->get($key2));
		$this->assertTrue($storage->exists($keep1));
		$this->assertSame('keep-v2', $storage->get($keep2));

		// Clear 'file' with null deletes key2 post-commit
		$this->updateRow($app, 'doc', $id, ['file' => null]);
		$cleared = $this->getRow($app, 'doc', $id);
		$this->assertNotNull($cleared);
		$this->assertNull($cleared['file']);
		$this->assertFalse($storage->exists($key2));

		// Set new file, then hard delete record -> 'file' removed, 'keep_old' preserved
		$this->updateRow($app, 'doc', $id, [
			'file' => $this->uploadedFile('final.txt', 'v3-content'),
		]);
		$updated2 = $this->getRow($app, 'doc', $id);
		$this->assertNotNull($updated2);
		$key3 = $updated2['file'];
		$this->assertTrue($storage->exists($key3));

		$this->deleteRow($app, 'doc', $id);
		$this->assertNull($this->getRow($app, 'doc', $id));
		$this->assertFalse($storage->exists($key3));
		$this->assertTrue($storage->exists($keep2));
	}

	public function testMode2MetadataColumnsChecksumDimensionsTitleAndMultiDiskDelete(): void
	{
		$diskADir = $this->makeTempDir('mode2-a');
		$diskBDir = $this->makeTempDir('mode2-b');

		$app = $this->bootWithStorage(
			disks: [
				'alpha' => ['driver' => 'local', 'root' => $diskADir],
				'beta' => ['driver' => 'local', 'root' => $diskBDir],
			],
			defaultDisk: 'alpha',
			definitions: static function (Definitions $definitions, Application $app): void {
				$definitions->collection('photo')
					->policy(AllowAllPolicy::class)
					->use(FileUpload::class, [
						'field' => 'image',
						'disk' => 'alpha',
						'directory' => 'photos',
						'metadata' => [
							'filename' => 'image_name',
							'mimeType' => 'image_mime',
							'size' => 'image_size',
							'disk' => 'image_disk',
							'title' => 'image_title',
							'uploadedAt' => 'image_uploaded_at',
							'extension' => 'image_ext',
							'checksum' => 'image_sha256',
							'width' => 'image_width',
							'height' => 'image_height',
						],
					])
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('image', 'string')->nullable(true)->end();
			},
		);

		$storage = $app->service(StorageManager::class);
		$pngBytes = base64_decode(self::ONE_BY_ONE_PNG_BASE64, true);
		$this->assertIsString($pngBytes);

		$res1 = $this->createRow($app, 'photo', [
			'image' => $this->uploadedFile('tiny-pixel.PNG', $pngBytes, 'image/png'),
		]);
		$id1 = $this->createdId($res1, 'photo');
		$created = $this->getRow($app, 'photo', $id1);
		$this->assertNotNull($created);

		$keyAlpha = $created['image'];
		$this->assertSame('tiny-pixel.PNG', $created['image_name']);
		$this->assertSame('image/png', $created['image_mime']);
		$this->assertSame(strlen($pngBytes), $created['image_size']);
		$this->assertSame('alpha', $created['image_disk']);
		$this->assertSame('tiny-pixel', $created['image_title']);
		$this->assertSame('2026-06-15T09:30:00+00:00', $created['image_uploaded_at']->format(DATE_ATOM));
		$this->assertSame('png', $created['image_ext']);
		$this->assertSame(hash('sha256', $pngBytes), $created['image_sha256']);
		$this->assertSame(1, $created['image_width']);
		$this->assertSame(1, $created['image_height']);
		$this->assertTrue($storage->disk('alpha')->exists($keyAlpha));

		// Explicit client title is preserved when provided alongside a new upload
		$res2 = $this->createRow($app, 'photo', [
			'image' => $this->uploadedFile('raw.txt', 'plain text', 'text/plain'),
			'image_title' => 'Custom Human Title',
		]);
		$id2 = $this->createdId($res2, 'photo');
		$customTitle = $this->getRow($app, 'photo', $id2);
		$this->assertNotNull($customTitle);
		$this->assertSame('Custom Human Title', $customTitle['image_title']);
		$this->assertNull($customTitle['image_width']);
		$this->assertNull($customTitle['image_height']);

		// Clearing sets nullable metadata columns to null and removes physical file
		$this->updateRow($app, 'photo', $id1, ['image' => null]);
		$cleared = $this->getRow($app, 'photo', $id1);
		$this->assertNotNull($cleared);
		$this->assertNull($cleared['image']);
		$this->assertNull($cleared['image_name']);
		$this->assertNull($cleared['image_mime']);
		$this->assertNull($cleared['image_size']);
		$this->assertNull($cleared['image_sha256']);
		$this->assertFalse($storage->disk('alpha')->exists($keyAlpha));

		// Stored disk metadata column identifies the owning disk when replacing/deleting
		$storage->disk('beta')->put('manual-beta.txt', 'beta-bytes');
		$app->pdo()->exec("UPDATE photo SET image = 'manual-beta.txt', image_disk = 'beta' WHERE id = " . (int) $id2);
		$this->assertTrue($storage->disk('beta')->exists('manual-beta.txt'));
		$this->deleteRow($app, 'photo', $id2);
		$this->assertFalse($storage->disk('beta')->exists('manual-beta.txt'));
	}

	public function testMode3TargetCollectionWithIntUuidFkProtectionTenantScopeAndNestedCreate(): void
	{
		$dir = $this->makeTempDir('mode3');
		$tenantResolver = new class () implements TenantResolverInterface {
			public function resolve(mixed $user): int|string|null
			{
				return $user instanceof StandardUser ? ($user->tenant ?? 1) : 1;
			}
		};

		$app = $this->bootWithStorage(
			disks: ['local' => ['driver' => 'local', 'root' => $dir]],
			definitions: static function (Definitions $definitions, Application $app): void {
				// Pre-defined target collection with additional behaviors (TenantScoped)
				$definitions->collection('files')
					->policy(AllowAllPolicy::class)
					->use(TenantScoped::class)
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('storage', 'string')->maxLength(64)->nullable(false)->end()
					->field('filename_disk', 'string')->maxLength(255)->nullable(false)->end()
					->field('filename_download', 'string')->maxLength(255)->nullable(true)->end()
					->field('title', 'string')->maxLength(255)->nullable(true)->end()
					->field('type', 'string')->maxLength(128)->nullable(true)->end()
					->field('filesize', 'int')->nullable(true)->end()
					->field('uploaded_on', 'datetime')->nullable(true)->end();

				// `uuid_files` and its `badge` relation are auto-created by CollectionUploadStrategy::define()
				$definitions->collection('article')
					->policy(AllowAllPolicy::class)
					->use(FileUpload::class, [
						'fields' => [
							'cover_id' => ['targetCollection' => 'files', 'directory' => 'covers'],
							'badge_id' => [
								'targetCollection' => 'uuid_files',
								'targetIdType' => 'string',
								'targetPolicy' => AllowAllPolicy::class,
								'relation' => 'badge',
								'directory' => 'badges',
							],
						],
					])
					->use(TenantScoped::class)
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('title', 'string')->validation('required')->end()
					->field('cover_id', 'int')->nullable(true)->end()
					->field('badge_id', 'string')->maxLength(36)->nullable(true)->end()
					->belongsTo('cover', 'files')->innerKey('cover_id')->outerKey('id')->end()
					->hasMany('attachments', 'article_attachment')->innerKey('id')->outerKey('article_id')->end();

				$definitions->collection('article_attachment')
					->policy(AllowAllPolicy::class)
					->use(FileUpload::class, [
						'field' => 'asset_id',
						'targetCollection' => 'files',
						'directory' => 'attachments',
					])
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('article_id', 'int')->end()
					->field('asset_id', 'int')->nullable(false)->end();
			},
			fakes: [TenantResolverInterface::class => $tenantResolver],
		);

		$pdo = $app->pdo();
		$pdo->exec('PRAGMA foreign_keys = ON');

		$storage = $app->service(StorageManager::class);
		$tenantUser = new StandardUser(['id' => 1, 'tenant' => 42]);

		// Create article with both int & UUID Mode 3 uploads + nested child upload
		$res1 = $this->createRow($app, 'article', [
			'title' => 'Mode 3 Article',
			'cover_id' => $this->uploadedFile('cover.txt', 'cover-v1'),
			'badge_id' => $this->uploadedFile('badge.txt', 'badge-v1'),
			'attachments' => [
				['asset_id' => $this->uploadedFile('nested.txt', 'nested-v1')],
			],
		], $tenantUser);
		$articleId = $this->createdId($res1, 'article');
		$article = $this->getRow($app, 'article', $articleId, user: $tenantUser);
		$this->assertNotNull($article);

		$this->assertIsInt($article['cover_id']);
		$this->assertIsString($article['badge_id']);
		$this->assertSame(36, strlen($article['badge_id']));

		$coverFile = $this->getRow($app, 'files', $article['cover_id'], user: $tenantUser);
		$this->assertNotNull($coverFile);
		$this->assertSame(42, (int) $coverFile['tenant_id']);
		$this->assertSame('cover.txt', $coverFile['filename_download']);
		$this->assertSame('cover-v1', $storage->get($coverFile['filename_disk']));

		$badgeFile = $this->getRow($app, 'uuid_files', $article['badge_id'], user: $tenantUser);
		$this->assertNotNull($badgeFile);
		$this->assertSame('badge.txt', $badgeFile['filename_download']);
		$this->assertSame('badge-v1', $storage->get($badgeFile['filename_disk']));

		$nestedAssetId = (int) $pdo->query('SELECT asset_id FROM article_attachment LIMIT 1')->fetchColumn();
		$nestedFile = $this->getRow($app, 'files', $nestedAssetId, user: $tenantUser);
		$this->assertNotNull($nestedFile);
		$this->assertSame('nested-v1', $storage->get($nestedFile['filename_disk']));

		// Replace cover_id -> old target row & physical file removed post-commit
		$this->updateRow($app, 'article', $articleId, [
			'cover_id' => $this->uploadedFile('cover2.txt', 'cover-v2'),
		], $tenantUser);
		$replaced = $this->getRow($app, 'article', $articleId, user: $tenantUser);
		$this->assertNotNull($replaced);
		$this->assertNotSame($article['cover_id'], $replaced['cover_id']);
		$this->assertFalse($storage->exists($coverFile['filename_disk']));
		$this->assertNull($this->getRow($app, 'files', $article['cover_id'], user: $tenantUser));

		// Shared FK protection: second article points to the same cover_id -> deleting first preserves shared file row & bytes
		$res2 = $this->createRow($app, 'article', [
			'title' => 'Sharing Article',
			'cover_id' => $replaced['cover_id'],
		], $tenantUser);
		$secondId = $this->createdId($res2, 'article');
		$sharedCover = $this->getRow($app, 'files', $replaced['cover_id'], user: $tenantUser);
		$this->assertNotNull($sharedCover);

		$pdo->exec('DELETE FROM article_attachment WHERE article_id = ' . (int) $articleId);
		$this->deleteRow($app, 'article', $articleId, $tenantUser);
		$this->assertTrue($storage->exists($sharedCover['filename_disk']));
		$this->assertNotNull($this->getRow($app, 'files', $replaced['cover_id'], user: $tenantUser));

		// Deleting the second article allows post-commit target row & file cleanup
		$this->deleteRow($app, 'article', $secondId, $tenantUser);
		$this->assertFalse($storage->exists($sharedCover['filename_disk']));
		$this->assertNull($this->getRow($app, 'files', $replaced['cover_id'], user: $tenantUser));
	}

	public function testMode3DeleteTargetRowFalsePreservesTargetRowAndPhysicalFile(): void
	{
		$dir = $this->makeTempDir('mode3-preserve');
		$app = $this->bootWithStorage(
			disks: ['local' => ['driver' => 'local', 'root' => $dir]],
			definitions: static function (Definitions $definitions, Application $app): void {
				$definitions->collection('banner')
					->policy(AllowAllPolicy::class)
					->use(FileUpload::class, [
						'field' => 'media_id',
						'targetCollection' => 'files',
						'createTarget' => true,
						'targetPolicy' => AllowAllPolicy::class,
						'deleteTargetRow' => false,
					])
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('media_id', 'int')->nullable(true)->end();
			},
		);

		$storage = $app->service(StorageManager::class);

		$res = $this->createRow($app, 'banner', [
			'media_id' => $this->uploadedFile('banner.txt', 'banner-data'),
		]);
		$id = $this->createdId($res, 'banner');
		$banner = $this->getRow($app, 'banner', $id);
		$fileRow = $this->getRow($app, 'files', $banner['media_id']);

		$this->deleteRow($app, 'banner', $id);
		$this->assertNotNull($this->getRow($app, 'files', $banner['media_id']));
		$this->assertTrue($storage->exists($fileRow['filename_disk']));
	}

	public function testValidationErrorsAndTransactionalRollbackAndZeroRowUpdateCleanup(): void
	{
		$dir = $this->makeTempDir('rollback');
		$app = $this->bootWithStorage(
			disks: ['local' => ['driver' => 'local', 'root' => $dir]],
			definitions: static function (Definitions $definitions, Application $app): void {
				$definitions->collection('validated_doc')
					->policy(AllowAllPolicy::class)
					->use(FileUpload::class, [
						'fields' => [
							'first' => [
								'maxSize' => 10,
								'allowedExtensions' => ['png'],
								'allowedMimeTypes' => ['image/*'],
							],
							'second' => [
								'maxSize' => 10,
								'allowedExtensions' => ['txt'],
								'allowedMimeTypes' => ['text/plain'],
							],
							'ref_id' => [
								'targetCollection' => 'files',
								'createTarget' => true,
								'targetPolicy' => AllowAllPolicy::class,
							],
						],
					])
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('code', 'string')->unique(true)->validation('required')->end()
					->field('first', 'string')->nullable(true)->end()
					->field('second', 'string')->nullable(true)->end()
					->field('ref_id', 'int')->nullable(true)->end();
			},
		);

		$storage = $app->service(StorageManager::class);

		$badCases = [
			'upload error code' => $this->uploadedFile('a.png', 'x', 'image/png', error: UPLOAD_ERR_INI_SIZE),
			'disallowed extension' => $this->uploadedFile('a.gif', 'GIF89a', 'image/gif'),
			'extensionless' => $this->uploadedFile('noext', 'abc', 'image/png'),
			'spoofed mime caught by finfo' => $this->uploadedFile('fake.png', 'plain', 'image/png'),
			'exceeds maxSize with reported size' => $this->uploadedFile('big.png', str_repeat('a', 11), 'image/png'),
			'exceeds maxSize with unknown null size' => new UploadedFile(
				(new StreamFactory())->createStream(str_repeat('b', 11)),
				null,
				UPLOAD_ERR_OK,
				'big2.png',
				'image/png',
			),
		];

		foreach ($badCases as $label => $badUpload) {
			try {
				$this->createRow($app, 'validated_doc', ['code' => 'C1', 'first' => $badUpload]);
				$this->fail("Expected validation failure for {$label}");
			} catch (ValidationFailedException $exception) {
				$this->assertArrayHasKey('first', $exception->getErrors(), $label);
			}
			$this->assertSame([], $this->storedFiles($storage), "No files must remain for {$label}");
		}

		// Failure on 2nd upload field after 1st staged cleans up 1st staged file
		try {
			$this->createRow($app, 'validated_doc', [
				'code' => 'C2',
				'second' => $this->uploadedFile('ok.txt', 'hello', 'text/plain'),
				'first' => $this->uploadedFile('spoof.png', 'text!', 'image/png'),
			]);
			$this->fail('Expected failure on second staged field.');
		} catch (ValidationFailedException) {
			// expected
		}
		$this->assertSame([], $this->storedFiles($storage));

		// Valid record saved, then sibling validation failure on update preserves original file and deletes newly staged file
		$savedRes = $this->createRow($app, 'validated_doc', [
			'code' => 'UNIQUE-1',
			'second' => $this->uploadedFile('saved.txt', 'original', 'text/plain'),
		]);
		$savedId = $this->createdId($savedRes, 'validated_doc');
		$saved = $this->getRow($app, 'validated_doc', $savedId);
		$savedKey = $saved['second'];
		$this->assertSame([$savedKey], $this->storedFiles($storage));

		try {
			$this->updateRow($app, 'validated_doc', $savedId, [
				'code' => '',
				'second' => $this->uploadedFile('replaced.txt', 'new-body', 'text/plain'),
			]);
			$this->fail('Expected validation failure on empty required code.');
		} catch (ValidationFailedException) {
			// expected
		}
		$this->assertSame([$savedKey], $this->storedFiles($storage));
		$this->assertSame('original', $storage->get($savedKey));

		// DB unique constraint failure after staging removes staged file AND Mode 3 target row
		$this->createRow($app, 'validated_doc', ['code' => 'DUP']);

		try {
			$this->createRow($app, 'validated_doc', [
				'code' => 'DUP',
				'second' => $this->uploadedFile('dup.txt', 'dup-body', 'text/plain'),
				'ref_id' => $this->uploadedFile('ref.txt', 'ref-body', 'text/plain'),
			]);
			$this->fail('Expected unique constraint failure.');
		} catch (Throwable) {
			// expected PDOException
		}
		$this->assertSame([$savedKey], $this->storedFiles($storage));
		$this->assertSame(0, (int) $app->pdo()->query('SELECT COUNT(*) FROM files')->fetchColumn());

		// Missing target in authorized update denies before staging (0 files touched)
		try {
			$this->updateRow($app, 'validated_doc', 99999, [
				'second' => $this->uploadedFile('denied.txt', 'denied-body', 'text/plain'),
			]);
			$this->fail('Expected AccessDeniedException for missing key in authorized update.');
		} catch (AccessDeniedException) {
			// expected
		}
		$this->assertSame([$savedKey], $this->storedFiles($storage));

		// Concurrent 0-row SQL update in trusted Session::flush() cleans up staged file AND Mode 3 orphan target row
		$docDef = $app->registry()->getCollection('validated_doc');
		$this->assertNotNull($docDef);
		$session = $app->dataRuntime()->session();
		$ghostRow = (object) [
			'id' => 88888,
			'second' => $this->uploadedFile('ghost.txt', 'ghost-body', 'text/plain'),
			'ref_id' => $this->uploadedFile('ghost-ref.txt', 'ghost-ref-body', 'text/plain'),
		];
		$updateSchema = new RepresentationSchema($docDef);
		$updateSchema->addField(new RepresentationFieldSchema('id', $docDef, 'id'));
		$updateSchema->addField(new RepresentationFieldSchema('second', $docDef, 'second'));
		$updateSchema->addField(new RepresentationFieldSchema('ref_id', $docDef, 'ref_id'));
		$session->update($ghostRow, $updateSchema);

		try {
			$session->flush();
			$this->fail('Expected UnexpectedAffectedRowsException on 0-row concurrent update.');
		} catch (UnexpectedAffectedRowsException) {
			// expected
		}

		$this->assertSame([$savedKey], $this->storedFiles($storage));
		$this->assertSame(0, (int) $app->pdo()->query('SELECT COUNT(*) FROM files')->fetchColumn());
	}

	public function testMultiRootBatchUploadCommitsAndRollsBackAllRootsCleanly(): void
	{
		$dir = $this->makeTempDir('batch-roots');
		$app = $this->bootWithStorage(
			disks: ['local' => ['driver' => 'local', 'root' => $dir]],
			definitions: static function (Definitions $definitions, Application $app): void {
				$definitions->collection('batch_doc')
					->policy(AllowAllPolicy::class)
					->use(FileUpload::class, [
						'field' => 'file',
						'directory' => 'batch',
					])
					->use(SuppressUploadWrite::class)
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('title', 'string')->validation('required')->end()
					->field('file', 'string')->nullable(true)->end();
			},
		);

		$storage = $app->service(StorageManager::class);
		$col = $app->registry()->getCollection('batch_doc');
		$runtime = $this->forUser($app);

		// Multi-root batch create commits both uploads with their respective contexts
		$session = $runtime->session();
		$session->create(['title' => 'First', 'file' => $this->uploadedFile('one.txt', 'body-one')], $col);
		$session->create(['title' => 'Second', 'file' => $this->uploadedFile('two.txt', 'body-two')], $col);
		$session->flush();

		$rows = $runtime->query($col)->fetchAll();
		$this->assertCount(2, $rows);
		$this->assertSame('body-one', $storage->get($rows[0]['file']));
		$this->assertSame('body-two', $storage->get($rows[1]['file']));

		// Multi-root batch failure on second root cleans up BOTH newly staged files and preserves earlier files
		$beforeFiles = $this->storedFiles($storage);
		sort($beforeFiles);

		try {
			$session = $runtime->session();
			$session->create(['title' => 'Third', 'file' => $this->uploadedFile('three.txt', 'body-three')], $col);
			$session->create(['title' => '', 'file' => $this->uploadedFile('four.txt', 'body-four')], $col);
			$session->flush();
			$this->fail('Expected validation failure on second batch root.');
		} catch (ValidationFailedException) {
		}

		// Even when a later behavior suppresses the entire draft, staging must be undone.
		$session = $runtime->session();
		$session->create(['title' => 'Suppress', 'file' => $this->uploadedFile('skip.txt', 'unused')], $col);
		$this->assertSame([], $session->flush()->getExecutedWrites());

		$afterFiles = $this->storedFiles($storage);
		sort($afterFiles);
		$this->assertSame($beforeFiles, $afterFiles);
		$this->assertCount(2, $runtime->query($col)->fetchAll());
	}

	public function testSoftDeletesPreservesFilesAndForceDeleteCleansThemUp(): void
	{
		$dir = $this->makeTempDir('softdelete');
		$app = $this->bootWithStorage(
			disks: ['local' => ['driver' => 'local', 'root' => $dir]],
			definitions: static function (Definitions $definitions, Application $app): void {
				$definitions->collection('soft_doc')
					->policy(AllowAllPolicy::class)
					->use(SoftDeletes::class)
					->use(FileUpload::class, [
						'field' => 'asset_id',
						'targetCollection' => 'files',
						'createTarget' => true,
						'targetPolicy' => AllowAllPolicy::class,
						'directory' => 'soft',
					])
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('title', 'string')->end()
					->field('asset_id', 'int')->nullable(true)->end();
			},
		);

		$storage = $app->service(StorageManager::class);

		$res = $this->createRow($app, 'soft_doc', [
			'title' => 'Soft Asset',
			'asset_id' => $this->uploadedFile('soft.txt', 'soft-content', 'text/plain'),
		]);
		$docId = $this->createdId($res, 'soft_doc');
		$created = $this->getRow($app, 'soft_doc', $docId);
		$fileRow = $this->getRow($app, 'files', $created['asset_id']);
		$this->assertTrue($storage->exists($fileRow['filename_disk']));

		// Ordinary delete soft-deletes record and MUST preserve target row & physical file
		$this->deleteRow($app, 'soft_doc', $docId);
		$this->assertNull($this->getRow($app, 'soft_doc', $docId));
		$this->assertNotNull($this->getRow($app, 'files', $created['asset_id']));
		$this->assertTrue($storage->exists($fileRow['filename_disk']));

		// Permanent forceDelete removes record, target row, and physical file
		SoftDeletes::forceDelete($this->forUser($app), $app->registry()->getCollection('soft_doc'), $docId);
		$this->assertNull($this->getRow($app, 'files', $created['asset_id']));
		$this->assertFalse($storage->exists($fileRow['filename_disk']));
	}

	public function testCustomUploadStrategyPluggedIntoFileUpload(): void
	{
		$dir = $this->makeTempDir('custom-strategy');
		$app = $this->bootWithStorage(
			disks: ['local' => ['driver' => 'local', 'root' => $dir]],
			definitions: static function (Definitions $definitions, Application $app): void {
				$definitions->collection('media_item')
					->policy(AllowAllPolicy::class)
					->use(FileUpload::class, [
						'field' => 'payload',
						'strategy' => CustomJsonUploadStrategy::class,
						'directory' => 'custom',
						'allowedExtensions' => ['txt'],
					])
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('title', 'string')->validation('required')->end()
					->field('payload', 'text')->nullable(true)->end();
			},
		);

		$storage = $app->service(StorageManager::class);

		// Create stores JSON descriptor serialized by CustomJsonUploadStrategy
		$res = $this->createRow($app, 'media_item', [
			'title' => 'First',
			'payload' => $this->uploadedFile('first.txt', 'custom-v1', 'text/plain'),
		]);
		$id = $this->createdId($res, 'media_item');
		$created = $this->getRow($app, 'media_item', $id);
		$decoded1 = json_decode((string) $created['payload'], true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame('local', $decoded1['disk']);
		$this->assertSame('first.txt', $decoded1['name']);
		$this->assertSame('custom-v1', $storage->get($decoded1['key']));

		// Sibling validation failure removes staged file and keeps first JSON & file intact
		try {
			$this->updateRow($app, 'media_item', $id, [
				'title' => '',
				'payload' => $this->uploadedFile('rollback.txt', 'should-rollback', 'text/plain'),
			]);
			$this->fail('Expected validation failure.');
		} catch (ValidationFailedException) {
			// expected
		}
		$this->assertSame([$decoded1['key']], $this->storedFiles($storage));

		// Replace removes previous custom-strategy file post-commit
		$this->updateRow($app, 'media_item', $id, [
			'payload' => $this->uploadedFile('second.txt', 'custom-v2', 'text/plain'),
		]);
		$updated = $this->getRow($app, 'media_item', $id);
		$decoded2 = json_decode((string) $updated['payload'], true, flags: JSON_THROW_ON_ERROR);
		$this->assertFalse($storage->exists($decoded1['key']));
		$this->assertSame('custom-v2', $storage->get($decoded2['key']));

		// Delete cleans up final file post-commit
		$this->deleteRow($app, 'media_item', $id);
		$this->assertSame([], $this->storedFiles($storage));
	}

	public function testCustomStandaloneBehaviorUsingUploadedFileStagerDirectly(): void
	{
		$dir = $this->makeTempDir('standalone-behavior');
		$app = $this->bootWithStorage(
			disks: ['local' => ['driver' => 'local', 'root' => $dir]],
			definitions: static function (Definitions $definitions, Application $app): void {
				$definitions->collection('custom_gallery')
					->policy(AllowAllPolicy::class)
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('name', 'string')->validation('required')->end()
					->hasMany('items', 'custom_item')->innerKey('id')->outerKey('gallery_id')->end();

				$definitions->collection('custom_item')
					->policy(AllowAllPolicy::class)
					->use(CustomRawImageBehavior::class)
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('gallery_id', 'int')->end()
					->field('raw_file', 'string')->nullable(true)->end();
			},
		);

		$storage = $app->service(StorageManager::class);

		// Nested child upload intercepted directly by module-owned custom Behavior
		$this->createRow($app, 'custom_gallery', [
			'name' => 'Gallery 1',
			'items' => [
				['raw_file' => $this->uploadedFile('item.txt', 'standalone-bytes', 'text/plain')],
			],
		]);
		$stored = (string) $app->pdo()->query('SELECT raw_file FROM custom_item LIMIT 1')->fetchColumn();
		$this->assertStringStartsWith('custom:standalone/', $stored);
		$key = substr($stored, strlen('custom:'));
		$this->assertSame('standalone-bytes', $storage->get($key));

		// Validation failure rolls back staged file written by custom Behavior
		try {
			$this->createRow($app, 'custom_gallery', [
				'name' => '',
				'items' => [
					['raw_file' => $this->uploadedFile('fail.txt', 'rolled-back', 'text/plain')],
				],
			]);
			$this->fail('Expected validation failure.');
		} catch (ValidationFailedException) {
			// expected
		}
		$this->assertSame([$key], $this->storedFiles($storage));
	}

	private function forUser(TestApplication $app, mixed $user = null): DataRuntime
	{
		return $app->dataRuntime()->forUser($user)->withValidator($app->service(ExecutedWriteValidator::class));
	}

	/** @param array<string, mixed> $data */
	private function createRow(TestApplication $app, string $collection, array $data, mixed $user = null): FlushResult
	{
		$session = $this->forUser($app, $user)->session();
		$session->create($data, $app->registry()->getCollection($collection));

		return $session->flush();
	}

	/** @param array<string, mixed> $data */
	private function updateRow(TestApplication $app, string $collection, int|string $id, array $data, mixed $user = null): FlushResult
	{
		$session = $this->forUser($app, $user)->session();
		$session->update(['id' => $id, ...$data], $app->registry()->getCollection($collection));

		return $session->flush();
	}

	private function deleteRow(TestApplication $app, string $collection, int|string $id, mixed $user = null): FlushResult
	{
		$session = $this->forUser($app, $user)->session();
		$session->remove($session->identify($app->registry()->getCollection($collection), $id));

		return $session->flush();
	}

	/** @return array<string, mixed>|null */
	private function getRow(TestApplication $app, string $collection, int|string $id, mixed $user = null): ?array
	{
		return $this->forUser($app, $user)->query($app->registry()->getCollection($collection))->fetchOne($id);
	}

	/**
	 * @param array<string, mixed> $disks
	 * @param callable(Definitions, Application): void $definitions
	 * @param array<string, mixed> $fakes
	 */
	private function bootWithStorage(
		array $disks,
		callable $definitions,
		?string $defaultDisk = null,
		array $fakes = [],
	): TestApplication {
		return $this->bootApp(function (TestApplicationBuilder $builder) use ($disks, $definitions, $defaultDisk, $fakes): void {
			$builder->withSqlite()
				->withExtension(DataExtension::class)
				->withExtension(StorageExtension::class, array_filter([
					'default' => $defaultDisk,
					'disks' => $disks,
				], static fn (mixed $v): bool => $v !== null))
				->withCollections($definitions)
				->fake(Clock::class, $this->clock);

			foreach ($fakes as $id => $instance) {
				$builder->fake($id, $instance);
			}
		});
	}

	private function createdId(FlushResult $result, string $collection): int|string
	{
		foreach ($result->getExecutedWrites() as $write) {
			if ($write->collection->getName() === $collection && $write->wasApplied()) {
				$key = $write->getKey();
				if ($key !== null) {
					return $key->getValue();
				}
			}
		}

		throw new RuntimeException("No applied write with key found for '{$collection}'.");
	}

	private function uploadedFile(
		string $filename,
		string $contents,
		string $mime = 'text/plain',
		int $error = UPLOAD_ERR_OK,
	): UploadedFileInterface {
		$stream = (new StreamFactory())->createStream($contents);

		return new UploadedFile($stream, strlen($contents), $error, $filename, $mime);
	}

	/**
	 * @return list<string>
	 */
	private function storedFiles(StorageManager $storage): array
	{
		$files = [];
		/** @var StorageEntry $entry */
		foreach ($storage->listContents('', recursive: true) as $entry) {
			if (! $entry->isDirectory) {
				$files[] = $entry->path;
			}
		}

		return $files;
	}

	private function makeTempDir(string $suffix): string
	{
		$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-upload-behavior-' . $suffix . '-' . bin2hex(random_bytes(6));
		mkdir($dir, 0777, true);
		$this->tempDirs[] = $dir;

		return $dir;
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

final class TestClock extends Clock
{
	private DateTimeImmutable $now;

	public function __construct(string $datetime)
	{
		$this->now = new DateTimeImmutable($datetime);
	}

	public function now(): DateTimeImmutable
	{
		return $this->now;
	}
}

final class CustomJsonUploadStrategy extends AbstractUploadStrategy
{
	public function __construct(
		private readonly UploadedFileStager $stager,
	) {
	}

	public function define(
		Collection $collection,
		UploadFieldOptions $options,
	): void {
		if (! $collection->hasField($options->field)) {
			$collection->field($options->field, 'text')->nullable(true);
		}
		$collection->field($options->field)->metadata('upload', true);
	}

	public function apply(
		FlushDraft $draft,
		RowEffect $effect,
		StagedUpload $staged,
		mixed $prepared,
		UploadFieldOptions $options,
	): array {
		return [
			$options->field => json_encode([
				'disk' => $staged->disk,
				'key' => $staged->key,
				'name' => $staged->filename,
				'size' => $staged->size,
			], JSON_THROW_ON_ERROR),
		];
	}

	public function captureCleanup(
		CollectionInterface $collection,
		array $previous,
		UploadFieldOptions $options,
	): ?array {
		$raw = $previous[$options->field] ?? null;
		if (! is_string($raw) || $raw === '') {
			return null;
		}
		$decoded = json_decode($raw, true);

		return is_array($decoded) && isset($decoded['disk'], $decoded['key']) ? $decoded : null;
	}

	public function cleanupSignature(mixed $captured): ?string
	{
		return is_array($captured) ? 'json:' . $captured['disk'] . ':' . $captured['key'] : null;
	}

	public function cleanupCommitted(mixed $captured): void
	{
		if (is_array($captured)) {
			$this->stager->deleteSilently($captured['disk'], $captured['key']);
		}
	}
}

final class CustomRawImageBehavior extends Behavior
{
	/** @var WeakMap<OperationContext, array{pending: array<string, string>, staged: list<array{disk: string, key: string}>}> */
	private WeakMap $states;

	public function __construct(
		private readonly UploadedFileStager $stager,
	) {
		$this->states = new WeakMap();
	}

	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
		$pending = [];
		$staged = [];

		try {
			foreach ($session->getRecords()->getAll() as $record) {
				$name = $record->getCollection()->getName();
				if (! isset($registrations[$name]) || $record->isRemoved() || $record->isClean()) {
					continue;
				}
				$values = $record->isNew() ? $record->getValues() : $record->getDirtyValues();
				$upload = $values['raw_file'] ?? null;
				if (! $upload instanceof UploadedFileInterface) {
					continue;
				}
				$result = $this->stager->stage($upload, ['directory' => 'standalone']);
				$staged[] = ['disk' => $result->disk, 'key' => $result->key];
				$pending[$record->getStateHash()] = 'custom:' . $result->key;
			}
		} finally {
			$this->states[$context] = ['pending' => $pending, 'staged' => $staged];
		}
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		$hash = $effect->record?->getStateHash();
		$value = $hash !== null ? ($this->states[$context]['pending'][$hash] ?? null) : null;
		if ($value !== null && $effect->operation !== RowEffectOperation::Delete) {
			$draft->replace($id, $effect->withValue('raw_file', $value));
		}
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
	{
		$state = $this->states[$context] ?? null;
		unset($this->states[$context]);
		foreach ($state['staged'] ?? [] as $entry) {
			$this->stager->deleteSilently($entry['disk'], $entry['key']);
		}
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
		unset($this->states[$context]);
	}
}

final class SuppressUploadWrite extends Behavior
{
	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		if (($draft->get($id)->values['title'] ?? null) === 'Suppress') {
			$draft->remove($id);
		}
	}
}
