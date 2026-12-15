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
		'ON\\DataIntegration\\Behavior\\Auditable',
		'ON\\DataIntegration\\Behavior\\Blameable',
		'ON\\DataIntegration\\Behavior\\FilesCollection',
		'ON\\DataIntegration\\Behavior\\FileUpload',
		'ON\\DataIntegration\\Behavior\\Slug',
		'ON\\DataIntegration\\Behavior\\SoftDeletePermission',
		'ON\\DataIntegration\\Behavior\\SoftDeletes',
		'ON\\DataIntegration\\Behavior\\TenantScoped',
		'ON\\DataIntegration\\Behavior\\Timestamps',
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
}
