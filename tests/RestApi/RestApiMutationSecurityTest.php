<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use DateTimeImmutable;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\Clock;
use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\DataIntegration\Behavior\FileUpload;
use ON\DataIntegration\Behavior\Upload\CollectionUploadStrategy;
use ON\FS\Path;
use ON\FS\PathRegistry;
use ON\RestApi\Middleware\RestMiddleware;
use ON\RestApi\Query\Parser\DirectusQueryParser;
use ON\RestApi\Query\QueryContext;
use ON\RestApi\Query\RestConditionTag;
use ON\Storage\Driver\LocalStorageDriver;
use ON\Storage\StorageConfig;
use ON\Storage\StorageManager;
use ON\Storage\UploadedFileStager;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tests\ON\RestApi\Support\PdoSqliteTestDatabase;
use Tests\ON\RestApi\Support\RestApiTestFixtures;

#[RequiresPhpExtension('pdo_sqlite')]
final class RestApiMutationSecurityTest extends TestCase
{
	use RestApiTestFixtures;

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

	public function testDeniedDeleteReportsErrorAndKeepsTheWholeBatch(): void
	{
		[$definitions, $database] = $this->assetFixtures();
		$definitions->collection('asset')->policy(ProtectAssetOneDeletePolicy::class);
		$registry = $this->buildRegistry($definitions);
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $database));
		$this->sendJson($middleware, 'POST', '/items/asset', ['title' => 'Second']);

		foreach ([['/items/asset/1', []], ['/items/asset', [2, 1]]] as [$path, $body]) {
			$response = $this->sendJson($middleware, 'DELETE', $path, $body);
			$this->assertSame(401, $response->getStatusCode());
			$this->assertSame('UNAUTHENTICATED', $this->bodyOf($response)['errors'][0]['extensions']['code']);
		}
		$list = $this->respond($middleware, new ServerRequest(uri: '/items/asset'));
		$this->assertEqualsCanonicalizing([1, 2], array_column($this->bodyOf($list)['data'], 'id'));
	}

	public function testNestedDateRulesValidateTheSubmittedFormat(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$definitions->collection('post')->field('created_at')->validation('date:Y-m-d');
		$registry = $this->buildRegistry($definitions);
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $this->createFullDatabase()));

		foreach (['2026-11-26' => 200, '2026-11-26T12:30:00+00:00' => 400] as $date => $status) {
			$response = $this->sendJson($middleware, 'POST', '/items/user', [
				'name' => 'Parent', 'posts' => [['title' => 'Child', 'created_at' => $date]],
			]);
			$this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
			if ($status === 400) {
				$this->assertSame('posts.0.created_at', $this->bodyOf($response)['errors'][0]['extensions']['field']);
			}
		}
	}

	public function testNestedCreateAcceptsARequiredForeignKeyFromItsParent(): void
	{
		[$definitions, $database] = $this->assetFixtures();
		$definitions->collection('attachment')->field('asset_id')->validation('required|integer');
		$registry = $this->buildRegistry($definitions);
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $database));

		$response = $this->sendJson($middleware, 'POST', '/items/asset', ['title' => 'Parent', 'attachments' => [['title' => 'Child']]]);
		$this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
		$children = $this->respond($middleware, new ServerRequest(uri: '/items/attachment'));
		$this->assertSame($this->bodyOf($response)['data']['id'], $this->bodyOf($children)['data'][0]['asset_id']);

		$invalidChild = $this->sendJson($middleware, 'POST', '/items/asset', [
			'title' => 'Another parent', 'attachments' => [['title' => null]],
		]);
		$this->assertSame(400, $invalidChild->getStatusCode());
		$this->assertSame('attachments.0.title', $this->bodyOf($invalidChild)['errors'][0]['extensions']['field']);

		$standalone = $this->sendJson($middleware, 'POST', '/items/attachment', ['title' => 'No parent']);
		$this->assertSame(400, $standalone->getStatusCode());
		$this->assertSame('asset_id', $this->bodyOf($standalone)['errors'][0]['extensions']['field']);
	}

	public function testInvalidGeneratedForeignKeyRollsBackTheBatchBeforeAfterCommit(): void
	{
		[$definitions, $database] = $this->assetFixtures();
		$definitions->collection('attachment')->field('asset_id')->validation('required|in:2');
		$recorder = new AfterCommitRecorderBehavior();
		$definitions->collection('asset')->use(AfterCommitRecorderBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [AfterCommitRecorderBehavior::class => $recorder]);
		$middleware = $this->createRestMiddleware(
			$registry,
			$this->createItems($registry, $database),
			services: [AfterCommitRecorderBehavior::class => $recorder],
		);

		$response = $this->sendJson($middleware, 'POST', '/items/asset', [
			['title' => 'Allowed parent', 'attachments' => [['title' => 'First child']]],
			['title' => 'Rejected parent', 'attachments' => [['title' => 'Second child']]],
		]);
		$this->assertSame(400, $response->getStatusCode(), (string) $response->getBody());
		$this->assertSame('attachments.0.asset_id', $this->bodyOf($response)['errors'][0]['extensions']['field']);
		$this->assertSame(0, $recorder->count);
		$parents = $this->respond($middleware, new ServerRequest(uri: '/items/asset'));
		$children = $this->respond($middleware, new ServerRequest(uri: '/items/attachment'));
		$this->assertSame([1], array_column($this->bodyOf($parents)['data'], 'id'));
		$this->assertSame([], $this->bodyOf($children)['data']);
	}

	public function testNestedRuleCanReferenceTheGeneratedParentKey(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$definitions->collection('post')->field('status')->validation('required_if:user_id,4');
		$registry = $this->buildRegistry($definitions);
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $this->createFullDatabase()));

		$response = $this->sendJson($middleware, 'POST', '/items/user', [
			'name' => 'Fourth user', 'posts' => [['title' => 'Child']],
		]);
		$this->assertSame(400, $response->getStatusCode());
		$this->assertSame('posts.0.status', $this->bodyOf($response)['errors'][0]['extensions']['field']);
	}

	public function testDeniedWritesDoNotRunFrameworkUploadOrPreconditionChecks(): void
	{
		[$definitions, $database] = $this->assetFixtures(withFileUpload: true);
		$definitions->collection('asset')->policy(DenyAssetWritesPolicy::class);
		$storage = $this->createStorageManager();
		$runtime = $this->createDataRuntime($database);
		$uploadServices = $this->fileUploadServices($runtime, $storage);
		$registry = $this->buildRegistry($definitions, services: $uploadServices);
		$middleware = $this->createRestMiddleware(
			$registry,
			$runtime,
			services: $uploadServices,
		);

		$upload = new UploadedFile((new StreamFactory())->createStream('document'), 8, UPLOAD_ERR_OK, 'document.txt');
		$request = (new ServerRequest(uri: '/items/asset', method: 'POST', headers: [
			'Content-Type' => 'multipart/form-data; boundary=sample',
		]))->withParsedBody(['data' => '{"title":"Document"}'])->withUploadedFiles(['file_id' => $upload]);
		$this->assertSame(401, $this->respond($middleware, $request)->getStatusCode());
		$this->assertSame([], $storage->listContents());

		$request = new ServerRequest(uri: '/items/asset/27', method: 'PATCH', headers: ['If-Match' => 'W/"previous"']);
		$this->assertSame(401, $this->respond($middleware, $request)->getStatusCode());
	}

	public function testRawMultipartPatchPreservesJsonFieldsAndUploadedFiles(): void
	{
		[$definitions, $database] = $this->assetFixtures(withFileUpload: true);
		$storage = $this->createStorageManager();
		$runtime = $this->createDataRuntime($database);
		$uploadServices = $this->fileUploadServices($runtime, $storage);
		$registry = $this->buildRegistry($definitions, services: $uploadServices);
		$middleware = $this->createRestMiddleware(
			$registry,
			$runtime,
			services: $uploadServices,
		);
		$multipart = "--sample\r\n"
			. "Content-Disposition: form-data; name=\"data\"\r\n\r\n"
			. "{\"title\":\"Updated\",\"id\":99}\r\n"
			. "--sample\r\n"
			. "Content-Disposition: form-data; name=\"file_id\"; filename=\"document.txt\"\r\n"
			. "Content-Type: text/plain\r\n\r\n"
			. "document\r\n--sample--\r\n";
		$request = (new ServerRequest(uri: '/items/asset/1', method: 'PATCH', headers: [
			'Content-Type' => 'multipart/form-data; boundary=sample',
		]))->withBody((new StreamFactory())->createStream($multipart));

		$response = $this->respond($middleware, $request);

		$this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
		$this->assertSame(['id' => 1, 'title' => 'Updated', 'file_id' => 1], $this->bodyOf($response)['data']);

		$diskKey = $database->pdo()->query('SELECT filename_disk FROM files WHERE id = 1')->fetchColumn();
		$this->assertIsString($diskKey);
		$this->assertSame('document', $storage->get($diskKey));
	}

	public function testStandaloneMiddlewareChecksItsPathAndDoesNotReadGetBodies(): void
	{
		[$registry, $database] = $this->assetFixtures();
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $database));
		$foreign = new ServerRequest(uri: '/items-archive/asset', method: 'GET');
		$this->assertSame(404, $this->respond($middleware, $foreign)->getStatusCode());

		$request = (new ServerRequest(uri: '/items/asset/1', method: 'GET'))
			->withBody((new StreamFactory())->createStream('unused'));
		$this->assertSame(200, $this->respond($middleware, $request)->getStatusCode());

		$mounted = $this->createRestMiddleware(
			$registry,
			$this->createItems($registry, $database),
			['endpointUri' => '/asset', 'pathPrefixStripped' => true],
		);
		$this->assertSame(200, $this->respond($mounted, new ServerRequest(uri: '/asset/1'))->getStatusCode());
	}

	public function testNestedCreatesValidateAndExposePersistedKeyToAfterCommit(): void
	{
		[$definitions, $database] = $this->assetFixtures();
		$recorder = new AfterCommitRecorderBehavior();
		$definitions->collection('attachment')->use(AfterCommitRecorderBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [AfterCommitRecorderBehavior::class => $recorder]);
		$middleware = $this->createRestMiddleware(
			$registry,
			$this->createItems($registry, $database),
			services: [AfterCommitRecorderBehavior::class => $recorder],
		);

		$invalid = $this->sendJson($middleware, 'POST', '/items/asset', ['title' => 'Owner', 'attachments' => [['title' => '']]]);
		$this->assertSame(400, $invalid->getStatusCode(), (string) $invalid->getBody());
		$this->assertSame('attachments.0.title', $this->bodyOf($invalid)['errors'][0]['extensions']['field']);
		$this->assertSame([], $recorder->writes);

		$valid = $this->sendJson($middleware, 'POST', '/items/asset', [
			'title' => 'Owner',
			'attachments' => [['title' => 'Attachment']],
		]);
		$this->assertSame(200, $valid->getStatusCode(), (string) $valid->getBody());
		$this->assertCount(1, $recorder->writes);
		$this->assertSame(1, $recorder->writes[0]->getKey()?->getValue());
		$this->assertSame('Attachment', $recorder->writes[0]->values['title']);

		$partial = $this->sendJson($middleware, 'PATCH', '/items/asset/2', ['attachments' => [['id' => 1]]]);
		$this->assertSame(200, $partial->getStatusCode(), (string) $partial->getBody());
	}

	public function testTransformReceivesTypedValuesBeforeFlush(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$database = $this->createFullDatabase();
		$observer = new TypedCreatedAtObserverBehavior();
		$definitions->collection('post')->use(TypedCreatedAtObserverBehavior::class);
		$registry = $this->buildRegistry($definitions, services: [TypedCreatedAtObserverBehavior::class => $observer]);
		$middleware = $this->createRestMiddleware(
			$registry,
			$this->createItems($registry, $database),
			services: [TypedCreatedAtObserverBehavior::class => $observer],
		);

		$response = $this->sendJson($middleware, 'POST', '/items/post', [
			'user_id' => 1,
			'title' => 'Typed value',
			'created_at' => '2025-05-03T17:30:00+00:00',
		]);

		$this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
		$this->assertInstanceOf(DateTimeImmutable::class, $observer->seenCreatedAt);
	}

	public function testBatchLimitsAndElementTypesAreCheckedBeforeWrites(): void
	{
		[$registry, $database] = $this->assetFixtures();
		$middleware = $this->createRestMiddleware(
			$registry,
			$this->createItems($registry, $database),
			['endpointUri' => '/items', 'maxBatchSize' => 2],
		);
		$cases = [
			['POST', [['title' => 'First'], 'not an item'], 'INVALID_PAYLOAD'],
			['PATCH', [['id' => 1], 'not an item'], 'INVALID_PAYLOAD'],
			['DELETE', [true], 'INVALID_PRIMARY_KEY'],
			['POST', [['title' => 'First'], ['title' => 'Second'], ['title' => 'Third']], 'BATCH_LIMIT_EXCEEDED'],
		];
		foreach ($cases as [$method, $payload, $code]) {
			$response = $this->sendJson($middleware, $method, '/items/asset', $payload);
			$this->assertSame(400, $response->getStatusCode(), (string) $response->getBody());
			$this->assertSame($code, $this->bodyOf($response)['errors'][0]['extensions']['code']);
		}

		$response = $this->respond($middleware, new ServerRequest(uri: '/items/asset'));
		$this->assertSame([1], array_column($this->bodyOf($response)['data'], 'id'));
	}

	public function testDuplicateDatabaseConstraintBecomesConflict(): void
	{
		[$registry, $database] = $this->assetFixtures();
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $database));

		$response = $this->sendJson($middleware, 'POST', '/items/asset', ['title' => 'Original']);

		$this->assertSame(409, $response->getStatusCode(), (string) $response->getBody());
		$error = $this->bodyOf($response)['errors'][0];
		$this->assertSame('DUPLICATE', $error['extensions']['code']);
		$this->assertSame('title', $error['extensions']['field']);
	}

	public function testMalformedCompositeKeyIsABadRequest(): void
	{
		$definitions = new Definitions();
		$definitions->collection('asset')
			->primaryKey('account_id', 'id')
			->field('account_id', 'int')->end()
			->field('id', 'int')->end()
			->end();
		$registry = $this->buildRegistry($definitions);
		$database = new PdoSqliteTestDatabase();
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $database));

		$response = $this->respond($middleware, new ServerRequest(uri: '/items/asset/incomplete'));
		$this->assertSame(400, $response->getStatusCode());
		$this->assertSame('INVALID_PRIMARY_KEY', $this->bodyOf($response)['errors'][0]['extensions']['code']);
	}

	public function testListTotalCountPreservesPolicyScopeAndNestedAliasesKeepTheirParents(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$database = $this->createFullDatabase();
		$definitions->collection('user')->policy(FirstTwoUsersPolicy::class);
		$registry = $this->buildRegistry($definitions);
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $database));
		$request = (new ServerRequest(uri: '/items/user'))->withQueryParams([
			'fields' => 'id,articles.id,articles.replies.id',
			'alias' => ['articles' => 'posts', 'articles.replies' => 'comments'],
			'filter' => ['id' => ['_eq' => 1]],
			'meta' => 'total_count,filter_count',
		]);

		$response = $this->respond($middleware, $request);
		$this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
		$body = $this->bodyOf($response);
		$this->assertSame(['total_count' => 2, 'filter_count' => 1], $body['meta']);
		$this->assertSame([1], array_column($body['data'], 'id'));
		$this->assertNotEmpty($body['data'][0]['articles']);
		$articles = $body['data'][0]['articles'];
		$this->assertArrayHasKey('replies', $articles[0]);
		$this->assertArrayNotHasKey('comments', $articles[0]);

		$item = $request->withUri($request->getUri()->withPath('/items/user/1'));
		$single = $this->respond($middleware, $item);
		$this->assertSame(200, $single->getStatusCode(), (string) $single->getBody());
		$this->assertSame($articles, $this->bodyOf($single)['data']['articles']);
	}

	public function testListTotalCountPreservesPolicyScopeWithRelationExistsFilter(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$database = $this->createFullDatabase();
		$definitions->collection('user')->policy(FirstTwoUsersPolicy::class);
		$registry = $this->buildRegistry($definitions);
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $database));
		$request = (new ServerRequest(uri: '/items/user'))->withQueryParams([
			'filter' => ['posts.tags.name' => ['_eq' => 'PHP']],
			'meta' => 'total_count,filter_count',
		]);

		$response = $this->respond($middleware, $request);
		$this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
		$body = $this->bodyOf($response);
		$this->assertSame(['total_count' => 2, 'filter_count' => 1], $body['meta']);
		$this->assertSame([1], array_column($body['data'], 'id'));
	}

	public function testListTotalCountPreservesBehaviorScopeWithSearchAndParserTagsDeepConditions(): void
	{
		$definitions = new Definitions();
		$this->createFullSchema($definitions);
		$database = $this->createFullDatabase();
		$definitions->collection('user')->use(FirstTwoUsersScopeBehavior::class);
		$registry = $this->buildRegistry($definitions);

		$runtime = $this->createDataRuntime($database);
		$middleware = $this->createRestMiddleware($registry, $this->createItems($registry, $database));
		$request = (new ServerRequest(uri: '/items/user'))->withQueryParams([
			'search' => 'John',
			'meta' => 'total_count,filter_count',
		]);

		$response = $this->respond($middleware, $request);
		$this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
		$body = $this->bodyOf($response);
		$this->assertSame(['total_count' => 2, 'filter_count' => 1], $body['meta']);
		$this->assertSame([1], array_column($body['data'], 'id'));

		$parser = new DirectusQueryParser($runtime);
		$parsed = $parser->parse(
			$registry->getCollection('user'),
			[
				'fields' => ['id', 'posts.id'],
				'filter' => ['name' => ['_eq' => 'John']],
				'search' => 'test',
				'deep' => [
					'posts' => [
						'_filter' => ['status' => ['_eq' => 'published']],
						'_search' => 'PHP',
					],
				],
			],
			new QueryContext(),
		);

		$this->assertTrue($parsed->hasConditionPrefix(RestConditionTag::REQUEST));
		$this->assertTrue($parsed->hasConditionTag(RestConditionTag::FILTER));
		$this->assertTrue($parsed->hasConditionTag(RestConditionTag::SEARCH));

		$posts = $parsed->relation('posts');
		$this->assertTrue($posts->hasConditionPrefix(RestConditionTag::REQUEST));
		$this->assertTrue($posts->hasConditionTag(RestConditionTag::FILTER));
		$this->assertTrue($posts->hasConditionTag(RestConditionTag::SEARCH));

		$posts->withoutConditionPrefix(RestConditionTag::REQUEST);
		$this->assertSame([], $posts->getConditions());
	}

	private function assetFixtures(bool $withFileUpload = false): array
	{
		$definitions = new Definitions();
		if ($withFileUpload) {
			$definitions->collection('files')
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('storage', 'string')->maxLength(64)->nullable(false)->end()
				->field('filename_disk', 'string')->maxLength(255)->nullable(false)->end()
				->field('filename_download', 'string')->maxLength(255)->nullable(true)->end()
				->field('title', 'string')->maxLength(255)->nullable(true)->end()
				->field('type', 'string')->maxLength(128)->nullable(true)->end()
				->field('filesize', 'int')->nullable(true)->end()
				->field('uploaded_on', 'datetime')->nullable(true)->end();
		}
		$asset = $definitions->collection('asset')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('file_id', 'int')->nullable(true)->end()
			->hasMany('attachments', 'attachment')->innerKey('id')->outerKey('asset_id')->end();
		if ($withFileUpload) {
			$asset->use(FileUpload::class, [
				'field' => 'file_id',
				'targetCollection' => 'files',
			]);
		}
		$definitions->collection('attachment')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('asset_id', 'int')->end()
			->field('title', 'string')->validation('required')->end()
			->end();

		$tables = [
			'asset' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'title' => 'TEXT NOT NULL UNIQUE', 'file_id' => 'INTEGER'],
				'rows' => [['id' => 1, 'title' => 'Original', 'file_id' => null]],
			],
			'attachment' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'asset_id' => 'INTEGER NOT NULL', 'title' => 'TEXT NOT NULL'],
				'rows' => [],
			],
		];
		if ($withFileUpload) {
			$tables['files'] = [
				'columns' => [
					'id' => 'INTEGER PRIMARY KEY',
					'storage' => 'TEXT NOT NULL',
					'filename_disk' => 'TEXT NOT NULL',
					'filename_download' => 'TEXT',
					'title' => 'TEXT',
					'type' => 'TEXT',
					'filesize' => 'INTEGER',
					'uploaded_on' => 'TEXT',
				],
				'rows' => [],
			];
		}

		$database = new PdoSqliteTestDatabase($tables);

		return [$definitions, $database];
	}

	private function createStorageManager(): StorageManager
	{
		$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-security-storage-' . bin2hex(random_bytes(8));
		$this->tempDirs[] = $dir;
		$config = (new StorageConfig())->addDisk('local', new LocalStorageDriver(Path::from($dir)));

		return new StorageManager($config, new PathRegistry(['project' => $dir]));
	}

	/**
	 * @return array<string, object>
	 */
	private function fileUploadServices(DataRuntime $runtime, StorageManager $storage): array
	{
		$runtimeProvider = new DataRuntimeProvider(static fn (): DataRuntime => $runtime);
		$stager = new UploadedFileStager($storage);
		$strategyContainer = $this->createServiceContainer([
			CollectionUploadStrategy::class => new CollectionUploadStrategy($storage, $runtimeProvider),
		]);

		return [
			FileUpload::class => new FileUpload($stager, $runtimeProvider, new Clock(), $strategyContainer),
		];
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

	private function respond(RestMiddleware $middleware, ServerRequestInterface $request): ResponseInterface
	{
		return $middleware->process($request, new class () implements RequestHandlerInterface {
			public function handle(ServerRequestInterface $request): ResponseInterface
			{
				return new JsonResponse(['miss' => true], 404);
			}
		});
	}

	private function sendJson(RestMiddleware $middleware, string $method, string $path, array $data): ResponseInterface
	{
		$request = (new ServerRequest(uri: $path, method: $method))
			->withBody((new StreamFactory())->createStream(json_encode($data, JSON_THROW_ON_ERROR)));

		return $this->respond($middleware, $request);
	}

	private function bodyOf(ResponseInterface $response): array
	{
		return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
	}
}

final class ProtectAssetOneDeletePolicy extends AbstractPolicy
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

	public function update(OperationContext $context): bool
	{
		return true;
	}

	public function delete(OperationContext $context): bool
	{
		return (int) $context->key?->getValue() !== 1;
	}
}

final class DenyAssetWritesPolicy extends AbstractPolicy
{
	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function delete(OperationContext $context): bool
	{
		return true;
	}
}

final class FirstTwoUsersPolicy extends AbstractPolicy
{
	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('first_two', static fn (FieldSourceInterface $row) => x()->lte($row->field('id'), 2));
	}
}

final class FirstTwoUsersScopeBehavior extends Behavior
{
	public function scope(mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		return new Scope('first_two', static fn (FieldSourceInterface $row) => x()->lte($row->field('id'), 2));
	}
}

final class AfterCommitRecorderBehavior extends Behavior
{
	public int $count = 0;

	/** @var list<ExecutedWrite> */
	public array $writes = [];

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		++$this->count;
		$this->writes[] = $write;
	}
}

final class TypedCreatedAtObserverBehavior extends Behavior
{
	public mixed $seenCreatedAt = null;

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$this->seenCreatedAt = $draft->get($id)->values['created_at'] ?? null;
	}
}
