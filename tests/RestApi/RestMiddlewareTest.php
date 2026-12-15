<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use BadMethodCallException;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\ServerRequest;
use ON\Application;
use ON\Auth\AbstractPolicy;
use ON\Auth\AllowAllPolicy;
use ON\Auth\User\StandardUser;
use ON\Config\ConfigExtension;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\StorageType;
use ON\DataIntegration\BehaviorCompiler;
use ON\DataIntegration\Mapper\DataMapperConfig;
use ON\DataIntegration\OperationContext;
use ON\Event\EventsExtension;
use ON\RestApi\Action\RestActionRouter;
use ON\RestApi\Event\FileUpload;
use ON\RestApi\Middleware\RestMiddleware;
use ON\Testing\Http\TestResponse;
use ON\Testing\Preset\RestApiPreset;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Tests\ON\RestApi\Support\UploadPassthroughFieldType;

#[RequiresPhpExtension('pdo_sqlite')]
final class RestMiddlewareTest extends TestCase
{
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
			'attachments' => [['file_id' => $this->createUploadedFile('test.txt', 'text/plain')]],
		])->assertOk()->assertJsonPath('data.title', 'Asset');

		$row = $this->testApp()->pdo()->query('SELECT asset_id, title, file_id FROM attachment')->fetch(PDO::FETCH_ASSOC);
		$this->assertNotFalse($row);
		$this->assertSame(1, (int) $row['asset_id']);
		$this->assertSame('Attachment one', $row['title']);
		$this->assertSame(501, (int) $row['file_id']);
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
			'attachments' => [1 => ['file_id' => $this->createUploadedFile('test.txt', 'text/plain')]],
		])->assertOk()->assertJsonPath('data.title', 'Updated asset');

		$fileId = $this->testApp()->pdo()->query("SELECT file_id FROM attachment WHERE title = 'New attachment'")->fetchColumn();
		$this->assertSame(501, (int) $fileId);
	}

	public function testDirectusFilesEndpointCreatesFileRecordAndDispatchesUploadEvent(): void
	{
		$uploads = [];
		$this->bootRestApp(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
			$registry->collection('directus_files')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->nullable(true)->end()
				->field('file', 'upload')->dataType(StorageType::int())->end();
			$hooks->collection('directus_files')->policy(AllowAllPolicy::class);
		});

		/** @var EventsExtension $events */
		$events = $this->testApp()->app()->ext(EventsExtension::class);
		$events->registerListener('restapi.file.upload', static function (FileUpload $event) use (&$uploads): void {
			$uploads[] = [
				'collection' => $event->getCollection()->getName(),
				'field' => $event->getFieldName(),
				'filename' => $event->getFile()->getClientFilename(),
			];
			$event->setStoredValue(501);
		});

		$this->sendMultipart('POST', '/items/files', ['title' => 'Uploaded file'], [
			'file' => $this->createUploadedFile('photo.jpg', 'image/jpeg'),
		])->assertOk()
			->assertJsonPath('data.title', 'Uploaded file')
			->assertJsonPath('data.file', 501);

		$this->assertSame([[
			'collection' => 'directus_files',
			'field' => 'file',
			'filename' => 'photo.jpg',
		]], $uploads);
		$row = $this->testApp()->pdo()->query('SELECT title, file FROM directus_files')->fetch(PDO::FETCH_ASSOC);
		$this->assertNotFalse($row);
		$this->assertSame('Uploaded file', $row['title']);
		$this->assertSame(501, (int) $row['file']);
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
		$this->bootApp(static function (TestApplicationBuilder $builder) use ($collections): void {
			$builder->with(RestApiPreset::class)
				->withCollections($collections)
				->withConfig(static function (ConfigExtension $config): void {
					$config->get(DataMapperConfig::class)->register(UploadPassthroughFieldType::class);
				});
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
			$hooks->collection('attachment')->policy(CoveredAttachmentPolicy::class);
			if ($uploadRequired !== null) {
				$attachment->field('file_id', 'upload')->dataType(StorageType::int())->nullable(! $uploadRequired);
			}
		});

		if ($uploadRequired !== null) {
			/** @var EventsExtension $events */
			$events = $this->testApp()->app()->ext(EventsExtension::class);
			$events->registerListener('restapi.file.upload', static function (FileUpload $event): void {
				$event->setStoredValue(501);
			});
		}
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

	private function createUploadedFile(string $filename, string $mediaType): UploadedFileInterface
	{
		return new class ($filename, $mediaType) implements UploadedFileInterface {
			public function __construct(private string $filename, private string $mediaType)
			{
			}

			public function getStream(): StreamInterface
			{
				throw new BadMethodCallException('Not needed for this test.');
			}

			public function moveTo($targetPath): void
			{
			}

			public function getSize(): ?int
			{
				return null;
			}

			public function getError(): int
			{
				return UPLOAD_ERR_OK;
			}

			public function getClientFilename(): ?string
			{
				return $this->filename;
			}

			public function getClientMediaType(): ?string
			{
				return $this->mediaType;
			}
		};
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
