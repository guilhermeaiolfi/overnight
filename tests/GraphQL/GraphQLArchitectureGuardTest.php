<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;

/**
 * Keeps src/GraphQL strictly independent of individual behaviors, RestApi addons,
 * raw-PDO SQL mutation/query bypasses, direct persistence commands, and removed hooks.
 */
final class GraphQLArchitectureGuardTest extends TestCase
{
	/** @var list<string> */
	private const FORBIDDEN_FQCN_FRAGMENTS = [
		'ON\\DataIntegration\\Behavior\\SoftDeletes',
		'ON\\DataIntegration\\Behavior\\SoftDeletePermission',
		'ON\\DataIntegration\\Behavior\\TenantScoped',
		'ON\\DataIntegration\\Behavior\\Timestamps',
		'ON\\DataIntegration\\Behavior\\Blameable',
		'ON\\DataIntegration\\Behavior\\Slug',
		'ON\\DataIntegration\\Behavior\\Auditable',
		'ON\\DataIntegration\\Behavior\\FileUpload',
		'ON\\DataIntegration\\Behavior\\FilesCollection',
		'ON\\Storage\\',
		'ON\\RestApi\\',
		'ON\\DB\\DatabaseInterface',
		'ON\\DB\\DatabaseManager',
		'ON\\GraphQL\\Event\\BeforeMutation',
		'ON\\GraphQL\\Event\\AfterMutation',
		'ON\\Data\\ORM\\Persistence\\FlushExecutor',
		'ON\\Data\\ORM\\Persistence\\FlushCompiler',
		'ON\\Data\\ORM\\Persistence\\InsertCommand',
		'ON\\Data\\ORM\\Persistence\\UpdateCommand',
		'ON\\Data\\ORM\\Persistence\\DeleteCommand',
		'ON\\Data\\Definition\\Relation\\M2MRelation',
	];

	/** @var list<string> */
	private const FORBIDDEN_BARE_SYMBOLS = [
		'BeforeMutation',
		'AfterMutation',
		'RevisionAddon',
		'PDO',
		'resolveNestedCreateWithChildPreparation',
		'getThrough',
		'getThroughCollection',
		'getThroughInnerKey',
		'getThroughOuterKey',
		'lastInsertId',
		'beginTransaction',
		'SAVEPOINT',
	];

	/** @var list<string> */
	private const FORBIDDEN_SUBSTRINGS = [
		'gql::authorize',
		'INSERT INTO',
		'DELETE FROM',
	];

	public function testProductionGraphQLCodeIsBehaviorIndependentAndFreeOfLegacyBypasses(): void
	{
		$root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'GraphQL';
		$violations = [];

		foreach ($this->phpFiles($root) as $file) {
			$relative = substr($file, strlen(dirname(__DIR__, 2)) + 1);
			$contents = file_get_contents($file);
			self::assertNotFalse($contents);

			foreach (self::FORBIDDEN_FQCN_FRAGMENTS as $symbol) {
				if (str_contains($contents, $symbol)) {
					$violations[] = sprintf('%s references %s', $relative, $symbol);
				}
			}

			foreach (self::FORBIDDEN_BARE_SYMBOLS as $symbol) {
				if (preg_match('/\b' . preg_quote($symbol, '/') . '\b/', $contents) === 1) {
					$violations[] = sprintf('%s references %s', $relative, $symbol);
				}
			}

			foreach (self::FORBIDDEN_SUBSTRINGS as $fragment) {
				if (str_contains($contents, $fragment)) {
					$violations[] = sprintf('%s contains forbidden fragment %s', $relative, $fragment);
				}
			}
		}

		self::assertSame([], $violations, "Forbidden GraphQL symbols found:\n" . implode("\n", $violations));
	}

	public function testLegacyGraphQLEventFilesAreGone(): void
	{
		$root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'GraphQL';
		$forbiddenPaths = [
			'Event/BeforeMutation.php',
			'Event/AfterMutation.php',
		];

		$existing = [];
		foreach ($forbiddenPaths as $path) {
			if (is_file($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path))) {
				$existing[] = $path;
			}
		}

		self::assertSame([], $existing, 'Legacy GraphQL files still present: ' . implode(', ', $existing));
	}

	/**
	 * @return iterable<string>
	 */
	private function phpFiles(string $root): iterable
	{
		$iterator = new RegexIterator(
			new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)),
			'/\.php$/',
		);

		foreach ($iterator as $file) {
			yield $file->getPathname();
		}
	}
}
