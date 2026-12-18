<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use DateTimeImmutable;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ON\Application;
use ON\Data\Behavior\Behavior;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\DataIntegration\Behavior\FileUpload;
use ON\Storage\StorageExtension;
use ON\Storage\StorageManager;
use ON\Testing\Http\TestResponse;
use ON\Testing\Preset\RestApiPreset;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\UploadedFileInterface;

#[RequiresPhpExtension('pdo_sqlite')]
final class NewsArticleMultipartUpdateTest extends TestCase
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

	public function testPatchUpdateAcceptsNestedUploadedFiles(): void
	{
		$this->bootNewsArticleApp();

		$payload = [
			'title' => 'Updated article',
			'slug' => 'updated-article',
			'status' => 'draft',
			'images' => [
				['id' => 10, 'sequence' => 0, 'role' => 'image'],
				['sequence' => 1, 'role' => 'image', 'alt_text' => null, 'caption' => null],
			],
		];

		$this->patchArticleWithFiles($payload, [
			'images' => [
				1 => ['file_id' => $this->createUploadedFile('photo.jpg')],
			],
		])->assertOk()->assertJsonPath('data.title', 'Updated article');

		$this->assertPersistedFileUpload(1, 'photo.jpg', 'image-bytes');
	}

	public function testPatchUpdateAcceptsExplicitCreateUpdatePayloadWithNestedUpload(): void
	{
		$this->bootNewsArticleApp();

		$payload = [
			'title' => 'Updated article',
			'slug' => 'updated-article',
			'status' => 'draft',
			'images' => [
				'update' => [
					['id' => 10, 'sequence' => 0, 'role' => 'image'],
				],
				'create' => [
					['sequence' => 1, 'role' => 'image', 'alt_text' => null, 'caption' => null],
				],
			],
		];

		$this->patchArticleWithFiles($payload, [
			'images' => [
				'create' => [
					0 => ['file_id' => $this->createUploadedFile('photo.jpg')],
				],
			],
		])->assertOk();

		$this->assertPersistedFileUpload(1, 'photo.jpg', 'image-bytes');
	}

	public function testPatchUpdateReordersExistingImageAndCreatesNewWithUpload(): void
	{
		$this->bootNewsArticleApp();

		$payload = [
			'title' => 'Reordered article',
			'slug' => 'reordered-article',
			'status' => 'draft',
			'images' => [
				[
					'id' => 10,
					'sequence' => 1,
					'role' => 'image',
					'alt_text' => 'Reordered',
					'caption' => 'Kept',
				],
				[
					'sequence' => 0,
					'role' => 'image',
					'alt_text' => 'New cover',
					'caption' => null,
				],
			],
		];

		$this->patchArticleWithFiles($payload, [
			'images' => [
				1 => ['file_id' => $this->createUploadedFile('cover.jpg')],
			],
		])->assertOk();

		$stmt = $this->testApp()->pdo()->query(
			'SELECT id, file_id, sequence, alt_text, caption FROM news_article_file WHERE news_id = 1 ORDER BY sequence, id'
		);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		$stmt->closeCursor();

		$this->assertCount(2, $rows);
		$this->assertSame(0, (int) $rows[0]['sequence']);
		$this->assertSame('New cover', $rows[0]['alt_text']);
		$this->assertGreaterThan(100, (int) $rows[0]['file_id']);
		$this->assertSame(1, (int) $rows[1]['sequence']);
		$this->assertSame(10, (int) $rows[1]['id']);
		$this->assertSame('Reordered', $rows[1]['alt_text']);
		$this->assertSame('Kept', $rows[1]['caption']);
		$this->assertSame(100, (int) $rows[1]['file_id']);

		$this->assertPersistedFileUpload(1, 'cover.jpg', 'image-bytes');
	}

	public function testPatchUpdateAcceptsFlatArrayPayloadWithCreateFileUploadKey(): void
	{
		$this->bootNewsArticleApp();

		$payload = [
			'title' => 'Updated article',
			'slug' => 'updated-article',
			'status' => 'draft',
			'images' => [
				['id' => 10, 'sequence' => 0, 'role' => 'image'],
				['sequence' => 1, 'role' => 'image', 'alt_text' => null, 'caption' => null],
			],
		];

		$this->patchArticleWithFiles($payload, [
			'images' => [
				'create' => [
					0 => ['file_id' => $this->createUploadedFile('photo.jpg')],
				],
			],
		])->assertOk();

		$this->assertPersistedFileUpload(1, 'photo.jpg', 'image-bytes');
	}

	public function testPatchWithUnchangedImageMetadataOnlyUpdatesTheArticle(): void
	{
		$this->bootNewsArticleApp();

		$response = $this->patchJson('/items/news_article/1', [
			'title' => 'Edited title only',
			'slug' => 'existing-article',
			'status' => 'draft',
			'images' => [[
				'id' => 10,
				'sequence' => 0,
				'role' => 'image',
				'alt_text' => null,
				'caption' => null,
			]],
		])->assertOk();

		// MySQL can report zero affected rows for a no-op child update.
		$queries = $response->queries()->assertExecuted('UPDATE "news_article"')->queries();
		$this->assertSame([], array_filter(
			$queries,
			static fn ($query): bool => str_starts_with($query->normalizedSql(), 'UPDATE "news_article_file"'),
		));

		$pdo = $this->testApp()->pdo();
		$row = $pdo->query('SELECT id, file_id, sequence, role FROM news_article_file WHERE news_id = 1')->fetch(PDO::FETCH_ASSOC);
		$this->assertNotFalse($row);
		$this->assertSame(10, (int) $row['id']);
		$this->assertSame(100, (int) $row['file_id']);
		$this->assertSame(0, (int) $row['sequence']);
		$this->assertSame('image', $row['role']);
		$this->assertSame('Edited title only', $pdo->query('SELECT title FROM news_article WHERE id = 1')->fetchColumn());
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $files
	 */
	private function patchArticleWithFiles(array $payload, array $files): TestResponse
	{
		return $this->testApp()->request(
			'PATCH',
			'/items/news_article/1',
			headers: ['Content-Type' => 'multipart/form-data; boundary=news-update-boundary'],
			parsedBody: ['data' => json_encode($payload, JSON_THROW_ON_ERROR)],
			uploadedFiles: $files,
		);
	}

	private function createUploadedFile(string $filename, string $contents = 'image-bytes'): UploadedFileInterface
	{
		return new UploadedFile(
			(new StreamFactory())->createStream($contents),
			strlen($contents),
			UPLOAD_ERR_OK,
			$filename,
			'image/jpeg',
		);
	}

	private function assertPersistedFileUpload(int $newsId, string $expectedFilename, string $expectedContents): void
	{
		$pdo = $this->testApp()->pdo();
		$stmt = $pdo->prepare('SELECT file_id FROM news_article_file WHERE news_id = ? AND id <> 10');
		$stmt->execute([$newsId]);
		$fileId = $stmt->fetchColumn();
		$stmt->closeCursor();
		$this->assertNotFalse($fileId, 'Expected nested uploaded file row to be persisted.');

		$fileStmt = $pdo->prepare('SELECT storage, filename_disk, filename_download, filesize FROM files WHERE id = ?');
		$fileStmt->execute([(int) $fileId]);
		$fileRow = $fileStmt->fetch(PDO::FETCH_ASSOC);
		$fileStmt->closeCursor();

		$this->assertNotFalse($fileRow);
		$this->assertSame($expectedFilename, $fileRow['filename_download']);
		$this->assertStringStartsWith('news/', $fileRow['filename_disk']);
		$this->assertSame(strlen($expectedContents), (int) $fileRow['filesize']);

		$storage = $this->testApp()->service(StorageManager::class);
		$this->assertTrue($storage->disk($fileRow['storage'])->exists($fileRow['filename_disk']));
		$this->assertSame($expectedContents, $storage->disk($fileRow['storage'])->get($fileRow['filename_disk']));
	}

	private function bootNewsArticleApp(): void
	{
		$storageDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-news-storage-' . bin2hex(random_bytes(8));
		$this->tempDirs[] = $storageDir;

		$this->bootApp(static function (TestApplicationBuilder $builder) use ($storageDir): void {
			$builder->with(RestApiPreset::class)
				->withExtension(StorageExtension::class, [
					'disks' => [
						'local' => ['driver' => 'local', 'root' => $storageDir],
					],
				])
				->withCollections(static function (Definitions $registry, Application $app): void {
					$registry->collection('news_article')
						->policy(AllowAllPolicy::class)
						->use(NewsArticleStampBehavior::class)
						->primaryKey('id')
						->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
						->field('title', 'string')->type('string')->nullable(false)->end()
						->field('slug', 'string')->type('string')->nullable(false)->end()
						->field('status', 'string')->type('string')->nullable(false)->end()
						->field('modifiedon', 'datetime')->type('datetime')->nullable(false)->end()
						->hasMany('images', 'news_article_file')->innerKey('id')->outerKey('news_id')->exclusive(true)->end();

					$registry->collection('news_article_file')
						->policy(NewsArticleFilePolicy::class)
						->use(FileUpload::class, [
							'field' => 'file_id',
							'targetCollection' => 'files',
							'createTarget' => true,
							'targetPolicy' => AllowAllPolicy::class,
							'directory' => 'news',
						])
						->use(NewsArticleImageBehavior::class)
						->primaryKey('id')
						->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
						->field('news_id', 'int')->type('int')->nullable(false)->end()
						->field('file_id', 'int')->type('int')->nullable(false)->end()
						->field('role', 'string')->type('string')->nullable(true)->end()
						->field('sequence', 'int')->type('int')->nullable(false)->end()
						->field('alt_text', 'string')->type('string')->nullable(true)->end()
						->field('caption', 'text')->type('text')->nullable(true)->end()
						->field('createdon', 'datetime')->type('datetime')->nullable(false)->end();
				});
		});

		$timestamp = new DateTimeImmutable('2025-01-01 10:00:00');
		$this->fixtures()->seed([
			'files' => [[
				'id' => 100,
				'storage' => 'local',
				'filename_disk' => 'news/existing.jpg',
				'filename_download' => 'existing.jpg',
				'title' => 'existing',
				'type' => 'image/jpeg',
				'filesize' => 10,
				'uploaded_on' => $timestamp,
			]],
			'news_article' => [[
				'id' => 1,
				'title' => 'Existing article',
				'slug' => 'existing-article',
				'status' => 'draft',
				'modifiedon' => $timestamp,
			]],
			'news_article_file' => [[
				'id' => 10,
				'news_id' => 1,
				'file_id' => 100,
				'role' => 'image',
				'sequence' => 0,
				'createdon' => $timestamp,
			]],
		]);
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

final class NewsArticleStampBehavior extends Behavior
{
	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		if ($effect->operation === RowEffectOperation::Update && ! array_key_exists('modifiedon', $effect->values)) {
			$draft->replace($id, $effect->withValue('modifiedon', new DateTimeImmutable('2026-05-29 12:00:00')));
		}
	}
}

final class NewsArticleImageBehavior extends Behavior
{
	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		if ($effect->operation === RowEffectOperation::Insert && ! array_key_exists('createdon', $effect->values)) {
			$draft->replace($id, $effect->withValue('createdon', new DateTimeImmutable('2026-05-29 12:00:00')));
		} elseif ($effect->operation === RowEffectOperation::Update && array_key_exists('sequence', $effect->values)) {
			$draft->replace($id, $effect->withValue('sequence', max(0, (int) $effect->values['sequence'])));
		}
	}
}

final class NewsArticleFilePolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		return $context->operation !== Action::Update
			|| ($context->parent?->collection->getName() === 'news_article' && $context->relation === 'images');
	}
}
