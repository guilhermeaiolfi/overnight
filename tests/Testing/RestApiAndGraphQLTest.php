<?php

declare(strict_types=1);

namespace Tests\ON\Testing;

use ON\Data\Definition\Registry;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Event\EventDispatcher;
use ON\Event\EventsExtension;
use ON\Event\NamedEvent;
use ON\GraphQL\Event\AfterMutation;
use ON\GraphQL\Event\BeforeMutation;
use ON\GraphQL\Event\QueryComplete;
use ON\RestApi\Event\AuthorizationAwareEventInterface;
use ON\RestApi\Event\AuthState;
use ON\RestApi\Event\RequestComplete;
use ON\RestApi\Hook\RestHooks;
use ON\Testing\Event\TestingEventDispatcher;
use ON\Testing\Harness\GraphQLHarness;
use ON\Testing\Harness\RestApiHarness;
use ON\Testing\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

final class AllowAllRestHook
{
	public function allow(AuthorizationAwareEventInterface $event): void
	{
		if ($event->getAuthState() === AuthState::Pending) {
			$event->allow(true);
		}
	}
}

#[RequiresPhpExtension('pdo_sqlite')]
final class RestApiAndGraphQLTest extends TestCase
{
	public function testHarnessesConfigureTheirEndpoints(): void
	{
		$this->bootApp(static function ($builder): void {
			$builder->with(RestApiHarness::class, ['endpointUri' => '/api'])
				->with(GraphQLHarness::class, ['path' => '/query'])
				->withCollections(static function (Registry $registry): void {
					$registry->collection('widget')
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->end();
				});
		});

		$this->getJson('/api/widget')->assertForbidden();
		$this->graphql('{ widget { totalCount } }', path: '/query')
			->assertGraphQLData('widget.totalCount', 0);
	}

	public function testRestApiCrudValidationRelationsAndQueryCounting(): void
	{
		$this->bootBlogApp();
		$this->assertFalse($this->testApp()->pdo()->inTransaction());

		// Collection without auth hooks fails closed with 403
		$this->getJson('/items/locked_note')
			->assertForbidden();

		$author = $this->fixtures()->create('author', ['name' => 'Ada Lovelace']);
		$this->fixtures()->create('post', ['title' => 'Seeded Post', 'author_id' => $author['id']]);

		// Fixture SQL queries must not leak into per-request TestResponse query counts
		$this->assertGreaterThan(0, $this->queries()->count());

		// Validation error through RestApi pipeline
		$this->postJson('/items/post', ['title' => '', 'author_id' => $author['id']])
			->assertBadRequest()
			->assertJsonPath('errors.0.extensions.code', 'VALIDATION_ERROR');

		// Create post via RestApi JSON endpoint
		$createResponse = $this->postJson('/items/post', [
			'title' => 'Analytical Engine',
			'price' => '19.95',
			'published' => true,
			'author_id' => $author['id'],
		]);

		$createResponse
			->assertOk()
			->assertJsonPath('data.title', 'Analytical Engine')
			->assertJsonPath('data.price', '19.95')
			->assertJsonPath('data.published', true);

		$createdId = $createResponse->json('data.id');
		$this->assertIsInt($createdId);

		// Subsequent requests see committed rows on the same in-memory connection.
		$this->assertFalse($this->testApp()->pdo()->inTransaction());
		$listResponse = $this->getJson('/items/post?fields=id,title,author.id,author.name');
		$listResponse
			->assertOk()
			->assertJsonCount(2, 'data')
			->assertJsonStructure([
				'data' => [
					'*' => ['id', 'title', 'author' => ['id', 'name']],
				],
			])
			->assertQueryCountLessThan(4)
			->assertNoDuplicateQueries();

		// Update item
		$this->patchJson("/items/post/{$createdId}", ['title' => 'Analytical Engine v2'])
			->assertOk()
			->assertJsonPath('data.title', 'Analytical Engine v2');

		// Delete item returns 204 No Content
		$this->deleteJson("/items/post/{$createdId}")
			->assertNoContent();

		// Only the seeded post remains
		$this->getJson('/items/post')
			->assertOk()
			->assertJsonCount(1, 'data');

		// RestMiddleware dispatches RequestComplete
		$this->events()->assertDispatched(RequestComplete::class);
	}

	public function testGraphQLQueriesMutationsDataLoaderBatchingAndEvents(): void
	{
		$this->bootBlogApp();

		$ada = $this->fixtures()->create('author', ['name' => 'Ada']);
		$grace = $this->fixtures()->create('author', ['name' => 'Grace']);
		$this->fixtures()->create('post', ['title' => 'Notes', 'author_id' => $ada['id']]);
		$this->fixtures()->create('post', ['title' => 'Compiler', 'author_id' => $grace['id']]);

		$this->flushQueries();
		$this->flushEvents();

		// Query list with nested belongsTo relation — batched via DataLoader (no N+1)
		$response = $this->graphql('{
			post(limit: 10) {
				totalCount
				items {
					id
					title
					author {
						id
						name
					}
				}
			}
		}');

		$response
			->assertGraphQLNoErrors()
			->assertGraphQLData('post.totalCount', 2)
			->assertGraphQLData('post.items.0.title', 'Notes')
			->assertGraphQLData('post.items.1.author.name', 'Grace')
			->assertQueryCountAtMost(4)
			->assertNoDuplicateQueries();

		// GraphQL mutation dispatches BeforeMutation, AfterMutation, QueryComplete
		$mutation = $this->graphql(
			'mutation CreatePost($input: PostInput!) { create_post(input: $input) { id title } }',
			['input' => ['title' => 'GraphQL Created', 'price' => 10.5, 'published' => true, 'author_id' => $ada['id']]]
		);

		$mutation
			->assertGraphQLNoErrors()
			->assertGraphQLData('create_post.title', 'GraphQL Created');

		$this->events()
			->assertDispatched(BeforeMutation::class)
			->assertDispatched(AfterMutation::class)
			->assertDispatchedTimes(QueryComplete::class, 2);

		// Invalid GraphQL query surfaces GraphQL error assertion
		$this->graphql('{ nonexistentField }')
			->assertGraphQLError('nonexistentField');

		$this->bootBlogApp();
		$this->graphql('{ post { totalCount } }')
			->assertGraphQLData('post.totalCount', 0);
	}

	public function testOptInTransactionsRollBackFixturesAndApiWrites(): void
	{
		$this->bootBlogApp(withTransactions: true);
		$this->assertTrue($this->testApp()->pdo()->inTransaction());

		$author = $this->fixtures()->create('author', ['name' => 'Ada']);
		$this->postJson('/items/post', ['title' => 'REST post', 'author_id' => $author['id']])
			->assertOk();
		$this->graphql(
			'mutation CreatePost($input: PostInput!) { create_post(input: $input) { title } }',
			['input' => ['title' => 'GraphQL post', 'price' => 10.5, 'published' => true, 'author_id' => $author['id']]],
		)->assertGraphQLData('create_post.title', 'GraphQL post');

		$this->testApp()->resetDatabase();

		$this->getJson('/items/author')->assertOk()->assertJsonCount(0, 'data');
		$this->getJson('/items/post')->assertOk()->assertJsonCount(0, 'data');
		$this->assertTrue($this->testApp()->pdo()->inTransaction());
	}

	public function testMeasureQueriesDetectsDeliberateNPlusOneQueries(): void
	{
		$this->bootBlogApp();
		$author = $this->fixtures()->create('author', ['name' => 'NPlusOne']);
		$this->fixtures()->createMany('post', 3, ['author_id' => $author['id']]);

		$pdo = $this->testApp()->pdo();
		$log = $this->measureQueries(static function () use ($pdo): void {
			$stmt = $pdo->prepare('SELECT id, title FROM post WHERE id = ?');
			foreach ([1, 2, 3] as $id) {
				$stmt->execute([$id]);
				$stmt->fetchAll();
			}
		});

		$log->assertCount(3)
			->assertExecuted('FROM post WHERE id = ?');

		$this->expectException(AssertionFailedError::class);
		$this->expectExceptionMessage('Detected potential N+1');
		$log->assertNoDuplicateQueries();
	}

	public function testEventRecorderSupportsSelectiveAndWildcardSuppressionAndUnwrapsOnTearDown(): void
	{
		$app = $this->bootApp();
		$eventsExt = $app->app()->ext(EventsExtension::class);
		$this->assertInstanceOf(TestingEventDispatcher::class, $eventsExt->eventDispatcher);

		$handled = [];
		$dispatcher = $eventsExt->eventDispatcher;
		$dispatcher->on('order.placed', static function () use (&$handled): void {
			$handled[] = 'order.placed';
		});
		$dispatcher->on('*', static function (object $event) use (&$handled): void {
			$handled[] = 'wildcard:' . ($event instanceof NamedEvent ? $event->eventName() : $event::class);
		});
		$dispatcher->on('audit.logged', static function () use (&$handled): void {
			$handled[] = 'audit.logged';
		});

		$this->events()->fake(['order.*']);

		$dispatcher->dispatch(new NamedEvent('order.placed'));
		$dispatcher->dispatch(new NamedEvent('audit.logged'));

		// order.* suppressed both order.placed and the app '*' listener; audit.logged ran both
		$this->assertSame(['wildcard:audit.logged', 'audit.logged'], $handled);
		$this->events()
			->assertDispatched('order.placed')
			->assertDispatched('order.*')
			->assertDispatched('audit.logged')
			->assertNotDispatched('order.cancelled');

		$app->tearDown();

		$this->assertInstanceOf(EventDispatcher::class, $eventsExt->eventDispatcher);
		$this->assertNotInstanceOf(TestingEventDispatcher::class, $eventsExt->eventDispatcher);
	}

	public function testDefaultRuntimeEnforcesOutermostFlushGuard(): void
	{
		$this->bootApp(static function ($builder): void {
			$builder
				->withCollections(static function (Registry $registry): void {
					$registry->collection('author')
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->end()
						->end();
				});
		});

		$this->testApp()->pdo()->beginTransaction();

		try {
			$runtime = $this->testApp()->dataRuntime();
			$session = $runtime->session();
			$author = $this->testApp()->registry()->getCollection('author');
			$this->assertNotNull($author);
			$schema = $session->prepare($runtime->query($author));
			$row = (object) ['name' => 'Nested'];
			$session->create($row, $schema);

			$this->expectException(PersistenceException::class);
			$this->expectExceptionMessage('outermost transaction');
			$session->flush();
		} finally {
			if ($this->testApp()->pdo()->inTransaction()) {
				$this->testApp()->pdo()->rollBack();
			}
		}
	}

	private function bootBlogApp(bool $withTransactions = false): void
	{
		$this->bootApp(static function ($builder) use ($withTransactions): void {
			if ($withTransactions) {
				$builder->withTransactions();
			}

			$builder
				->with(RestApiHarness::class)
				->with(GraphQLHarness::class)
				->withCollections(static function (Registry $registry): void {
					$registry->collection('author')
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->validation('required')->end()
						->end();

					$registry->collection('post')
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('title', 'string')->validation('required|min:2')->end()
						->field('price', 'decimal')->decimal(10, 2)->default('0.00')->end()
						->field('published', 'bool')->default(false)->end()
						->belongsTo('author', 'author')->innerKey('author_id')->outerKey('id')->nullable(false)->end()
						->end();

					$registry->collection('locked_note')
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('body', 'string')->end()
						->end();

					foreach (['author', 'post'] as $collectionName) {
						$collection = $registry->getCollection($collectionName);
						if ($collection === null) {
							continue;
						}

						$hooks = RestHooks::for($collection);
						foreach (['list', 'get', 'create.before', 'update.before', 'delete.before'] as $slot) {
							$hooks->on($slot, [AllowAllRestHook::class, 'allow']);
						}
					}
				});
		});
	}
}
