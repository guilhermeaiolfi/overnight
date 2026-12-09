<?php

declare(strict_types=1);

namespace ON\Composer;

use Composer\Json\JsonFile;
use Composer\Package\Package;
use Composer\Script\Event;
use Composer\Util\Filesystem;
use Composer\Util\Platform;

final class LocalPackages
{
	private const PACKAGES = [
		'guilhermeaiolfi/overnight' => 'ON_OVERNIGHT_PATH',
		'guilhermeaiolfi/overnight-data' => 'ON_DATA_PATH',
	];

	public static function configure(Event $event): void
	{
		if (! $event->isDevMode() || getenv('CI')) {
			return;
		}

		$root = Platform::getCwd();
		$composer = $event->getComposer();
		$filesystem = new Filesystem();
		foreach ($composer->getRepositoryManager()->getLocalRepository()->getCanonicalPackages() as $package) {
			if (! $package instanceof Package) {
				continue;
			}

			$resolved = self::resolveCheckout($package->getName(), $root);
			if ($resolved === null) {
				continue;
			}

			$manifestPath = rtrim($resolved['checkout'], '/\\') . DIRECTORY_SEPARATOR . 'composer.json';
			if (! is_file($manifestPath)) {
				if ($resolved['explicit']) {
					$event->getIO()->writeError(
						'<comment>Skipping ' . $package->getName() . ' from ' . $resolved['label'] . ': composer.json not found.</comment>'
					);
				}

				continue;
			}

			$manifest = (new JsonFile($manifestPath))->read();
			if (! is_array($manifest) || ($manifest['name'] ?? null) !== $package->getName() || ! is_array($manifest['autoload'] ?? null)) {
				if ($resolved['explicit']) {
					$event->getIO()->writeError(
						'<comment>Skipping ' . $package->getName() . ' from ' . $resolved['label'] . ': invalid composer.json manifest or autoload configuration.</comment>'
					);
				}

				continue;
			}

			$installed = $composer->getInstallationManager()->getInstallPath($package);
			if (! is_string($installed) || $installed === '') {
				if ($resolved['explicit']) {
					$event->getIO()->writeError(
						'<comment>Skipping ' . $package->getName() . ' from ' . $resolved['label'] . ': install path not found.</comment>'
					);
				}

				continue;
			}

			$path = $filesystem->findShortestPath($installed, $resolved['checkout'], directories: true, preferRelative: true);
			if ($filesystem->isAbsolutePath($path)) {
				if ($resolved['explicit']) {
					$event->getIO()->writeError(
						'<comment>Skipping ' . $package->getName() . ' from ' . $resolved['label'] . ': path must be on the same filesystem/drive as vendor.</comment>'
					);
				}

				continue;
			}

			// Composer resolves dependency autoload paths relative to the installed package.
			$package->setAutoload(self::rewriteAutoload($manifest['autoload'], $path));
			$event->getIO()->writeError('<info>Loading ' . $package->getName() . ' from ' . $resolved['label'] . '</info>');
		}
	}

	/**
	 * @return array{checkout: string, label: string, explicit: bool}|null
	 */
	public static function resolveCheckout(string $packageName, string $root, ?string $configuredPath = null): ?array
	{
		$envVar = self::PACKAGES[$packageName] ?? null;
		if ($envVar === null) {
			return null;
		}

		$configured = $configuredPath;
		if ($configured === null) {
			$envValue = getenv($envVar);
			$configured = $envValue === false ? null : $envValue;
		}

		if ($configured !== null && trim($configured) !== '') {
			$trimmed = trim($configured);
			$isAbsolute = str_starts_with($trimmed, '/')
				|| str_starts_with($trimmed, '\\')
				|| preg_match('/^[A-Za-z]:[\\\\\/]/', $trimmed) === 1;
			$checkout = $isAbsolute
				? $trimmed
				: rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $trimmed;

			return [
				'checkout' => $checkout,
				'label' => $trimmed,
				'explicit' => true,
			];
		}

		$directory = 'packages/' . basename($packageName);
		$checkout = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $directory;
		if (is_dir($checkout)) {
			return [
				'checkout' => $checkout,
				'label' => $directory,
				'explicit' => false,
			];
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $autoload
	 * @return array<string, mixed>
	 */
	public static function rewriteAutoload(array $autoload, string $relativePath): array
	{
		$base = rtrim($relativePath, '/\\');
		array_walk_recursive($autoload, static function (mixed &$entry) use ($base): void {
			if (! is_string($entry)) {
				return;
			}

			$trimmed = ltrim($entry, '/\\');
			$entry = $base === '' ? $trimmed : $base . '/' . $trimmed;
		});

		return $autoload;
	}
}
