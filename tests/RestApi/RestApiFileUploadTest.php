<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ON\Application;
use ON\Auth\AllowAllPolicy;
use ON\Data\Definition\Registry;
use ON\DataIntegration\Behavior\FilesCollection;
use ON\DataIntegration\Behavior\FileUpload;
use ON\DataIntegration\BehaviorCompiler;
use ON\Storage\StorageEntry;
use ON\Storage\StorageExtension;
use ON\Storage\StorageManager;
use ON\Testing\Http\TestResponse;
use ON\Testing\Preset\RestApiPreset;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\UploadedFileInterface;

#[RequiresPhpExtension('pdo_sqlite')]
final class RestApiFileUploadTest extends TestCase
{
	private const ONE_BY_ONE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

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

	public function testMode1CrudReplaceClearDeleteRollbackAndBatchCreate(): void
	{
		$this->bootRestUploadApp(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
			$registry->collection('doc')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->validation('required')->end()
				->field('attachment', 'string')->nullable(true)->end();

			$hooks->collection('doc')
				->policy(AllowAllPolicy::class)
				->use(FileUpload::class, [
					'field' => 'attachment',
					'directory' => 'docs',
				]);
		});

		$storage = $this->testApp()->service(StorageManager::class);

		// Create with uploaded file
		$created = $this->sendMultipart('POST', '/items/doc', ['data' => '{"title":"First"}'], [
			'attachment' => $this->uploadedFile('v1.txt', 'hello-v1'),
		])->assertOk()->json('data');

		$key1 = $created['attachment'];
		$this->assertStringStartsWith('docs/', $key1);
		$this->assertSame('hello-v1', $storage->get($key1));

		// Sibling validation failure rolls back and removes newly staged file while preserving existing key1
		$this->sendMultipart('PATCH', '/items/doc/' . $created['id'], ['data' => '{"title":""}'], [
			'attachment' => $this->uploadedFile('bad.txt', 'should-rollback'),
		])->assertStatus(400);
		$this->assertSame([$key1], $this->storedFiles($storage));

		// Replace existing file -> key1 deleted post-commit
		$updated = $this->sendMultipart('PATCH', '/items/doc/' . $created['id'], ['data' => '{"title":"Updated"}'], [
			'attachment' => $this->uploadedFile('v2.txt', 'hello-v2'),
		])->assertOk()->json('data');
		$key2 = $updated['attachment'];
		$this->assertNotSame($key1, $key2);
		$this->assertFalse($storage->exists($key1));
		$this->assertSame('hello-v2', $storage->get($key2));

		// Clear with null -> deletes key2 post-commit
		$cleared = $this->patchJson('/items/doc/' . $created['id'], ['attachment' => null])
			->assertOk()
			->json('data');
		$this->assertNull($cleared['attachment']);
		$this->assertFalse($storage->exists($key2));

		// Batch create with per-item files
		$batch = $this->sendMultipart(
			'POST',
			'/items/doc',
			['data' => '[{"title":"Batch A"},{"title":"Batch B"}]'],
			[
				0 => ['attachment' => $this->uploadedFile('a.txt', 'body-a')],
				1 => ['attachment' => $this->uploadedFile('b.txt', 'body-b')],
			],
		);
		$batch->assertOk();
		$rows = $batch->json('data');
		$this->assertCount(2, $rows);
		$this->assertSame('body-a', $storage->get($rows[0]['attachment']));
		$this->assertSame('body-b', $storage->get($rows[1]['attachment']));

		// Hard delete cleans up stored file
		$this->delete('/items/doc/' . $rows[0]['id'])->assertNoContent();
		$this->assertFalse($storage->exists($rows[0]['attachment']));
		$this->assertTrue($storage->exists($rows[1]['attachment']));
	}

	public function testMode2MetadataColumnsWithImageDimensionsAndChecksum(): void
	{
		$this->bootRestUploadApp(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
			$registry->collection('banner')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('file', 'string')->nullable(true)->end();

			$hooks->collection('banner')
				->policy(AllowAllPolicy::class)
				->use(FileUpload::class, [
					'field' => 'file',
					'directory' => 'banners',
					'metadata' => [
						'filename' => 'filename',
						'mimeType' => 'mime',
						'size' => 'size',
						'disk' => 'disk',
						'title' => 'title',
						'extension' => 'ext',
						'checksum' => 'checksum',
						'width' => 'width',
						'height' => 'height',
					],
				]);
		});

		$pngBytes = base64_decode(self::ONE_BY_ONE_PNG_BASE64, true);
		$this->assertIsString($pngBytes);

		$created = $this->sendMultipart('POST', '/items/banner', [], [
			'file' => $this->uploadedFile('tiny.PNG', $pngBytes, 'image/png'),
		])->assertOk()->json('data');

		$this->assertSame('tiny.PNG', $created['filename']);
		$this->assertSame('image/png', $created['mime']);
		$this->assertSame(strlen($pngBytes), $created['size']);
		$this->assertSame('local', $created['disk']);
		$this->assertSame('tiny', $created['title']);
		$this->assertSame('png', $created['ext']);
		$this->assertSame(hash('sha256', $pngBytes), $created['checksum']);
		$this->assertSame(1, $created['width']);
		$this->assertSame(1, $created['height']);

		$storage = $this->testApp()->service(StorageManager::class);
		$oldKey = $created['file'];
		$this->assertSame($pngBytes, $storage->get($oldKey));

		// Replace with explicit human title and verify old key deletion
		$updated = $this->sendMultipart('PATCH', '/items/banner/' . $created['id'], [
			'data' => '{"title":"Custom Title"}',
		], [
			'file' => $this->uploadedFile('banner.txt', 'txt-banner', 'text/plain'),
		])->assertOk()->json('data');

		$this->assertSame('Custom Title', $updated['title']);
		$this->assertFalse($storage->exists($oldKey));
		$this->assertSame('txt-banner', $storage->get($updated['file']));
	}

	public function testMode3TargetCollectionFilesActionAndNestedUploads(): void
	{
		$this->bootRestUploadApp(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
			FilesCollection::define($registry, $hooks, policy: AllowAllPolicy::class);

			$registry->collection('article')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->validation('required')->end()
				->field('cover_id', 'int')->nullable(true)->end()
				->belongsTo('cover', 'files')->innerKey('cover_id')->outerKey('id')->end()
				->hasMany('photos', 'article_photo')->innerKey('id')->outerKey('article_id')->end();

			$hooks->collection('article')
				->policy(AllowAllPolicy::class)
				->use(FileUpload::class, [
					'field' => 'cover_id',
					'targetCollection' => 'files',
					'directory' => 'articles',
				]);

			$registry->collection('article_photo')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('article_id', 'int')->end()
				->field('file_id', 'int')->nullable(false)->end()
				->belongsTo('file', 'files')->innerKey('file_id')->outerKey('id')->end();

			$hooks->collection('article_photo')
				->policy(AllowAllPolicy::class)
				->use(FileUpload::class, [
					'field' => 'file_id',
					'targetCollection' => 'files',
					'directory' => 'article-photos',
				]);
		});

		$storage = $this->testApp()->service(StorageManager::class);

		// 1. Flat multipart POST /items/files (FilesAction maps `file` -> `filename_disk`)
		$flatFile = $this->sendMultipart('POST', '/items/files', ['title' => 'Hero Flat'], [
			'file' => $this->uploadedFile('hero.txt', 'flat-hero'),
		])->assertOk()->json('data');
		$this->assertSame('Hero Flat', $flatFile['title']);
		$this->assertSame('hero.txt', $flatFile['filename_download']);
		$this->assertSame('flat-hero', $storage->get($flatFile['filename_disk']));

		// 2. JSON-wrapped `data={...}` POST /items/files
		$dataFile = $this->sendMultipart('POST', '/items/files', ['data' => '{"title":"Hero Data"}'], [
			'file' => $this->uploadedFile('hero2.txt', 'data-hero'),
		])->assertOk()->json('data');
		$this->assertSame('Hero Data', $dataFile['title']);
		$this->assertSame('data-hero', $storage->get($dataFile['filename_disk']));

		// 3. Mode 3 article with root + nested upload & relation read-back
		$article = $this->sendMultipart('POST', '/items/article', [
			'data' => json_encode([
				'title' => 'Illustrated Story',
				'photos' => [
					['id' => null],
				],
			], JSON_THROW_ON_ERROR),
		], [
			'cover_id' => $this->uploadedFile('cover.txt', 'cover-bytes'),
			'photos' => [
				0 => ['file_id' => $this->uploadedFile('gallery.txt', 'gallery-bytes')],
			],
		])->assertOk()->json('data');

		$fetched = $this->getJson('/items/article/' . $article['id'] . '?fields=*,cover.*,photos.file.*')
			->assertOk()
			->json('data');

		$this->assertSame('cover.txt', $fetched['cover']['filename_download']);
		$this->assertSame('cover-bytes', $storage->get($fetched['cover']['filename_disk']));
		$this->assertSame('gallery.txt', $fetched['photos'][0]['file']['filename_download']);
		$this->assertSame('gallery-bytes', $storage->get($fetched['photos'][0]['file']['filename_disk']));

		// 4. Replace cover_id deletes old target row & old file
		$oldCoverId = $fetched['cover']['id'];
		$oldCoverKey = $fetched['cover']['filename_disk'];
		$this->sendMultipart('PATCH', '/items/article/' . $article['id'], ['data' => '{}'], [
			'cover_id' => $this->uploadedFile('cover-v2.txt', 'cover-v2-bytes'),
		])->assertOk();

		$this->assertFalse($storage->exists($oldCoverKey));
		$this->getJson('/items/files/' . $oldCoverId)->assertStatus(404);
	}

	public function testUnhandledUploadedFileReturns400ValidationError(): void
	{
		$this->bootRestUploadApp(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
			$registry->collection('plain')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->end()
				->field('attachment', 'string')->nullable(true)->end();

			$hooks->collection('plain')->policy(AllowAllPolicy::class);
		});

		$this->sendMultipart('POST', '/items/plain', ['data' => '{"title":"No Handler"}'], [
			'attachment' => $this->uploadedFile('test.txt', 'body'),
		])->assertStatus(400)
			->assertJsonPath('errors.0.extensions.code', 'VALIDATION_ERROR');
	}

	/**
	 * @param callable(Registry, Application, BehaviorCompiler): void $collections
	 */
	private function bootRestUploadApp(callable $collections): void
	{
		$storageDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-rest-upload-' . bin2hex(random_bytes(8));
		mkdir($storageDir, 0777, true);
		$this->tempDirs[] = $storageDir;

		$this->bootApp(static function (TestApplicationBuilder $builder) use ($storageDir, $collections): void {
			$builder->with(RestApiPreset::class)
				->withExtension(StorageExtension::class, [
					'disks' => [
						'local' => ['driver' => 'local', 'root' => $storageDir],
					],
				])
				->withCollections($collections);
		});
	}

	/**
	 * @param array<string, mixed> $parsedBody
	 * @param array<string, mixed> $uploadedFiles
	 */
	private function sendMultipart(string $method, string $uri, array $parsedBody, array $uploadedFiles): TestResponse
	{
		return $this->testApp()->request(
			$method,
			$uri,
			headers: ['Content-Type' => 'multipart/form-data; boundary=rest-upload'],
			parsedBody: $parsedBody,
			uploadedFiles: $uploadedFiles,
		);
	}

	private function uploadedFile(
		string $filename,
		string $contents,
		string $mediaType = 'text/plain',
	): UploadedFileInterface {
		return new UploadedFile(
			(new StreamFactory())->createStream($contents),
			strlen($contents),
			UPLOAD_ERR_OK,
			$filename,
			$mediaType,
		);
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
