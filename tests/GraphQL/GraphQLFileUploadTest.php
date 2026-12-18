<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL;

use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\WrappingType;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ON\Application;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\StorageType;
use ON\Data\Policy\AllowAllPolicy;
use ON\DataIntegration\Behavior\FileUpload;
use ON\GraphQL\CachedGraphQLRegistryGenerator;
use ON\GraphQL\GraphQLRegistryGenerator;
use ON\GraphQL\Type\UploadType;
use ON\Storage\StorageEntry;
use ON\Storage\StorageExtension;
use ON\Storage\StorageManager;
use ON\Testing\Http\TestResponse;
use ON\Testing\Preset\GraphQLPreset;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\UploadedFileInterface;

#[RequiresPhpExtension('pdo_sqlite')]
final class GraphQLFileUploadTest extends TestCase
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

	public function testUploadTypeIsInputOnlyAcrossMetadataAndLegacyTypesAndSchemaIsValid(): void
	{
		$definitions = new Definitions();
		$definitions->collection('doc')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('folder_id', 'int')->nullable(true)->end()
			->field('cover', 'string')->nullable(true)->filterable(true)->metadata('upload', true)->end()
			->field('asset_id', 'int')->nullable(true)->filterable(true)->metadata('upload', true)->end();

		$definitions->collection('folder')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->hasMany('docs', 'doc')->innerKey('id')->outerKey('folder_id')->end();

		$definitions->collection('override')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('avatar', 'string')->nullable(true)->filterable(true)->metadata('gql::inputType', 'Upload')->end()
			->field('badge', 'string')->nullable(true)->metadata('gql::inputType', 'ID')->end();

		$definitions->collection('legacy')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('doc_upload', 'upload')->nullable(true)->filterable(true)->end()
			->field('int_upload', 'file')->dataType(StorageType::int())->nullable(false)->filterable(true)->end()
			->field('uuid_upload', 'image')->dataType(StorageType::uuid())->nullable(true)->filterable(true)->end();

		$schema = (new GraphQLRegistryGenerator($definitions->build()))->generate();
		$schema->assertValid();

		$docType = $schema->getType('Doc');
		$docInput = $schema->getType('DocInput');
		$docUpdateInput = $schema->getType('DocUpdateInput');
		$docNestedInput = $schema->getType('DocNestedInput');
		$this->assertInstanceOf(ObjectType::class, $docType);
		$this->assertInstanceOf(InputObjectType::class, $docInput);
		$this->assertInstanceOf(InputObjectType::class, $docUpdateInput);
		$this->assertInstanceOf(InputObjectType::class, $docNestedInput);

		// Output & query filter args use stored scalar types, never UploadType
		$this->assertSame('String', $docType->getField('cover')->getType()->name);
		$this->assertSame('Int', $docType->getField('asset_id')->getType()->name);
		foreach ([$docInput, $docUpdateInput, $docNestedInput] as $inputType) {
			$this->assertInstanceOf(UploadType::class, $inputType->getField('cover')->getType());
			$this->assertInstanceOf(UploadType::class, $inputType->getField('asset_id')->getType());
		}

		$overrideOut = $schema->getType('Override');
		$overrideIn = $schema->getType('OverrideInput');
		$this->assertInstanceOf(ObjectType::class, $overrideOut);
		$this->assertInstanceOf(InputObjectType::class, $overrideIn);
		$this->assertSame('String', $overrideOut->getField('avatar')->getType()->name);
		$this->assertInstanceOf(UploadType::class, $overrideIn->getField('avatar')->getType());
		$this->assertSame('ID', $overrideIn->getField('badge')->getType()->name);

		$legacyOut = $schema->getType('Legacy');
		$legacyIn = $schema->getType('LegacyInput');
		$this->assertInstanceOf(ObjectType::class, $legacyOut);
		$this->assertInstanceOf(InputObjectType::class, $legacyIn);
		$this->assertSame('String', $legacyOut->getField('doc_upload')->getType()->name);
		$this->assertSame('Int', $this->unwrap($legacyOut->getField('int_upload')->getType())->name);
		$this->assertSame('ID', $legacyOut->getField('uuid_upload')->getType()->name);
		$this->assertInstanceOf(UploadType::class, $legacyIn->getField('doc_upload')->getType());
		$this->assertInstanceOf(UploadType::class, $legacyIn->getField('int_upload')->getType());
		$this->assertInstanceOf(UploadType::class, $legacyIn->getField('uuid_upload')->getType());

		// Query filter arguments must never expose UploadType
		$queryType = $schema->getQueryType();
		$this->assertNotNull($queryType);
		foreach (['doc', 'override', 'legacy'] as $queryField) {
			foreach ($queryType->getField($queryField)->args as $arg) {
				$this->assertNotInstanceOf(UploadType::class, $this->unwrap($arg->getType()));
			}
		}
	}

	public function testCachedGeneratorHashChangesWhenUploadMetadataInputTypeOrDataTypeChanges(): void
	{
		$hashOf = static fn (Definitions $definitions): array => (static function () use ($definitions): array {
			$generator = new class ($definitions->build()) extends CachedGraphQLRegistryGenerator {
				public function fingerprint(): string
				{
					return $this->computeRegistryHash();
				}
			};

			return [$generator->fingerprint(), $generator->generate()];
		})();

		$definitions = new Definitions();
		$collection = $definitions->collection('doc')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('cover', 'string')->nullable(true)->end()
			->field('extra', 'string')->nullable(true)->end()
			->field('legacy', 'upload')->nullable(true)->end();

		[$hash1, $schema1] = $hashOf($definitions);
		$docInput1 = $schema1->getType('DocInput');
		$this->assertInstanceOf(InputObjectType::class, $docInput1);
		$this->assertSame('String', $docInput1->getField('cover')->getType()->name);

		$collection->field('cover')->metadata('upload', true);
		[$hash2, $schema2] = $hashOf($definitions);
		$this->assertNotSame($hash1, $hash2);
		$docInput2 = $schema2->getType('DocInput');
		$this->assertInstanceOf(InputObjectType::class, $docInput2);
		$this->assertInstanceOf(UploadType::class, $docInput2->getField('cover')->getType());

		$collection->field('extra')->metadata('gql::inputType', 'Upload');
		[$hash3, $schema3] = $hashOf($definitions);
		$this->assertNotSame($hash2, $hash3);
		$docInput3 = $schema3->getType('DocInput');
		$this->assertInstanceOf(InputObjectType::class, $docInput3);
		$this->assertInstanceOf(UploadType::class, $docInput3->getField('extra')->getType());

		$collection->field('legacy')->dataType(StorageType::int());
		[$hash4, $schema4] = $hashOf($definitions);
		$this->assertNotSame($hash3, $hash4);
		$docOut4 = $schema4->getType('Doc');
		$this->assertInstanceOf(ObjectType::class, $docOut4);
		$this->assertSame('Int', $docOut4->getField('legacy')->getType()->name);
	}

	public function testEndToEndMultipartUploadsForAllThreeModesAndNestedAndRollback(): void
	{
		$storageDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-gql-upload-' . bin2hex(random_bytes(8));
		mkdir($storageDir, 0777, true);
		$this->tempDirs[] = $storageDir;

		$this->bootApp(static function (TestApplicationBuilder $builder) use ($storageDir): void {
			$builder->with(GraphQLPreset::class, ['introspection' => true])
				->withExtension(StorageExtension::class, [
					'disks' => [
						'local' => ['driver' => 'local', 'root' => $storageDir],
					],
				])
				->withCollections(static function (Definitions $registry, Application $app): void {
					// Mode 1
					$registry->collection('doc')
						->policy(AllowAllPolicy::class)
						->use(FileUpload::class, [
							'field' => 'cover',
							'directory' => 'gql-docs',
							'allowedMimeTypes' => ['text/plain'],
						])
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->validation('required')->end()
						->field('cover', 'string')->nullable(true)->end();

					// Mode 2
					$registry->collection('badge')
						->policy(AllowAllPolicy::class)
						->use(FileUpload::class, [
							'field' => 'image',
							'directory' => 'gql-badges',
							'metadata' => [
								'filename' => 'filename',
								'mimeType' => 'mime',
								'extension' => 'ext',
								'checksum' => 'checksum',
								'width' => 'width',
								'height' => 'height',
							],
						])
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('image', 'string')->nullable(true)->end();

					// Mode 3 + nested upload (`files` and `cover` relation auto-created by CollectionUploadStrategy)
					$registry->collection('article')
						->policy(AllowAllPolicy::class)
						->use(FileUpload::class, [
							'field' => 'cover_id',
							'targetCollection' => 'files',
							'createTarget' => true,
							'targetPolicy' => AllowAllPolicy::class,
							'relation' => 'cover',
							'directory' => 'gql-articles',
						])
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->validation('required')->end()
						->field('cover_id', 'int')->nullable(true)->end()
						->hasMany('attachments', 'attachment')->innerKey('id')->outerKey('article_id')->end();

					$registry->collection('attachment')
						->policy(AllowAllPolicy::class)
						->use(FileUpload::class, [
							'field' => 'asset_id',
							'targetCollection' => 'files',
							'directory' => 'gql-attachments',
						])
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('article_id', 'int')->end()
						->field('asset_id', 'int')->nullable(false)->end();
				});
		});

		$storage = $this->testApp()->service(StorageManager::class);

		// Mode 1: create, replace, clear, delete
		$res1 = $this->sendGraphQLMultipart(
			'mutation ($title: String, $file: Upload) { create_doc(input: { title: $title, cover: $file }) { id title cover } }',
			['title' => 'GQL Doc', 'file' => null],
			['0' => ['variables.file']],
			[$this->uploadedFile('note.txt', 'gql-v1', 'text/plain')],
		)->assertOk();
		$doc = $res1->json('data.create_doc');
		$key1 = $doc['cover'];
		$this->assertStringStartsWith('gql-docs/', $key1);
		$this->assertSame('gql-v1', $storage->get($key1));

		$res2 = $this->sendGraphQLMultipart(
			'mutation ($id: ID!, $file: Upload) { update_doc(id: $id, input: { cover: $file }) { id cover } }',
			['id' => (string) $doc['id'], 'file' => null],
			['0' => ['variables.file']],
			[$this->uploadedFile('note2.txt', 'gql-v2', 'text/plain')],
		)->assertOk();
		$key2 = $res2->json('data.update_doc.cover');
		$this->assertNotSame($key1, $key2);
		$this->assertFalse($storage->exists($key1));
		$this->assertSame('gql-v2', $storage->get($key2));

		$this->postJson('/graphql', [
			'query' => 'mutation ($id: ID!) { update_doc(id: $id, input: { cover: null }) { id cover } }',
			'variables' => ['id' => (string) $doc['id']],
		])->assertOk()->assertJsonPath('data.update_doc.cover', null);
		$this->assertFalse($storage->exists($key2));

		// Validation failure rolls back cleanly and leaves 0 orphan files
		$badMime = $this->sendGraphQLMultipart(
			'mutation ($title: String, $file: Upload) { create_doc(input: { title: $title, cover: $file }) { id } }',
			['title' => 'Bad', 'file' => null],
			['0' => ['variables.file']],
			[$this->uploadedFile('fake.txt', base64_decode(self::ONE_BY_ONE_PNG_BASE64, true) ?: '', 'text/plain')],
		);
		$this->assertSame('VALIDATION_ERROR', $badMime->json('errors.0.extensions.code'));
		$this->assertSame([], $this->storedFiles($storage));

		// Re-set and delete
		$res3 = $this->sendGraphQLMultipart(
			'mutation ($id: ID!, $file: Upload) { update_doc(id: $id, input: { cover: $file }) { id cover } }',
			['id' => (string) $doc['id'], 'file' => null],
			['0' => ['variables.file']],
			[$this->uploadedFile('final.txt', 'final-v3', 'text/plain')],
		)->assertOk();
		$key3 = $res3->json('data.update_doc.cover');
		$this->postJson('/graphql', [
			'query' => 'mutation ($id: ID!) { delete_doc(id: $id) { id } }',
			'variables' => ['id' => (string) $doc['id']],
		])->assertOk();
		$this->assertFalse($storage->exists($key3));

		// Mode 2: badge create returns metadata columns directly
		$pngBytes = base64_decode(self::ONE_BY_ONE_PNG_BASE64, true);
		$this->assertIsString($pngBytes);
		$badgeRes = $this->sendGraphQLMultipart(
			'mutation ($file: Upload) { create_badge(input: { image: $file }) { id image filename mime ext checksum width height } }',
			['file' => null],
			['0' => ['variables.file']],
			[$this->uploadedFile('badge.PNG', $pngBytes, 'image/png')],
		)->assertOk();
		$badge = $badgeRes->json('data.create_badge');
		$this->assertSame('badge.PNG', $badge['filename']);
		$this->assertSame('image/png', $badge['mime']);
		$this->assertSame('png', $badge['ext']);
		$this->assertSame(hash('sha256', $pngBytes), $badge['checksum']);
		$this->assertSame(1, $badge['width']);
		$this->assertSame(1, $badge['height']);

		// Mode 3: article create + nested attachment upload + relation read-back + replace cleanup
		$articleRes = $this->sendGraphQLMultipart(
			'mutation ($title: String, $cover: Upload, $nested: Upload) { create_article(input: { title: $title, cover_id: $cover, attachments: [{ asset_id: $nested }] }) { id cover_id cover { id filename_disk filename_download type filesize } attachments { id asset_id } } }',
			['title' => 'GQL Story', 'cover' => null, 'nested' => null],
			['0' => ['variables.cover'], '1' => ['variables.nested']],
			[
				$this->uploadedFile('cover.txt', 'gql-cover', 'text/plain'),
				$this->uploadedFile('nested.txt', 'gql-nested', 'text/plain'),
			],
		)->assertOk();

		$article = $articleRes->json('data.create_article');
		$this->assertSame('cover.txt', $article['cover']['filename_download']);
		$this->assertSame('gql-cover', $storage->get($article['cover']['filename_disk']));
		$this->assertCount(1, $article['attachments']);
		$nestedKey = $this->testApp()->pdo()->query(
			'SELECT filename_disk FROM files WHERE id = ' . (int) $article['attachments'][0]['asset_id']
		)->fetchColumn();
		$this->assertSame('gql-nested', $storage->get((string) $nestedKey));

		// Replace Mode 3 cover removes old target row & physical file
		$oldCoverKey = $article['cover']['filename_disk'];
		$oldCoverId = $article['cover']['id'];
		$updatedArticle = $this->sendGraphQLMultipart(
			'mutation ($id: ID!, $cover: Upload) { update_article(id: $id, input: { cover_id: $cover }) { id cover { id filename_disk filename_download } } }',
			['id' => (string) $article['id'], 'cover' => null],
			['0' => ['variables.cover']],
			[$this->uploadedFile('cover2.txt', 'gql-cover-v2', 'text/plain')],
		)->assertOk()->json('data.update_article');

		$this->assertSame('cover2.txt', $updatedArticle['cover']['filename_download']);
		$this->assertFalse($storage->exists($oldCoverKey));
		$this->assertFalse($this->testApp()->pdo()->query('SELECT id FROM files WHERE id = ' . (int) $oldCoverId)->fetchColumn());
	}

	/**
	 * @param array<string, mixed> $variables
	 * @param array<string, list<string>> $map
	 * @param array<int|string, UploadedFileInterface> $files
	 */
	private function sendGraphQLMultipart(
		string $query,
		array $variables,
		array $map,
		array $files,
	): TestResponse {
		return $this->testApp()->request(
			'POST',
			'/graphql',
			headers: ['Content-Type' => 'multipart/form-data; boundary=gql-upload'],
			parsedBody: [
				'operations' => json_encode(['query' => $query, 'variables' => $variables], JSON_THROW_ON_ERROR),
				'map' => json_encode($map, JSON_THROW_ON_ERROR),
			],
			uploadedFiles: $files,
		);
	}

	private function uploadedFile(string $filename, string $contents, string $mime): UploadedFileInterface
	{
		return new UploadedFile(
			(new StreamFactory())->createStream($contents),
			strlen($contents),
			UPLOAD_ERR_OK,
			$filename,
			$mime,
		);
	}

	private function unwrap(Type $type): Type
	{
		while ($type instanceof WrappingType) {
			$type = $type->getWrappedType();
		}

		return $type;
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
