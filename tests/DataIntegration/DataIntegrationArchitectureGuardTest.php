<?php

declare(strict_types=1);

namespace Tests\ON\DataIntegration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;

/**
 * Keeps src/DataIntegration core independent of individual behaviors and ON\Storage.
 */
final class DataIntegrationArchitectureGuardTest extends TestCase
{
	/** @var list<string> */
	private const FORBIDDEN_CORE_FRAGMENTS = [
		'ON\\Data\\Behavior\\Auditable',
		'ON\\Data\\Behavior\\Blameable',
		'ON\\Data\\Behavior\\Slug',
		'ON\\Data\\Behavior\\SoftDeletePermission',
		'ON\\Data\\Behavior\\SoftDeletes',
		'ON\\Data\\Behavior\\TenantScoped',
		'ON\\Data\\Behavior\\Timestamps',
		'ON\\DataIntegration\\Behavior\\FileUpload',
		'ON\\DataIntegration\\Behavior\\Upload\\',
		'ON\\Storage\\',
	];

	public function testDataIntegrationCoreDoesNotDependOnIndividualBehaviorsOrStorage(): void
	{
		$root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'DataIntegration';
		$behaviorPrefix = $root . DIRECTORY_SEPARATOR . 'Behavior' . DIRECTORY_SEPARATOR;
		$violations = [];

		$iterator = new RegexIterator(
			new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)),
			'/\.php$/',
		);

		foreach ($iterator as $file) {
			$path = $file->getPathname();
			if (str_starts_with($path, $behaviorPrefix)) {
				continue;
			}

			$relative = substr($path, strlen(dirname(__DIR__, 2)) + 1);
			$contents = file_get_contents($path);
			self::assertNotFalse($contents);

			foreach (self::FORBIDDEN_CORE_FRAGMENTS as $fragment) {
				if (str_contains($contents, $fragment)) {
					$violations[] = sprintf('%s references %s', $relative, $fragment);
				}
			}
		}

		self::assertSame([], $violations, "Forbidden core dependencies found:\n" . implode("\n", $violations));
	}

	public function testSupersededLegacyAuthAndDataIntegrationFilesAreRemoved(): void
	{
		$src = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src';
		$removed = [
			'Auth/AbstractPolicy.php',
			'Auth/Action.php',
			'Auth/AllowAllPolicy.php',
			'Auth/CollectionPolicyInterface.php',
			'Auth/PolicyGate.php',
			'Auth/PolicyResolver.php',
			'Auth/TenantResolverInterface.php',
			'Auth/Exception/AccessDeniedException.php',
			'DataIntegration/AuthorizedSelection.php',
			'DataIntegration/Behavior.php',
			'DataIntegration/BehaviorResolver.php',
			'DataIntegration/CollectionReader.php',
			'DataIntegration/CollectionWriter.php',
			'DataIntegration/FlushHooks.php',
			'DataIntegration/OperationContext.php',
			'DataIntegration/QueryScopePlanner.php',
			'DataIntegration/RegistryBehavior.php',
			'DataIntegration/RepositoryManager.php',
			'DataIntegration/WriteGraph.php',
			'DataIntegration/Container/DataRuntimeProvider.php',
			'DataIntegration/Behavior/ActorId.php',
			'DataIntegration/Behavior/Auditable.php',
			'DataIntegration/Behavior/Blameable.php',
			'DataIntegration/Behavior/Clock.php',
			'DataIntegration/Behavior/Slug.php',
			'DataIntegration/Behavior/SoftDeletePermission.php',
			'DataIntegration/Behavior/SoftDeletes.php',
			'DataIntegration/Behavior/TenantScoped.php',
			'DataIntegration/Behavior/Timestamps.php',
		];

		foreach ($removed as $relative) {
			self::assertFileDoesNotExist(
				$src . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative),
				sprintf('Legacy file src/%s must remain removed.', $relative),
			);
		}
	}
}
