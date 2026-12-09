<?php

declare(strict_types=1);

namespace Tests\ON\Composer;

use FilesystemIterator;
use ON\Composer\LocalPackages;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class LocalPackagesTest extends TestCase
{
	private string $tempDir;
	/** @var array<string, string|false> */
	private array $originalEnv = [];

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-local-packages-' . bin2hex(random_bytes(8));
		mkdir($this->tempDir, 0755, true);

		foreach (['ON_DATA_PATH', 'ON_OVERNIGHT_PATH'] as $envVar) {
			$this->originalEnv[$envVar] = getenv($envVar);
			putenv($envVar);
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->originalEnv as $envVar => $value) {
			if ($value === false) {
				putenv($envVar);
			} else {
				putenv($envVar . '=' . $value);
			}
		}

		if (is_dir($this->tempDir)) {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ($items as $item) {
				$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
			}
			rmdir($this->tempDir);
		}
	}

	public function testResolveCheckoutResolvesExplicitRelativePathWithoutPackagesDirectory(): void
	{
		$this->assertDirectoryDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'packages');

		$expected = [
			'checkout' => $this->tempDir . DIRECTORY_SEPARATOR . '../ondata',
			'label' => '../ondata',
			'explicit' => true,
		];

		$this->assertSame($expected, LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir, '../ondata'));
		$this->assertSame($expected, LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir . DIRECTORY_SEPARATOR, '../ondata'));
	}

	public function testResolveCheckoutPreservesExplicitAbsolutePaths(): void
	{
		$this->assertSame(
			[
				'checkout' => '/tmp/ondata',
				'label' => '/tmp/ondata',
				'explicit' => true,
			],
			LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir, '/tmp/ondata')
		);

		$this->assertSame(
			[
				'checkout' => 'C:\\laragon\\www\\ondata',
				'label' => 'C:\\laragon\\www\\ondata',
				'explicit' => true,
			],
			LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir, 'C:\\laragon\\www\\ondata')
		);

		$this->assertSame(
			[
				'checkout' => 'C:/laragon/www/ondata',
				'label' => 'C:/laragon/www/ondata',
				'explicit' => true,
			],
			LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir, 'C:/laragon/www/ondata')
		);

		$this->assertSame(
			[
				'checkout' => '\\\\server\\share\\ondata',
				'label' => '\\\\server\\share\\ondata',
				'explicit' => true,
			],
			LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir, '\\\\server\\share\\ondata')
		);

		$this->assertSame(
			[
				'checkout' => $this->tempDir . DIRECTORY_SEPARATOR . '../ondata',
				'label' => '../ondata',
				'explicit' => true,
			],
			LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir, '  ../ondata  ')
		);
	}

	public function testResolveCheckoutExplicitEnvVarTakesPrecedenceOverPackagesDirectory(): void
	{
		mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR . 'overnight-data', 0755, true);
		mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR . 'overnight', 0755, true);

		$previousData = getenv('ON_DATA_PATH');
		$previousOvernight = getenv('ON_OVERNIGHT_PATH');
		putenv('ON_DATA_PATH=../custom-ondata');
		putenv('ON_OVERNIGHT_PATH=../custom-overnight');

		try {
			$this->assertSame(
				[
					'checkout' => $this->tempDir . DIRECTORY_SEPARATOR . '../custom-ondata',
					'label' => '../custom-ondata',
					'explicit' => true,
				],
				LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir)
			);

			$this->assertSame(
				[
					'checkout' => $this->tempDir . DIRECTORY_SEPARATOR . '../custom-overnight',
					'label' => '../custom-overnight',
					'explicit' => true,
				],
				LocalPackages::resolveCheckout('guilhermeaiolfi/overnight', $this->tempDir)
			);
		} finally {
			$previousData === false ? putenv('ON_DATA_PATH') : putenv('ON_DATA_PATH=' . $previousData);
			$previousOvernight === false ? putenv('ON_OVERNIGHT_PATH') : putenv('ON_OVERNIGHT_PATH=' . $previousOvernight);
		}
	}

	public function testResolveCheckoutFallsBackToPackagesDirectoryWhenEnvVarUnsetOrWhitespace(): void
	{
		mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR . 'overnight-data', 0755, true);

		$expected = [
			'checkout' => $this->tempDir . DIRECTORY_SEPARATOR . 'packages/overnight-data',
			'label' => 'packages/overnight-data',
			'explicit' => false,
		];

		$this->assertSame($expected, LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir));
		$this->assertSame($expected, LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir, ''));
		$this->assertSame($expected, LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir, '   '));

		$previousData = getenv('ON_DATA_PATH');
		putenv('ON_DATA_PATH=   ');

		try {
			$this->assertSame($expected, LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir));
		} finally {
			$previousData === false ? putenv('ON_DATA_PATH') : putenv('ON_DATA_PATH=' . $previousData);
		}
	}

	public function testResolveCheckoutReturnsNullForUnsupportedPackageOrMissingCheckout(): void
	{
		mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR . 'unknown', 0755, true);

		$this->assertNull(LocalPackages::resolveCheckout('vendor/unknown', $this->tempDir, '../something'));
		$this->assertNull(LocalPackages::resolveCheckout('vendor/unknown', $this->tempDir));
		$this->assertNull(LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir));
	}

	public function testResolveCheckoutReadsOnDataPathFromEnvironment(): void
	{
		$original = getenv('ON_DATA_PATH');
		putenv('ON_DATA_PATH=../ondata');

		try {
			$this->assertSame(
				[
					'checkout' => $this->tempDir . DIRECTORY_SEPARATOR . '../ondata',
					'label' => '../ondata',
					'explicit' => true,
				],
				LocalPackages::resolveCheckout('guilhermeaiolfi/overnight-data', $this->tempDir)
			);
		} finally {
			if ($original === false) {
				putenv('ON_DATA_PATH');
			} else {
				putenv('ON_DATA_PATH=' . $original);
			}
		}
	}

	public function testRewriteAutoloadPrefixesNestedPsr4AndFilesEntries(): void
	{
		$autoload = [
			'psr-4' => [
				'ON\\Data\\' => 'src/',
				'ON\\Data\\Extra\\' => ['/src/', '\\extra/'],
			],
			'files' => [
				'src/functions.php',
				'/src/helpers.php',
			],
		];

		$expected = [
			'psr-4' => [
				'ON\\Data\\' => '../../ondata/src/',
				'ON\\Data\\Extra\\' => ['../../ondata/src/', '../../ondata/extra/'],
			],
			'files' => [
				'../../ondata/src/functions.php',
				'../../ondata/src/helpers.php',
			],
		];

		$this->assertSame($expected, LocalPackages::rewriteAutoload($autoload, '../../ondata/'));
		$this->assertSame($expected, LocalPackages::rewriteAutoload($autoload, '../../ondata\\'));

		$strippedExpected = [
			'psr-4' => [
				'ON\\Data\\' => 'src/',
				'ON\\Data\\Extra\\' => ['src/', 'extra/'],
			],
			'files' => [
				'src/functions.php',
				'src/helpers.php',
			],
		];

		$this->assertSame($strippedExpected, LocalPackages::rewriteAutoload($autoload, ''));
		$this->assertSame($strippedExpected, LocalPackages::rewriteAutoload($autoload, '/'));
	}
}
