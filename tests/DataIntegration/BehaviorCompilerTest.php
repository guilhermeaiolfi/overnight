<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use Closure;
use DI\Container;
use InvalidArgumentException;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use LogicException;
use ON\Auth\User\StandardUser;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\QueryScopePlanner;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\DataIntegration\Behavior\FileUpload;
use ON\DataIntegration\Container\ContainerServiceResolver;
use ON\DataIntegration\DataExtension;
use ON\DataIntegration\Definition\DefinitionCache;
use ON\DataIntegration\Definition\DefinitionRegistryProvider;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\On;
use ON\Storage\StorageExtension;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use ON\Validation\ValidationFailedException;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use stdClass;
use Throwable;
use UnitEnum;

final class BehaviorCompilerTest extends TestCase
{
	public function testGlobalFiltersAndLocalOverridesAreIndependentOfRegistrationOrder(): void
	{
		$app = $this->bootApp(static fn (TestApplicationBuilder $builder) => $builder
			->withData()->withoutDatabase()->withExtension(HookDefinitions::class));

		$registry = $app->registry();
		foreach (['outside', 'excluded', 'hidden', 'pivot', 'disabled'] as $name) {
			$collection = $registry->getCollection($name);
			$this->assertNull($collection->getMetadata(DefinitionMetadata::BEHAVIORS), $name);
			$this->assertFalse($collection->hasField('global'), $name);
		}
		$this->assertTrue($registry->getCollection('included')->hasField('global'));
		$this->assertTrue($registry->getCollection('override')->hasField('local'));
		$this->assertFalse($registry->getCollection('override')->hasField('global'));
		$this->assertTrue($registry->getCollection('hiddenOptIn')->hasField('local'));
		$this->assertTrue(BehaviorResolver::hasOnRegistry($registry, RecordingRegistryBehavior::class));
		$this->assertSame(
			['afterDefineCollections' => ['disabled', 'override', 'hiddenOptIn', 'included', 'excluded', 'hidden', 'pivot', 'outside']],
			$registry->getMetadata('probe.summary'),
		);
		$this->assertFalse($app->service(DefinitionCache::class)->exists());
	}

	public function testCacheHitRestoresPlainSpecificationsAndResolvesHandlersInNewContainer(): void
	{
		$file = sys_get_temp_dir() . '/overnight-hooks-' . bin2hex(random_bytes(8)) . '.php';
		$boot = static fn (TestApplicationBuilder $builder) => $builder
			->withData()->withoutDatabase()->debug(false)
			->withExtension(DataExtension::class, ['cache_file' => $file])
			->withExtension(HookDefinitions::class);
		$cache = new DefinitionCache($file);

		try {
			$cold = $this->bootApp($boot);
			$definitions = $cold->registry()->toArray();
			$this->assertSame($definitions, $cache->load());
			$this->assertSame(3, $cold->service(DefinitionCounter::class)->calls);
			$this->assertSame(1, $cold->service(DefinitionCounter::class)->registryDefineCalls);
			$this->assertSame(1, $cold->service(DefinitionCounter::class)->registryAfterDefineCalls);

			$warm = $this->bootApp($boot);
			$this->assertSame($definitions, $warm->registry()->toArray());
			$collection = $warm->registry()->getCollection('override');
			$this->assertSame(
				[[$warm->service(DefineField::class), ['field' => 'local']]],
				$warm->service(BehaviorResolver::class)->forCollection($collection)
			);
			$this->assertSame(
				[[$warm->service(RecordingRegistryBehavior::class), ['tag' => 'cached']]],
				$warm->service(BehaviorResolver::class)->forRegistry($warm->registry())
			);
			$gate = new PolicyGate(new PolicyResolver(new ContainerServiceResolver($warm->container())));
			$this->assertTrue($gate->can(new OperationContext($collection, Action::Get)));
			$this->assertSame(0, $warm->service(DefinitionCounter::class)->calls);
			$this->assertSame(0, $warm->service(DefinitionCounter::class)->registryDefineCalls);
			$this->assertSame(0, $warm->service(DefinitionCounter::class)->registryAfterDefineCalls);

			$rebuilt = $warm->service(DefinitionRegistryProvider::class)->warm($warm->container());
			$this->assertSame(3, $warm->service(DefinitionCounter::class)->calls);
			$this->assertSame(1, $warm->service(DefinitionCounter::class)->registryDefineCalls);
			$this->assertSame(1, $warm->service(DefinitionCounter::class)->registryAfterDefineCalls);
			$this->assertSame($definitions, $rebuilt->toArray());
		} finally {
			$cache->clear();
		}
	}

	public function testRegistryBehaviorDefineOrderingWithSharedFilesCollectionAndMode3Upload(): void
	{
		$storageDir = sys_get_temp_dir() . '/overnight-reg-files-' . bin2hex(random_bytes(8));
		mkdir($storageDir, 0777, true);
		$log = [];

		try {
			$orderProbe = new class ($log) extends RegistryBehavior {
				/** @param list<string> $log */
				public function __construct(private array &$log)
				{
				}

				public function define(Definitions $definitions, array $options): void
				{
					$this->log[] = 'reg:order.define';
				}

				public function afterDefine(Definitions $definitions, array $options): void
				{
					$collections = array_keys($definitions->getCollections());
					$this->log[] = 'reg:order.afterDefine:' . implode(',', $collections);
				}
			};

			$colProbe = new class ($log) extends Behavior {
				/** @param list<string> $log */
				public function __construct(private array &$log)
				{
				}

				public function define(Collection $collection, array $options): void
				{
					$this->log[] = 'col:' . $collection->getName() . '.define';
				}
			};

			$app = $this->bootApp(static function (TestApplicationBuilder $builder) use ($storageDir, $orderProbe, $colProbe): void {
				$builder->withSqlite()
					->withExtension(StorageExtension::class, [
						'disks' => ['local' => ['driver' => 'local', 'root' => $storageDir]],
					])
					->fake(SharedFilesRegistryBehavior::class, new SharedFilesRegistryBehavior())
					->fake($orderProbe::class, $orderProbe)
					->fake($colProbe::class, $colProbe)
					->withCollections(static function (Definitions $definitions) use ($orderProbe, $colProbe): void {
						$definitions->use(SharedFilesRegistryBehavior::class, ['policy' => AllowAllPolicy::class])
							->use($orderProbe::class);

						$definitions->collection('article')
							->policy(AllowAllPolicy::class)
							->use($colProbe::class)
							->use(FileUpload::class, [
								'fields' => [
									'cover_id' => ['targetCollection' => 'files'],
									'badge_id' => [
										'targetCollection' => 'uuid_files',
										'targetIdType' => 'string',
										'createTarget' => true,
										'targetPolicy' => AllowAllPolicy::class,
										'relation' => 'badge',
									],
								],
							])
							->primaryKey('id')
							->field('id', 'int')->autoIncrement(true)->end()
							->field('title', 'string')->validation('required')->end()
							->field('cover_id', 'int')->nullable(true)->end()
							->field('badge_id', 'string')->maxLength(36)->nullable(true)->end();
					});
			});

			// Registry define -> Collection define -> Registry afterDefine (sees `files` + auto-created `uuid_files`)
			$this->assertSame('reg:order.define', $log[0]);
			$this->assertSame('col:article.define', $log[1]);
			$this->assertStringStartsWith('reg:order.afterDefine:', $log[2]);
			$this->assertStringContainsString('files', $log[2]);
			$this->assertStringContainsString('uuid_files', $log[2]);

			$file = new UploadedFile(
				(new StreamFactory())->createStream('shared-bytes'),
				12,
				UPLOAD_ERR_OK,
				'hero.txt',
				'text/plain',
			);
			/** @var UploadedFileInterface $file */
			$articleCol = $app->registry()->getCollection('article');
			$filesCol = $app->registry()->getCollection('files');
			$runtime = $app->dataRuntime()->forUser(null)->withValidator($app->service(ExecutedWriteValidator::class));
			$session = $runtime->session();
			$session->create(['title' => 'Story', 'cover_id' => $file], $articleCol);
			$res = $session->flush();
			$articleId = null;
			foreach ($res->getExecutedWrites() as $write) {
				if ($write->collection->getName() === 'article') {
					$articleId = $write->identity['id'];
				}
			}
			$this->assertNotNull($articleId);
			$article = $runtime->query($articleCol)->fetchOne($articleId);
			$this->assertNotNull($article['cover_id']);
			$storedFile = $runtime->query($filesCol)->fetchOne($article['cover_id']);
			$this->assertSame('hero.txt', $storedFile['filename_download']);
		} finally {
			$this->removeDir($storageDir);
		}
	}

	public function testRegistryBehaviorHandleOrderingLifecycleAndLifoRollback(): void
	{
		$events = [];

		$regA = new class ($events) extends RegistryBehavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->events[] = 'regA:handle:before';
				$result = $next();
				$this->events[] = 'regA:handle:after';

				return $result;
			}

			public function beforeFlush(Session $session, OperationContext $context, array $options): void
			{
				$this->events[] = 'regA:beforeFlush';
			}

			public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
			{
				$effect = $draft->get($id);
				$this->events[] = 'regA:transform:' . $effect->collection->getName();
				if ($effect->operation === RowEffectOperation::Insert) {
					$draft->replace($id, $effect->withValue('trace', ($effect->values['trace'] ?? '') . '[regA]'));
				}
			}

			public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
			{
				$this->events[] = 'regA:afterCommit:' . $write->collection->getName();
			}

			public function afterFlushCommit(FlushResult $result, OperationContext $context, array $options): void
			{
				$this->events[] = 'regA:afterFlushCommit';
			}

			public function afterFlushRollback(Throwable $exception, OperationContext $context, array $options): void
			{
				$this->events[] = 'regA:afterFlushRollback';
			}
		};

		$regB = new class ($events) extends RegistryBehavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->events[] = 'regB:handle:before';
				$result = $next();
				$this->events[] = 'regB:handle:after';

				return $result;
			}

			public function beforeFlush(Session $session, OperationContext $context, array $options): void
			{
				$this->events[] = 'regB:beforeFlush';
			}

			public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
			{
				$this->events[] = 'regB:transform';
			}

			public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
			{
				$this->events[] = 'regB:afterCommit';
			}

			public function afterFlushCommit(FlushResult $result, OperationContext $context, array $options): void
			{
				$this->events[] = 'regB:afterFlushCommit';
			}

			public function afterFlushRollback(Throwable $exception, OperationContext $context, array $options): void
			{
				$this->events[] = 'regB:afterFlushRollback';
			}
		};

		$colBehavior = new class ($events) extends Behavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->events[] = 'col:handle:before';
				$result = $next();
				$this->events[] = 'col:handle:after';

				return $result;
			}

			public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
			{
				$this->events[] = 'col:beforeFlush';
			}

			public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
			{
				$effect = $draft->get($id);
				$this->events[] = 'col:transform';
				if ($effect->operation === RowEffectOperation::Insert) {
					$draft->replace($id, $effect->withValue('trace', ($effect->values['trace'] ?? '') . '[col]'));
				}
			}

			public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
			{
				$this->events[] = 'col:afterCommit';
			}

			public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
			{
				$this->events[] = 'col:afterFlushCommit';
			}

			public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
			{
				$this->events[] = 'col:afterFlushRollback';
			}
		};

		$app = $this->bootApp(static function (TestApplicationBuilder $builder) use ($regA, $regB, $colBehavior): void {
			$builder->withSqlite()
				->fake($regA::class, $regA)
				->fake($regB::class, $regB)
				->fake($colBehavior::class, $colBehavior)
				->withCollections(static function (Definitions $definitions) use ($regA, $regB, $colBehavior): void {
					$definitions->use($regA::class)->use($regB::class);
					$definitions->collection('item')
						->policy(AllowAllPolicy::class)
						->use($colBehavior::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('name', 'string')->validation('required')->end()
						->field('trace', 'string')->nullable(true)->end();
				});
		});

		$itemCol = $app->registry()->getCollection('item');
		$runtime = $app->dataRuntime()->forUser(null)->withValidator($app->service(ExecutedWriteValidator::class));
		$session = $runtime->session();
		$session->create(['name' => 'Good'], $itemCol);
		$session->flush();

		$this->assertSame([
			'regA:handle:before',
			'regB:handle:before',
			'col:handle:before',
			'regA:beforeFlush',
			'regB:beforeFlush',
			'col:beforeFlush',
			'regA:transform:item',
			'regB:transform',
			'col:transform',
			'regA:afterCommit:item',
			'regB:afterCommit',
			'col:afterCommit',
			'regA:afterFlushCommit',
			'regB:afterFlushCommit',
			'col:afterFlushCommit',
			'col:handle:after',
			'regB:handle:after',
			'regA:handle:after',
		], $events);

		$row = $runtime->query($itemCol)->fetchOne(1);
		$this->assertSame('[regA][col]', $row['trace']);

		// Failure triggers LIFO afterFlushRollback: collection unwinds first, then registry in reverse order
		$events = [];

		try {
			$session = $runtime->session();
			$session->create(['name' => ''], $itemCol);
			$session->flush();
			$this->fail('Expected validation failure.');
		} catch (ValidationFailedException) {
		}

		$this->assertSame([
			'regA:handle:before',
			'regB:handle:before',
			'col:handle:before',
			'regA:beforeFlush',
			'regB:beforeFlush',
			'col:beforeFlush',
			'regA:transform:item',
			'regB:transform',
			'col:transform',
			'col:afterFlushRollback',
			'regB:afterFlushRollback',
			'regA:afterFlushRollback',
		], $events);
	}

	public function testRegistryBehaviorScopesOperationForAndConflictDetectionAndWithout(): void
	{
		$registryScope = new class () extends RegistryBehavior {
			public function scope(CollectionInterface $collection, mixed $user, ScopeContext $scope, array $options): ?Scope
			{
				return $collection->hasField('status')
					? new Scope('published_only', static fn (FieldSourceInterface $row) => x()->eq($row->field('status'), 'published'))
					: null;
			}

			public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
			{
				if ($context->permission === RegistryTestPermission::ViewDrafts) {
					return new Scope('drafts_only', static fn (FieldSourceInterface $row) => x()->eq($row->field('status'), 'draft'));
				}

				return $this->scope($context->collection, $context->user, $scope, $options);
			}

			public function operationFor(CollectionInterface $collection, UnitEnum $permission, array $options): ?Action
			{
				return $permission === RegistryTestPermission::ViewDrafts ? Action::List : null;
			}
		};

		$removedBehavior = new class () extends RegistryBehavior {
			public function define(Definitions $definitions, array $options): void
			{
				throw new RuntimeException('Removed registry behavior must not run.');
			}
		};

		$app = $this->bootApp(static function (TestApplicationBuilder $builder) use ($registryScope, $removedBehavior): void {
			$builder->withSqlite()
				->fake($registryScope::class, $registryScope)
				->fake($removedBehavior::class, $removedBehavior)
				->withCollections(static function (Definitions $definitions) use ($registryScope, $removedBehavior): void {
					$definitions->use($registryScope::class)
						->use($removedBehavior::class)
						->without($removedBehavior::class);

					$definitions->collection('node')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('status', 'string')->end()
						->field('parent_id', 'int')->nullable(true)->end()
						->belongsTo('parent', 'node')->innerKey('parent_id')->outerKey('id')->end();
				});
		});

		$this->assertFalse(BehaviorResolver::hasOnRegistry($app->registry(), $removedBehavior::class));

		$app->fixtures()->seed([
			'node' => [
				['id' => 1, 'status' => 'published', 'parent_id' => null],
				['id' => 2, 'status' => 'draft', 'parent_id' => 1],
			],
		]);

		// Standard list uses scope() -> only published row
		$node = $app->registry()->getCollection('node');
		$runtime = $app->dataRuntime();
		$live = $runtime->forUser(null)->query($node)->fetchAll();
		$this->assertCount(1, $live);
		$this->assertSame(1, $live[0]['id']);

		// Permission-translated query(permission:) uses operationScope() -> draft row
		$drafts = $runtime->forUser(new StandardUser('u1'))->query($node, permission: RegistryTestPermission::ViewDrafts)->fetchAll();
		$this->assertCount(1, $drafts);
		$this->assertSame(2, $drafts[0]['id']);

		// QueryScopePlanner::plan splits conflicting root vs nested-relation registry scopes
		$services = new ContainerServiceResolver($app->container());
		$planner = new QueryScopePlanner($app->service(BehaviorResolver::class), new PolicyResolver($services));
		$split = $planner->plan(
			new ScopeSet(),
			[$node],
			new StandardUser('u1'),
			new OperationContext($node, Action::List, new StandardUser('u1'), permission: RegistryTestPermission::ViewDrafts),
			includePolicies: false,
		);
		$this->assertNotNull($split->getRootScopes());
		$this->assertCount(1, $split->getRootScopes()->forCollection($node));
		$this->assertCount(1, $split->getScopes()->forCollection($node));

		// Conflict detection: registry behavior + collection behavior claiming the same permission throw LogicException
		$colConflict = new class () extends Behavior {
			public function operationFor(UnitEnum $permission, array $options): ?Action
			{
				return $permission === RegistryTestPermission::ViewDrafts ? Action::List : null;
			}
		};
		$conflictDefinitions = new Definitions();
		$conflictDefinitions->use($registryScope::class);
		$conflictDefinitions->collection('item')->use($colConflict::class);
		$container = new Container();
		$container->set($registryScope::class, $registryScope);
		$container->set($colConflict::class, $colConflict);
		$conflictServices = new ContainerServiceResolver($container);
		$conflictRegistry = $conflictDefinitions->build($conflictServices);

		$this->expectException(LogicException::class);
		(new BehaviorResolver($conflictServices))->operationFor($conflictRegistry->getCollection('item'), RegistryTestPermission::ViewDrafts);
	}

	public function testRegistryAndCollectionHookValidationRejectsInvalidInputs(): void
	{
		$definitions = new Definitions();

		try {
			$definitions->use(RecordingRegistryBehavior::class, only: ['posts']);
			$this->fail('Expected RegistryBehavior with only filter to throw InvalidArgumentException.');
		} catch (InvalidArgumentException) {
		}

		try {
			$definitions->use(RecordingRegistryBehavior::class, except: ['posts']);
			$this->fail('Expected RegistryBehavior with except filter to throw InvalidArgumentException.');
		} catch (InvalidArgumentException) {
		}

		try {
			$definitions->use(stdClass::class);
			$this->fail('Expected invalid behavior class to throw InvalidArgumentException.');
		} catch (InvalidArgumentException) {
		}

		try {
			$definitions->without(DefineField::class);
			$this->fail('Expected collection Behavior passed to Definitions::without() to throw InvalidArgumentException.');
		} catch (InvalidArgumentException) {
		}

		$collection = $definitions->collection('item');

		try {
			$collection->policy(stdClass::class);
			$this->fail('Expected invalid policy class to throw InvalidArgumentException.');
		} catch (InvalidArgumentException) {
		}

		$this->expectException(InvalidArgumentException::class);
		$collection->use(RecordingRegistryBehavior::class);
	}

	private function removeDir(string $dir): void
	{
		if (! is_dir($dir)) {
			return;
		}
		foreach (scandir($dir) ?: [] as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$path = $dir . DIRECTORY_SEPARATOR . $entry;
			if (is_dir($path) && ! is_link($path)) {
				$this->removeDir($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($dir);
	}
}

enum RegistryTestPermission
{
	case ViewDrafts;
}

final class HookDefinitions extends AbstractExtension
{
	#[On]
	public function configure(DataDefinitionConfigureEvent $event): void
	{
		$event->definitions->use(RecordingRegistryBehavior::class, ['tag' => 'cached']);
		$event->definitions->collection('disabled')->without(DefineField::class);
		$event->definitions->collection('override')->use(DefineField::class, ['field' => 'local'])->policy(AllowAllPolicy::class);
		$event->definitions->collection('hiddenOptIn')->use(DefineField::class, ['field' => 'local']);
		$names = ['included', 'excluded', 'hidden', 'pivot', 'disabled', 'override', 'hiddenOptIn'];
		$event->definitions->use(DefineField::class, ['field' => 'global'], only: $names, except: ['excluded']);
		foreach ([...$names, 'outside'] as $name) {
			$event->definitions->collection($name);
		}
		$event->definitions->collection('hidden')->hidden(true);
		$event->definitions->collection('hiddenOptIn')->hidden(true);
		$event->definitions->collection('pivot')->metadata('autoGeneratedPivot', true);
	}
}

final class DefinitionCounter
{
	public int $calls = 0;
	public int $registryDefineCalls = 0;
	public int $registryAfterDefineCalls = 0;
}

final class RecordingRegistryBehavior extends RegistryBehavior
{
	public function __construct(private DefinitionCounter $counter)
	{
	}

	public function define(Definitions $definitions, array $options): void
	{
		$this->counter->registryDefineCalls++;
	}

	public function afterDefine(Definitions $definitions, array $options): void
	{
		$this->counter->registryAfterDefineCalls++;
		$definitions->metadata('probe.summary', [
			'afterDefineCollections' => array_keys($definitions->getCollections()),
		]);
	}
}

final class SharedFilesRegistryBehavior extends RegistryBehavior
{
	public function define(Definitions $definitions, array $options): void
	{
		if ($definitions->hasCollection('files')) {
			return;
		}

		$files = $definitions->collection('files')
			->policy($options['policy'] ?? AllowAllPolicy::class)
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
		$files->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('storage', 'string')->maxLength(64)->nullable(false)->end()
			->field('filename_disk', 'string')->maxLength(255)->nullable(false)->end()
			->field('filename_download', 'string')->maxLength(255)->nullable(true)->end()
			->field('title', 'string')->maxLength(255)->nullable(true)->end()
			->field('type', 'string')->maxLength(128)->nullable(true)->end()
			->field('filesize', 'int')->nullable(true)->end()
			->field('uploaded_on', 'datetime')->nullable(true)->end();
	}
}

final class DefineField extends Behavior
{
	public function __construct(private DefinitionCounter $counter)
	{
	}

	public function define(Collection $collection, array $options): void
	{
		$this->counter->calls++;
		$collection->field($options['field'], 'string');
	}
}
