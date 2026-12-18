<?php

declare(strict_types=1);

namespace ON\DataIntegration\Definition;

use function bin2hex;
use function clearstatcache;
use function dirname;
use function file_put_contents;
use function function_exists;
use function is_array;
use function is_dir;
use function is_file;
use const LOCK_EX;
use function mkdir;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Registry;
use function opcache_invalidate;
use ParseError;
use function random_bytes;
use function rename;
use RuntimeException;
use function sprintf;
use function unlink;
use function var_export;

final class DefinitionCache
{
	public const int CACHE_VERSION = 2;

	public function __construct(
		private readonly string $file,
	) {
	}

	public function getFile(): string
	{
		return $this->file;
	}

	public function exists(): bool
	{
		clearstatcache(true, $this->file);

		return is_file($this->file);
	}

	/**
	 * Load cached canonical {@see Registry::toArray()} payload, or return null when the cache
	 * is missing, malformed, or uses a stale framework or ON\Data format version.
	 *
	 * @return array<string, mixed>|null
	 */
	public function load(): ?array
	{
		if (! $this->exists()) {
			return null;
		}

		try {
			$data = require $this->file;
		} catch (ParseError) {
			return null;
		}
		if (! is_array($data) || ($data['version'] ?? null) !== self::CACHE_VERSION) {
			return null;
		}

		$registry = $data['registry'] ?? null;
		if (! self::isCanonicalRegistryPayload($registry)) {
			return null;
		}

		/** @var array<string, mixed> $registry */
		return $registry;
	}

	/**
	 * Persist a canonical {@see Registry::toArray()} payload atomically wrapped
	 * in the versioned framework cache envelope.
	 *
	 * @param array<string, mixed> $definitions
	 */
	public function write(array $definitions): void
	{
		if (! self::isCanonicalRegistryPayload($definitions)) {
			throw new InvalidDefinitionDataException(sprintf(
				'DefinitionCache::write() requires a canonical %s::toArray() payload (kind "%s", version %d).',
				Registry::class,
				Registry::FORMAT_KIND,
				Registry::FORMAT_VERSION,
			));
		}

		$directory = dirname($this->file);
		if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
			throw new RuntimeException(sprintf('Unable to create definition cache directory "%s".', $directory));
		}

		$payload = [
			'version' => self::CACHE_VERSION,
			'registry' => $definitions,
		];

		$tempFile = $this->file . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$content = "<?php\n\nreturn " . var_export($payload, true) . ";\n";

		if (file_put_contents($tempFile, $content, LOCK_EX) === false) {
			throw new RuntimeException(sprintf('Unable to write temporary definition cache file "%s".', $tempFile));
		}

		if (! @rename($tempFile, $this->file)) {
			@unlink($tempFile);

			throw new RuntimeException(sprintf('Unable to move definition cache file into place at "%s".', $this->file));
		}

		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($this->file, true);
		}
		clearstatcache(true, $this->file);
	}

	public function clear(): void
	{
		if (! @unlink($this->file) && is_file($this->file)) {
			throw new RuntimeException(sprintf('Unable to remove definition cache file "%s".', $this->file));
		}

		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($this->file, true);
		}
		clearstatcache(true, $this->file);
	}

	private static function isCanonicalRegistryPayload(mixed $payload): bool
	{
		return is_array($payload)
			&& ($payload['kind'] ?? null) === Registry::FORMAT_KIND
			&& ($payload['version'] ?? null) === Registry::FORMAT_VERSION
			&& is_array($payload['collections'] ?? null);
	}
}
