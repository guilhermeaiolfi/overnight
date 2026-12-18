<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL;

use FilesystemIterator;
use GraphQL\Error\Error;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Type\Definition\ScalarType;
use ON\Data\Behavior\Timestamps;
use ON\Data\Policy\AllowAllPolicy;
use ON\DataIntegration\Definition\DefinitionCache;
use ON\DataIntegration\Init\Event\DataDefinitionConfigureEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Init;
use ON\Testing\Preset\GraphQLPreset;
use ON\Testing\TestApplication;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Cold build → PHP definition cache (var_export) → warm boot (0 configure calls) → GraphQL HTTP execution
 * with custom scalar types (`gql::type` / `gql::inputType`), field, relation, and collection resolvers.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class GraphQLCachedDefinitionRoundTripTest extends TestCase
{
	private string $projectDir;
	private string $sqlitePath;

	protected function setUp(): void
	{
		parent::setUp();
		$this->projectDir = sys_get_temp_dir() . '/overnight-gql-cache-roundtrip-' . bin2hex(random_bytes(8));
		mkdir($this->projectDir, 0777, true);
		$this->sqlitePath = $this->projectDir . '/test.sqlite';
		CachedGraphQLProbeExtension::reset();
	}

	protected function tearDown(): void
	{
		parent::tearDown();
		CachedGraphQLProbeExtension::reset();
		$this->removeDirectory($this->projectDir);
	}

	public function testColdAndWarmBootExecuteGraphQLWithCachedOverrides(): void
	{
		// 1. Cold boot: builds definitions, exports plain PHP cache file, runs schema + GraphQL mutation/query
		$coldApp = $this->bootCachedGraphQLApp(syncSchema: true);
		$cache = $coldApp->service(DefinitionCache::class);

		$this->assertSame(1, CachedGraphQLProbeExtension::$configureCalls);
		$this->assertFileExists($cache->getFile());

		// Sanity-check the exported cache file is pure PHP array data without closures or objects
		$exportedPhp = file_get_contents($cache->getFile());
		$this->assertIsString($exportedPhp);
		$this->assertStringNotContainsString('Closure::__set_state', $exportedPhp);
		$this->assertStringContainsString('Email!', $exportedPhp);
		$this->assertStringContainsString('account.display_name', $exportedPhp);
		$this->assertStringContainsString('account.badges', $exportedPhp);
		$this->assertStringContainsString('report.findAll', $exportedPhp);

		// Create an account through SQLite + Timestamps behavior using custom Email input scalar
		$this->postJson('/graphql', [
			'query' => 'mutation ($email: Email!) { create_account(input: { name: "Ada", email: $email }) { id name email display_name created_at badges { label } } }',
			'variables' => ['email' => 'ADA@EXAMPLE.COM'],
		])
			->assertOk()
			->assertJsonPath('data.create_account.email', 'ada@example.com')
			->assertJsonPath('data.create_account.display_name', 'ADA <ada@example.com>')
			->assertJsonPath('data.create_account.badges.0.label', 'founder');

		// 2. Warm boot: fresh application reusing the same definition cache file and SQLite database
		CachedGraphQLProbeExtension::reset();
		$warmApp = $this->bootCachedGraphQLApp(syncSchema: false);

		// Definition listeners did NOT run — everything came from var/cache/data-definitions.php
		$this->assertSame(0, CachedGraphQLProbeExtension::$configureCalls);
		$this->assertTrue($warmApp->registry()->hasCollection('account'));
		$this->assertTrue($warmApp->registry()->hasCollection('report'));

		// Query stored account on warm boot: custom scalar, custom field resolver, custom relation resolver (excluded from SQL)
		$this->postJson('/graphql', [
			'query' => '{ account { totalCount items { id name email display_name badges { label } } } }',
		])
			->assertOk()
			->assertJsonPath('data.account.totalCount', 1)
			->assertJsonPath('data.account.items.0.email', 'ada@example.com')
			->assertJsonPath('data.account.items.0.display_name', 'ADA <ada@example.com>')
			->assertJsonPath('data.account.items.0.badges.0.label', 'founder');

		// Query custom collection resolver (`gql::resolver::findAll`) on warm boot
		$this->postJson('/graphql', [
			'query' => '{ report { totalCount items { id summary } } }',
		])
			->assertOk()
			->assertJsonPath('data.report.totalCount', 1)
			->assertJsonPath('data.report.items.0.summary', 'cached-report-summary');

		// Custom Email scalar still rejects invalid input on warm boot
		$invalid = $this->postJson('/graphql', [
			'query' => 'mutation ($email: Email!) { create_account(input: { name: "Bad", email: $email }) { id } }',
			'variables' => ['email' => 'invalid-email'],
		])->assertOk();
		$this->assertStringContainsString('Invalid email address', (string) $invalid->json('errors.0.message'));

		// Collection without a policy remains default-deny even with a custom collection resolver on warm boot
		$denied = $this->postJson('/graphql', [
			'query' => '{ secret_report { totalCount items { id } } }',
		])->assertOk();
		$this->assertSame('UNAUTHENTICATED', $denied->json('errors.0.extensions.code'));
		$this->assertSame(0, CachedGraphQLSecretReportResolver::$calls);
	}

	private function bootCachedGraphQLApp(bool $syncSchema): TestApplication
	{
		$projectDir = $this->projectDir;
		$dsn = 'sqlite:' . $this->sqlitePath;

		return $this->bootApp(static function (TestApplicationBuilder $builder) use ($projectDir, $dsn, $syncSchema): void {
			$builder->project($projectDir)
				->paths(['cache' => $projectDir . '/var/cache'])
				->debug(false)
				->withSqlite($dsn)
				->withSchemaSync($syncSchema)
				->with(GraphQLPreset::class, [
					'types' => [
						'Email' => CachedGraphQLEmailScalar::class,
					],
					'resolvers' => [
						'account.display_name' => static fn (object $source): string => strtoupper((string) $source->name) . ' <' . strtolower((string) $source->email) . '>',
						'account.badges' => static fn (object $source): array => [(object) ['id' => 1, 'label' => 'founder']],
						'report.findAll' => CachedGraphQLReportResolver::class,
						'secret_report.findAll' => CachedGraphQLSecretReportResolver::class,
					],
				])
				->withExtension(CachedGraphQLProbeExtension::class);
		});
	}

	private function removeDirectory(string $directory): void
	{
		if (! is_dir($directory)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);

		foreach ($iterator as $item) {
			if ($item->isDir()) {
				@rmdir($item->getPathname());
			} else {
				@unlink($item->getPathname());
			}
		}

		@rmdir($directory);
	}
}

final class CachedGraphQLProbeExtension extends AbstractExtension
{
	public static int $configureCalls = 0;

	public static function reset(): void
	{
		self::$configureCalls = 0;
		CachedGraphQLSecretReportResolver::$calls = 0;
	}

	public function register(Init $init): void
	{
		$init->on(DataDefinitionConfigureEvent::class, [$this, 'onConfigure']);
	}

	public function onConfigure(DataDefinitionConfigureEvent $event): void
	{
		self::$configureCalls++;

		$event->definitions->collection('badge')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('account_id', 'int')->end()
			->field('label', 'string')->end()
			->end();

		$event->definitions->collection('account')
			->policy(AllowAllPolicy::class)
			->use(Timestamps::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->validation('required')->end()
			->field('email', 'string')
				->metadata('gql::type', 'Email!')
				->metadata('gql::inputType', 'Email')
				->end()
			->field('display_name', 'string')->nullable(true)
				->metadata('gql::resolver', 'account.display_name')
				->end()
			->hasMany('badges', 'badge')
				->innerKey('id')
				->outerKey('account_id')
				->metadata('gql::resolver', 'account.badges')
				->end()
			->end();

		$event->definitions->collection('report')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('summary', 'string')->end()
			->metadata('gql::resolver::findAll', 'report.findAll')
			->end();

		$event->definitions->collection('secret_report')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->metadata('gql::resolver::findAll', 'secret_report.findAll')
			->end();
	}
}

final class CachedGraphQLEmailScalar extends ScalarType
{
	public string $name = 'Email';

	public function serialize(mixed $value): string
	{
		return strtolower((string) $value);
	}

	public function parseValue(mixed $value): string
	{
		$email = strtolower(trim((string) $value));
		if (! str_contains($email, '@')) {
			throw new Error('Invalid email address.');
		}

		return $email;
	}

	public function parseLiteral(Node $valueNode, ?array $variables = null): string
	{
		if (! $valueNode instanceof StringValueNode) {
			throw new Error('Email literal must be a string.');
		}

		return $this->parseValue($valueNode->value);
	}
}

final class CachedGraphQLReportResolver
{
	/**
	 * @param array<string, mixed> $args
	 * @return array{items: list<object>, totalCount: int}
	 */
	public function __invoke(array $args, mixed $context = null): array
	{
		return [
			'items' => [(object) ['id' => 1, 'summary' => 'cached-report-summary']],
			'totalCount' => 1,
		];
	}
}

final class CachedGraphQLSecretReportResolver
{
	public static int $calls = 0;

	/**
	 * @param array<string, mixed> $args
	 * @return array{items: list<object>, totalCount: int}
	 */
	public function __invoke(array $args, mixed $context = null): array
	{
		self::$calls++;

		return [
			'items' => [(object) ['id' => 1]],
			'totalCount' => 1,
		];
	}
}
