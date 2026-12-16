<?php

declare(strict_types=1);

namespace ON\Storage\Driver;

use FilesystemIterator;
use finfo;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use ON\FS\DirectoryPathInterface;
use ON\FS\Path;
use ON\FS\PathFile;
use ON\FS\PathRegistry;
use ON\Storage\Exception\FileNotFoundException;
use ON\Storage\Exception\InvalidStorageKeyException;
use ON\Storage\Exception\StorageException;
use ON\Storage\StorageDriverInterface;
use ON\Storage\StorageEntry;
use ON\Storage\StorageKey;
use Psr\Http\Message\StreamInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class LocalStorageDriver implements StorageDriverInterface
{
	public function __construct(
		private readonly DirectoryPathInterface $root,
		private readonly ?string $baseUrl = null,
		private readonly int $directoryPermissions = 0755,
		private readonly int $filePermissions = 0644,
	) {
	}

	public static function fromPathRegistry(
		PathRegistry $paths,
		string $path = 'var',
		?string $subpath = null,
		?string $baseUrl = null,
		int $directoryPermissions = 0755,
		int $filePermissions = 0644,
	): self {
		$directory = $paths->get($path);
		if ($subpath !== null && $subpath !== '') {
			$normalized = StorageKey::normalizeDirectory($subpath);
			if ($normalized !== '') {
				$directory = $directory->append(str_replace('/', DIRECTORY_SEPARATOR, $normalized));
			}
		}

		return new self($directory, $baseUrl, $directoryPermissions, $filePermissions);
	}

	public function getRoot(): DirectoryPathInterface
	{
		return $this->root;
	}

	public function resolvePath(string $key): string
	{
		$normalized = StorageKey::normalize($key);
		$target = PathFile::from(str_replace('/', DIRECTORY_SEPARATOR, $normalized), $this->root)->getAbsolutePath();
		$this->assertContainedInRoot($target);

		return $target;
	}

	public function put(string $key, string|StreamInterface $contents, array $options = []): void
	{
		if ($contents instanceof StreamInterface) {
			$this->putStream($key, $contents, $options);

			return;
		}

		$target = $this->resolvePath($key);
		$this->ensureDirectory(dirname($target));
		$this->assertWritableTarget($target);

		$tmp = $this->createTempFile($target);
		$written = @file_put_contents($tmp, $contents);
		if ($written === false || $written !== strlen($contents)) {
			@unlink($tmp);

			throw new StorageException(sprintf('Unable to write storage key "%s".', $key));
		}

		$this->commitTempFile($tmp, $target, $key);
	}

	public function putStream(string $key, mixed $stream, array $options = []): void
	{
		if (! is_resource($stream) && ! $stream instanceof StreamInterface) {
			throw new InvalidArgumentException('Storage stream must be a PHP stream resource or PSR-7 StreamInterface.');
		}

		$target = $this->resolvePath($key);
		$this->ensureDirectory(dirname($target));
		$this->assertWritableTarget($target);

		$tmp = $this->createTempFile($target);
		$handle = @fopen($tmp, 'wb');
		if ($handle === false) {
			throw new StorageException(sprintf('Unable to create temporary file for storage key "%s".', $key));
		}

		try {
			if ($stream instanceof StreamInterface) {
				if ($stream->isSeekable()) {
					$stream->rewind();
				}

				while (! $stream->eof()) {
					$chunk = $stream->read(8192);
					if ($chunk === '') {
						break;
					}
					if (@fwrite($handle, $chunk) === false) {
						throw new StorageException(sprintf('Failed writing stream chunk for storage key "%s".', $key));
					}
				}
			} else {
				$meta = stream_get_meta_data($stream);
				if ($meta['seekable']) {
					@rewind($stream);
				}

				if (@stream_copy_to_stream($stream, $handle) === false) {
					throw new StorageException(sprintf('Failed copying stream for storage key "%s".', $key));
				}
			}

			@fflush($handle);
		} catch (StorageException $exception) {
			@fclose($handle);
			@unlink($tmp);

			throw $exception;
		}

		@fclose($handle);
		$this->commitTempFile($tmp, $target, $key);
	}

	public function get(string $key): string
	{
		$path = $this->resolveExistingFile($key);
		$contents = @file_get_contents($path);
		if ($contents === false) {
			throw new StorageException(sprintf('Unable to read storage key "%s".', $key));
		}

		return $contents;
	}

	public function readStream(string $key): StreamInterface
	{
		$path = $this->resolveExistingFile($key);
		$resource = @fopen($path, 'rb');
		if ($resource === false) {
			throw new StorageException(sprintf('Unable to open stream for storage key "%s".', $key));
		}

		return new Stream($resource);
	}

	public function delete(string $key): void
	{
		$path = $this->resolvePath($key);
		if (! file_exists($path) && ! is_link($path)) {
			return;
		}

		if (is_dir($path)) {
			throw new StorageException(sprintf('Storage key "%s" points to a directory.', $key));
		}

		if (! @unlink($path)) {
			throw new StorageException(sprintf('Unable to delete storage key "%s".', $key));
		}
	}

	public function exists(string $key): bool
	{
		$path = $this->resolvePath($key);

		return ! is_link($path) && is_file($path);
	}

	public function size(string $key): int
	{
		$path = $this->resolveExistingFile($key);
		$size = @filesize($path);
		if ($size === false) {
			throw new StorageException(sprintf('Unable to determine size for storage key "%s".', $key));
		}

		return $size;
	}

	public function mimeType(string $key): ?string
	{
		$path = $this->resolveExistingFile($key);
		if (class_exists(finfo::class)) {
			$finfo = new finfo(FILEINFO_MIME_TYPE);
			$mime = $finfo->file($path);
			if (is_string($mime) && $mime !== '') {
				return $mime;
			}
		}

		$mime = function_exists('mime_content_type') ? @mime_content_type($path) : false;

		return is_string($mime) && $mime !== '' ? $mime : null;
	}

	public function lastModified(string $key): int
	{
		$path = $this->resolveExistingFile($key);
		$mtime = @filemtime($path);
		if ($mtime === false) {
			throw new StorageException(sprintf('Unable to determine last-modified timestamp for storage key "%s".', $key));
		}

		return $mtime;
	}

	public function url(string $key): ?string
	{
		$normalized = StorageKey::normalize($key);
		if ($this->baseUrl === null) {
			return null;
		}

		return rtrim($this->baseUrl, '/') . '/' . $normalized;
	}

	public function copy(string $source, string $destination): void
	{
		$sourceKey = StorageKey::normalize($source);
		$destKey = StorageKey::normalize($destination);
		$sourcePath = $this->resolveExistingFile($sourceKey);

		if ($sourceKey === $destKey) {
			return;
		}

		$handle = @fopen($sourcePath, 'rb');
		if ($handle === false) {
			throw new StorageException(sprintf('Unable to read storage key "%s" for copy.', $source));
		}

		try {
			$this->putStream($destKey, $handle);
		} finally {
			@fclose($handle);
		}
	}

	public function move(string $source, string $destination): void
	{
		$sourceKey = StorageKey::normalize($source);
		$destKey = StorageKey::normalize($destination);
		$sourcePath = $this->resolveExistingFile($sourceKey);

		if ($sourceKey === $destKey) {
			return;
		}

		$destPath = $this->resolvePath($destKey);
		$this->ensureDirectory(dirname($destPath));
		$this->assertWritableTarget($destPath);

		if (@rename($sourcePath, $destPath)) {
			return;
		}

		$this->copy($sourceKey, $destKey);
		$this->delete($sourceKey);
	}

	public function createDirectory(string $directory): void
	{
		$path = $this->resolveDirectoryPath($directory, allowEmpty: true);
		$this->ensureDirectory($path);
	}

	public function deleteDirectory(string $directory): void
	{
		$normalized = StorageKey::normalizeDirectory($directory);
		if ($normalized === '') {
			throw new InvalidStorageKeyException('Cannot delete the storage root directory.');
		}

		$path = $this->resolveDirectoryPath($normalized, allowEmpty: false);
		if (! file_exists($path) && ! is_link($path)) {
			return;
		}

		if (is_link($path)) {
			@unlink($path);

			return;
		}

		if (! is_dir($path)) {
			throw new StorageException(sprintf('Storage path "%s" is not a directory.', $directory));
		}

		$this->removeDirectoryTree($path);
	}

	/**
	 * @return list<StorageEntry>
	 */
	public function listContents(string $directory = '', bool $recursive = false): iterable
	{
		$normalized = StorageKey::normalizeDirectory($directory);
		$basePath = $this->resolveDirectoryPath($normalized, allowEmpty: true);

		if (! is_dir($basePath)) {
			return [];
		}

		$rootAbs = rtrim($this->root->getAbsolutePath(), '/\\');
		$entries = [];

		if ($recursive) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($basePath, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::SELF_FIRST,
			);
		} else {
			$iterator = new FilesystemIterator($basePath, FilesystemIterator::SKIP_DOTS);
		}

		/** @var SplFileInfo $item */
		foreach ($iterator as $item) {
			$pathname = $item->getPathname();
			if ($item->isLink() || is_link($pathname)) {
				continue;
			}

			try {
				$this->assertContainedInRoot($pathname);
			} catch (InvalidStorageKeyException) {
				continue;
			}

			$relative = ltrim(str_replace('\\', '/', substr($pathname, strlen($rootAbs))), '/');
			if ($relative === '') {
				continue;
			}

			$isDir = $item->isDir();
			$size = $isDir ? null : ($item->getSize() === false ? null : (int) $item->getSize());
			$mtime = $item->getMTime();

			$entries[] = new StorageEntry(
				path: $relative,
				isDirectory: $isDir,
				size: $size,
				lastModified: $mtime === false ? null : $mtime,
			);
		}

		usort($entries, static fn (StorageEntry $left, StorageEntry $right): int => $left->path <=> $right->path);

		return $entries;
	}

	private function resolveExistingFile(string $key): string
	{
		$path = $this->resolvePath($key);
		if (is_link($path) || ! is_file($path)) {
			throw new FileNotFoundException(sprintf('Storage key "%s" was not found.', $key));
		}

		return $path;
	}

	private function resolveDirectoryPath(string $directory, bool $allowEmpty): string
	{
		$normalized = StorageKey::normalizeDirectory($directory);
		$rootAbs = rtrim($this->root->getAbsolutePath(), '/\\');

		if ($normalized === '') {
			if (! $allowEmpty) {
				throw new InvalidStorageKeyException('Storage directory must be a non-empty relative path.');
			}

			return $rootAbs;
		}

		$target = Path::from(str_replace('/', DIRECTORY_SEPARATOR, $normalized), $this->root)->getAbsolutePath();
		$this->assertContainedInRoot($target);

		return $target;
	}

	private function assertWritableTarget(string $target): void
	{
		$this->assertContainedInRoot($target);
		if (is_link($target)) {
			throw new InvalidStorageKeyException('Storage path must not target a symbolic link.');
		}
		if (is_dir($target)) {
			throw new StorageException(sprintf('Storage target "%s" is an existing directory.', $target));
		}
	}

	private function ensureDirectory(string $directory): void
	{
		$this->assertContainedInRoot($directory, allowExactRoot: true);
		if (is_link($directory)) {
			throw new InvalidStorageKeyException('Storage directory path must not traverse symbolic links.');
		}

		if (is_dir($directory)) {
			return;
		}

		if (file_exists($directory)) {
			throw new StorageException(sprintf('Storage directory "%s" conflicts with an existing file.', $directory));
		}

		if (! @mkdir($directory, $this->directoryPermissions, true) && ! is_dir($directory)) {
			throw new StorageException(sprintf('Unable to create storage directory "%s".', $directory));
		}

		$this->assertContainedInRoot($directory, allowExactRoot: true);
	}

	private function createTempFile(string $target): string
	{
		return dirname($target) . DIRECTORY_SEPARATOR . '.tmp-' . bin2hex(random_bytes(8));
	}

	private function commitTempFile(string $tmp, string $target, string $key): void
	{
		if (DIRECTORY_SEPARATOR !== '\\') {
			@chmod($tmp, $this->filePermissions);
		}

		if (! @rename($tmp, $target)) {
			@unlink($tmp);

			throw new StorageException(sprintf('Unable to persist storage key "%s".', $key));
		}
	}

	private function removeDirectoryTree(string $directory): void
	{
		$items = @scandir($directory);
		if ($items === false) {
			throw new StorageException(sprintf('Unable to inspect storage directory "%s".', $directory));
		}

		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			$child = $directory . DIRECTORY_SEPARATOR . $item;
			if (is_link($child) || ! is_dir($child)) {
				if (! @unlink($child)) {
					throw new StorageException(sprintf('Unable to remove storage entry "%s".', $child));
				}

				continue;
			}

			$this->removeDirectoryTree($child);
		}

		if (! @rmdir($directory)) {
			throw new StorageException(sprintf('Unable to remove storage directory "%s".', $directory));
		}
	}

	private function assertContainedInRoot(string $absolutePath, bool $allowExactRoot = false): void
	{
		$rootAbs = rtrim($this->root->getAbsolutePath(), '/\\');
		$prefix = $rootAbs . DIRECTORY_SEPARATOR;
		$isExactRoot = $allowExactRoot && $absolutePath === $rootAbs;

		if (! $isExactRoot && ! str_starts_with($absolutePath, $prefix)) {
			throw new InvalidStorageKeyException('Storage path escapes the configured disk root.');
		}

		for ($cursor = $absolutePath; $cursor !== $rootAbs; $cursor = dirname($cursor)) {
			if (is_link($cursor)) {
				throw new InvalidStorageKeyException('Storage path must not traverse symbolic links.');
			}

			if (dirname($cursor) === $cursor) {
				break;
			}
		}

		$realRoot = realpath($rootAbs);
		if ($realRoot === false) {
			return;
		}

		$realPrefix = rtrim($realRoot, '/\\') . DIRECTORY_SEPARATOR;
		for ($cursor = $absolutePath; ; $cursor = dirname($cursor)) {
			$realPath = realpath($cursor);
			if ($realPath !== false) {
				if ($realPath !== $realRoot && ! str_starts_with($realPath, $realPrefix)) {
					throw new InvalidStorageKeyException('Storage path escapes the configured disk root.');
				}

				return;
			}

			if ($cursor === $rootAbs || dirname($cursor) === $cursor) {
				return;
			}
		}
	}
}
