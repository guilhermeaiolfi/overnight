<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use BadMethodCallException;
use DateTimeImmutable;
use ON\Application;
use ON\Auth\AllowAllPolicy;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\BehaviorCompiler;
use ON\DataIntegration\OperationContext;
use ON\Event\EventsExtension;
use ON\RestApi\Event\FileUpload;
use ON\Testing\Http\TestResponse;
use ON\Testing\Preset\RestApiPreset;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

#[RequiresPhpExtension('pdo_sqlite')]
final class NewsArticleMultipartUpdateTest extends TestCase
{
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
		$stmt = $this->testApp()->pdo()->query('SELECT file_id, news_id FROM news_article_file WHERE news_id = 1 AND file_id = 501');
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		$stmt->closeCursor();
		$this->assertNotFalse($row, 'Expected nested uploaded file row to be persisted.');
		$this->assertSame(501, (int) $row['file_id']);
		$this->assertSame(1, (int) $row['news_id']);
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
		$stmt = $this->testApp()->pdo()->query('SELECT file_id, news_id FROM news_article_file WHERE news_id = 1 AND file_id = 501');
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		$stmt->closeCursor();
		$this->assertNotFalse($row, 'Expected nested uploaded file row to be persisted.');
		$this->assertSame(501, (int) $row['file_id']);
		$this->assertSame(1, (int) $row['news_id']);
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
			'SELECT id, file_id, sequence, alt_text FROM news_article_file WHERE news_id = 1 ORDER BY sequence, id'
		);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		$stmt->closeCursor();

		$this->assertCount(2, $rows);
		$this->assertSame(0, (int) $rows[0]['sequence']);
		$this->assertSame('New cover', $rows[0]['alt_text']);
		$this->assertSame(501, (int) $rows[0]['file_id']);
		$this->assertSame(1, (int) $rows[1]['sequence']);
		$this->assertSame(10, (int) $rows[1]['id']);
		$this->assertSame('Reordered', $rows[1]['alt_text']);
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
		$stmt = $this->testApp()->pdo()->query('SELECT file_id, news_id FROM news_article_file WHERE news_id = 1 AND file_id = 501');
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		$stmt->closeCursor();
		$this->assertNotFalse($row, 'Expected nested uploaded file row to be persisted.');
		$this->assertSame(501, (int) $row['file_id']);
		$this->assertSame(1, (int) $row['news_id']);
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

	private function createUploadedFile(string $filename): UploadedFileInterface
	{
		return new class ($filename) implements UploadedFileInterface {
			public function __construct(private string $filename)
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
				return 19;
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
				return 'image/jpeg';
			}
		};
	}

	private function bootNewsArticleApp(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(RestApiPreset::class)->withCollections(static function (Registry $registry, Application $app, BehaviorCompiler $hooks): void {
				$registry->collection('news_article')
					->primaryKey('id')
					->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
					->field('title', 'string')->type('string')->nullable(false)->end()
					->field('slug', 'string')->type('string')->nullable(false)->end()
					->field('status', 'string')->type('string')->nullable(false)->end()
					->field('modifiedon', 'datetime')->type('datetime')->nullable(false)->end()
					->hasMany('images', 'news_article_file')->innerKey('id')->outerKey('news_id')->exclusive(true)->end();

				$registry->collection('news_article_file')
					->primaryKey('id')
					->field('id', 'int')->type('int')->nullable(false)->autoIncrement(true)->end()
					->field('news_id', 'int')->type('int')->nullable(false)->end()
					->field('file_id', 'int')->type('int')->nullable(false)->end()
					->field('role', 'string')->type('string')->nullable(true)->end()
					->field('sequence', 'int')->type('int')->nullable(false)->end()
					->field('alt_text', 'string')->type('string')->nullable(true)->end()
					->field('caption', 'text')->type('text')->nullable(true)->end()
					->field('createdon', 'datetime')->type('datetime')->nullable(false)->end();

				$hooks->collection('news_article')
					->policy(AllowAllPolicy::class)
					->use(NewsArticleStampBehavior::class);
				$hooks->collection('news_article_file')
					->policy(AllowAllPolicy::class)
					->use(NewsArticleImageBehavior::class);
			});
		});

		/** @var EventsExtension $events */
		$events = $this->testApp()->app()->ext(EventsExtension::class);
		$events->registerListener('restapi.file.upload', static function (FileUpload $event): void {
			$event->setStoredValue(501);
		});

		$timestamp = new DateTimeImmutable('2025-01-01 10:00:00');
		$this->fixtures()->seed([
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
