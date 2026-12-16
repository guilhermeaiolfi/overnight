<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use DateTimeImmutable;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ON\Application;
use ON\Auth\AbstractPolicy;
use ON\Auth\AllowAllPolicy;
use ON\Auth\User\StandardUser;
use ON\Data\Definition\Registry;
use ON\DataIntegration\Behavior\FileUpload;
use ON\DataIntegration\BehaviorCompiler;
use ON\DataIntegration\OperationContext;
use ON\RestApi\Action\RestActionRouter;
use ON\RestApi\Middleware\RestMiddleware;
use ON\Storage\StorageExtension;
use ON\Storage\StorageManager;
use ON\Testing\Http\TestResponse;
use ON\Testing\Preset\RestApiPreset;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

#[RequiresPhpExtension('pdo_sqlite')]
final class RestMiddlewareTest extends TestCase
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

	public function testListFieldsCanComeFromUriQueryString(): void
	{
		$this->bootRestApp(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
			$registry->collection('user')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('name', 'string')->end()
				->field('email', 'string')->end()
				->field('password', 'string')->hidden(true)->end();
			$hooks->collection('user')->policy(AllowAllPolicy::class);
		});
		$this->fixtures()->create('user', ['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'fixture-password']);

		$this->getJson('/items/user?fields=id,name')->assertOk()
			->assertExactJson(['data' => [['id' => 1, 'name' => 'Ada']]]);
	}

	public function testMultipartNestedUploadedFilesArePassedToDirectusAction(): void
	{
		$this->bootAssetApp(uploadRequired: false);

		$this->sendMultipart('POST', '/items/asset', [
			'title' => 'Asset',
			'attachments' => [['title' => 'Attachment one']],
		], [
			'attachments' => [['file_id' => $this->createUploadedFile('test.txt', 'text/plain', 'nested content')]],
		])->assertOk()->assertJsonPath('data.title', 'Asset');

		$row = $this->testApp()->pdo()->query('SELECT asset_id, title, file_id FROM attachment')->fetch(PDO::FETCH_ASSOC);
		$this->assertNotFalse($row);
		$this->assertSame(1, (int) $row['asset_id']);
		$this->assertSame('Attachment one', $row['title']);
		$fileRow = $this->testApp()->pdo()->query('SELECT storage, filename_disk, filename_download FROM files WHERE id = ' . (int) $row['file_id'])->fetch(PDO::FETCH_ASSOC);
		$this->assertNotFalse($fileRow);
		$this->assertSame('test.txt', $fileRow['filename_download']);
		$this->assertSame('nested content', $this->testApp()->service(StorageManager::class)->get($fileRow['filename_disk']));
	}

	public function testRootPolicyCoversNestedCreateOperations(): void
	{
		$this->bootAssetApp();

		$this->postJson('/items/asset', [
			'title' => 'Asset',
			'attachments' => [['title' => 'Attachment one']],
		])->assertOk()->assertJsonPath('data.title', 'Asset');

		$this->assertSame('Attachment one', $this->testApp()->pdo()->query('SELECT title FROM attachment')->fetchColumn());
	}

	public function testMultipartNestedUploadedFilesArePassedToDirectusUpdateAction(): void
	{
		$this->bootAssetApp(uploadRequired: true);
		$this->fixtures()->seed([
			'files' => [[
				'id' => 100,
				'storage' => 'local',
				'filename_disk' => 'existing.txt',
				'filename_download' => 'existing.txt',
				'title' => 'existing',
				'type' => 'text/plain',
				'filesize' => 8,
				'uploaded_on' => new DateTimeImmutable('2026-01-01 00:00:00'),
			]],
			'asset' => [['id' => 1, 'title' => 'Existing asset']],
			'attachment' => [['id' => 10, 'asset_id' => 1, 'title' => 'Existing attachment', 'file_id' => 100]],
		]);

		$this->sendMultipart('PATCH', '/items/asset/1', [
			'title' => 'Updated asset',
			'attachments' => [
				['id' => 10, 'title' => 'Existing attachment'],
				['title' => 'New attachment'],
			],
		], [
			'attachments' => [1 => ['file_id' => $this->createUploadedFile('test.txt', 'text/plain', 'updated upload')]],
		])->assertOk()->assertJsonPath('data.title', 'Updated asset');

		$fileId = $this->testApp()->pdo()->query("SELECT file_id FROM attachment WHERE title = 'New attachment'")->fetchColumn();
		$this->assertGreaterThan(100, (int) $fileId);
		$diskKey = $this->testApp()->pdo()->query('SELECT filename_disk FROM files WHERE id = ' . (int) $fileId)->fetchColumn();
		$this->assertSame('updated upload', $this->testApp()->service(StorageManager::class)->get((string) $diskKey));
	}

	public function testDirectusFilesEndpointStoresFileAndPopulatesMetadata(): void
	{
		$this->bootRestApp(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
			$registry->collection('files')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('storage', 'string')->maxLength(64)->nullable(false)->end()
				->field('filename_disk', 'string')->maxLength(255)->nullable(false)->end()
				->field('filename_download', 'string')->maxLength(255)->nullable(true)->end()
				->field('title', 'string')->maxLength(255)->nullable(true)->end()
				->field('type', 'string')->maxLength(128)->nullable(true)->end()
				->field('filesize', 'int')->nullable(true)->end()
				->field('uploaded_on', 'datetime')->nullable(true)->end();

			$hooks->collection('files')
				->policy(AllowAllPolicy::class)
				->use(FileUpload::class, [
					'field' => 'filename_disk',
					'metadata' => [
						'disk' => 'storage',
						'filename' => 'filename_download',
						'title' => 'title',
						'mimeType' => 'type',
						'size' => 'filesize',
						'uploadedAt' => 'uploaded_on',
					],
				]);
		});

		$res = $this->sendMultipart('POST', '/items/files', ['title' => 'Uploaded file'], [
			'file' => $this->createUploadedFile('photo.jpg', 'image/jpeg', 'jpeg-payload'),
		])->assertOk()
			->assertJsonPath('data.title', 'Uploaded file')
			->assertJsonPath('data.filename_download', 'photo.jpg')
			->assertJsonPath('data.storage', 'local')
			->assertJsonPath('data.filesize', 12);

		$diskKey = $res->json('data.filename_disk');
		$this->assertIsString($diskKey);
		$this->assertSame('jpeg-payload', $this->testApp()->service(StorageManager::class)->get($diskKey));
	}

	public function testDeniedPolicyReturnsUnauthenticatedForGuestsAndForbiddenForUsers(): void
	{
		$this->bootRestApp(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
			$registry->collection('asset')
				->primaryKey('id')
				->field('id', 'int')->end()
				->field('title', 'string')->nullable(true)->end();
			$hooks->collection('asset')->policy(DenyAssetCreatePolicy::class);
		});

		$this->postJson('/items/asset', ['title' => 'Blocked asset'])
			->assertUnauthorized()
			->assertJsonPath('errors.0.extensions.code', 'UNAUTHENTICATED');

		$this->actingAs(new StandardUser('user-1'));
		$this->postJson('/items/asset', ['title' => 'Blocked asset'])
			->assertForbidden()
			->assertJsonPath('errors.0.extensions.code', 'FORBIDDEN');
	}

	public function testUnexpectedExceptionsOnlyExposeDetailsInDebugMode(): void
	{
		foreach ([false, true] as $debug) {
			$middleware = new RestMiddleware(
				new RestActionRouter([
					['name' => 'boom', 'methods' => ['POST'], 'path' => 'asset', 'action' => 'boom'],
				]),
				static function (): never {
					throw new RuntimeException('Boom failure');
				},
				['endpointUri' => '/items', 'debug' => $debug],
			);

			$response = $middleware->process(
				new ServerRequest(uri: '/items/asset', method: 'POST'),
				new class () implements RequestHandlerInterface {
					public function handle(ServerRequestInterface $request): ResponseInterface
					{
						return new JsonResponse(['miss' => true]);
					}
				}
			);

			$error = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['errors'][0];
			$this->assertSame(500, $response->getStatusCode());
			$this->assertSame($debug ? 'Boom failure' : 'Internal server error.', $error['message']);
			$this->assertSame($debug ? RuntimeException::class : null, $error['extensions']['exception'] ?? null);
			$this->assertSame($debug, isset($error['extensions']['trace']));
		}
	}

	public function testActivationCallbackRunsBeforeMatchedRestRequest(): void
	{
		$activations = 0;
		$middleware = new RestMiddleware(
			new RestActionRouter([
				['name' => 'ok', 'methods' => ['GET'], 'path' => 'asset', 'action' => 'ok'],
			]),
			static function (): array {
				return ['ok' => true];
			},
			['endpointUri' => '/items'],
			null,
			static function () use (&$activations): void {
				$activations++;
			}
		);

		$response = $middleware->process(
			new ServerRequest(uri: '/items/asset', method: 'GET'),
			new class () implements RequestHandlerInterface {
				public function handle(ServerRequestInterface $request): ResponseInterface
				{
					return new JsonResponse(['miss' => true]);
				}
			}
		);

		$response->getBody()->rewind();
		$body = json_decode((string) $response->getBody(), true);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame(['ok' => true], $body);
		$this->assertSame(1, $activations);
	}

	private function bootRestApp(callable $collections): void
	{
		$storageDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-rest-mw-' . bin2hex(random_bytes(8));
		$this->tempDirs[] = $storageDir;

		$this->bootApp(static function (TestApplicationBuilder $builder) use ($collections, $storageDir): void {
			$builder->with(RestApiPreset::class)
				->withExtension(StorageExtension::class, [
					'disks' => [
						'local' => ['driver' => 'local', 'root' => $storageDir],
					],
				])
				->withCollections($collections);
		});
	}

	private function bootAssetApp(?bool $uploadRequired = null): void
	{
		$this->bootRestApp(static function (Registry $registry, Application $app, BehaviorCompiler $hooks) use ($uploadRequired): void {
			$registry->collection('asset')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->nullable(true)->end()
				->hasMany('attachments', 'attachment')->innerKey('id')->outerKey('asset_id')->end();
			$attachment = $registry->collection('attachment')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('asset_id', 'int')->end()
				->field('title', 'string')->nullable(true)->end();

			$hooks->collection('asset')->policy(CoveredAssetPolicy::class);
			$attachmentHooks = $hooks->collection('attachment')->policy(CoveredAttachmentPolicy::class);
			if ($uploadRequired !== null) {
				$attachment->field('file_id', 'int')->nullable(! $uploadRequired);
				$attachmentHooks->use(FileUpload::class, [
					'field' => 'file_id',
					'targetCollection' => 'files',
					'createTarget' => true,
					'targetPolicy' => AllowAllPolicy::class,
				]);
			}
		});
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $files
	 */
	private function sendMultipart(string $method, string $uri, array $payload, array $files): TestResponse
	{
		return $this->testApp()->request(
			$method,
			$uri,
			headers: ['Content-Type' => 'multipart/form-data; boundary=test'],
			parsedBody: ['data' => json_encode($payload, JSON_THROW_ON_ERROR)],
			uploadedFiles: $files,
		);
	}

	private function createUploadedFile(string $filename, string $mediaType, string $contents = 'file-bytes'): UploadedFileInterface
	{
		return new UploadedFile(
			(new StreamFactory())->createStream($contents),
			strlen($contents),
			UPLOAD_ERR_OK,
			$filename,
			$mediaType,
		);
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

final class DenyAssetCreatePolicy extends AbstractPolicy
{
}

final class CoveredAssetPolicy extends AbstractPolicy
{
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

	public function covers(OperationContext $context): array
	{
		return ['attachments'];
	}
}

final class CoveredAttachmentPolicy extends AbstractPolicy
{
	public function update(OperationContext $context): bool
	{
		return $context->parent?->collection->getName() === 'asset' && $context->relation === 'attachments';
	}
}
