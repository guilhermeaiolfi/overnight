<?php

declare(strict_types=1);

namespace ON\Storage\Driver;

use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use ON\Storage\Exception\FileNotFoundException;
use ON\Storage\Exception\InvalidStorageKeyException;
use ON\Storage\Exception\StorageException;
use ON\Storage\StorageDriverInterface;
use ON\Storage\StorageEntry;
use ON\Storage\StorageKey;
use Psr\Http\Message\StreamInterface;
use Throwable;

final class FlysystemStorageDriver implements StorageDriverInterface
{
	private readonly FilesystemOperator $filesystem;

	public function __construct(
		object $filesystem,
		private readonly ?string $baseUrl = null,
	) {
		if (! interface_exists(FilesystemOperator::class)) {
			throw new StorageException(
				'Flysystem storage driver requires "league/flysystem". Install it with: composer require league/flysystem',
			);
		}

		if (! $filesystem instanceof FilesystemOperator) {
			throw new InvalidArgumentException(sprintf(
				'Flysystem filesystem must implement %s.',
				FilesystemOperator::class,
			));
		}

		$this->filesystem = $filesystem;
	}

	/**
	 * @param array<string, mixed> $config
	 */
	public static function fromAdapter(object $adapter, array $config = [], ?string $baseUrl = null): self
	{
		if (! class_exists(Filesystem::class) || ! interface_exists(FilesystemAdapter::class)) {
			throw new StorageException(
				'Flysystem storage driver requires "league/flysystem". Install it with: composer require league/flysystem',
			);
		}

		if (! $adapter instanceof FilesystemAdapter) {
			throw new InvalidArgumentException(sprintf(
				'Flysystem adapter must implement %s.',
				FilesystemAdapter::class,
			));
		}

		return new self(new Filesystem($adapter, $config), $baseUrl);
	}

	public function put(string $key, string|StreamInterface $contents, array $options = []): void
	{
		if ($contents instanceof StreamInterface) {
			$this->putStream($key, $contents, $options);

			return;
		}

		$normalized = StorageKey::normalize($key);

		try {
			$this->filesystem->write($normalized, $contents, $options);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	public function putStream(string $key, mixed $stream, array $options = []): void
	{
		if (! is_resource($stream) && ! $stream instanceof StreamInterface) {
			throw new InvalidArgumentException('Storage stream must be a PHP stream resource or PSR-7 StreamInterface.');
		}

		$normalized = StorageKey::normalize($key);
		$temp = null;

		try {
			if ($stream instanceof StreamInterface) {
				if ($stream->isSeekable()) {
					$stream->rewind();
				}

				$resource = $stream->detach();
				if (is_resource($resource)) {
					try {
						$this->filesystem->writeStream($normalized, $resource, $options);
					} finally {
						@fclose($resource);
					}

					return;
				}

				$temp = @fopen('php://temp', 'w+b');
				if ($temp === false) {
					throw new StorageException('Unable to allocate temporary stream buffer.');
				}

				while (! $stream->eof()) {
					$chunk = $stream->read(8192);
					if ($chunk === '') {
						break;
					}
					if (@fwrite($temp, $chunk) === false) {
						throw new StorageException('Unable to buffer stream for Flysystem write.');
					}
				}
				@rewind($temp);
				$this->filesystem->writeStream($normalized, $temp, $options);

				return;
			}

			$meta = stream_get_meta_data($stream);
			if ($meta['seekable']) {
				@rewind($stream);
			}

			$this->filesystem->writeStream($normalized, $stream, $options);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		} finally {
			if (is_resource($temp)) {
				@fclose($temp);
			}
		}
	}

	public function get(string $key): string
	{
		$normalized = StorageKey::normalize($key);

		try {
			return $this->filesystem->read($normalized);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	public function readStream(string $key): StreamInterface
	{
		$normalized = StorageKey::normalize($key);

		try {
			$resource = $this->filesystem->readStream($normalized);

			return new Stream($resource);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	public function delete(string $key): void
	{
		$normalized = StorageKey::normalize($key);

		try {
			$this->filesystem->delete($normalized);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	public function exists(string $key): bool
	{
		$normalized = StorageKey::normalize($key);

		try {
			return $this->filesystem->fileExists($normalized);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	public function size(string $key): int
	{
		$normalized = StorageKey::normalize($key);

		try {
			return $this->filesystem->fileSize($normalized);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	public function mimeType(string $key): ?string
	{
		$normalized = StorageKey::normalize($key);

		try {
			$mime = $this->filesystem->mimeType($normalized);

			return $mime === '' ? null : $mime;
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	public function lastModified(string $key): int
	{
		$normalized = StorageKey::normalize($key);

		try {
			return $this->filesystem->lastModified($normalized);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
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

		try {
			$this->filesystem->copy($sourceKey, $destKey);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $sourceKey);
		}
	}

	public function move(string $source, string $destination): void
	{
		$sourceKey = StorageKey::normalize($source);
		$destKey = StorageKey::normalize($destination);

		try {
			$this->filesystem->move($sourceKey, $destKey);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $sourceKey);
		}
	}

	public function createDirectory(string $directory): void
	{
		$normalized = StorageKey::normalizeDirectory($directory);

		try {
			$this->filesystem->createDirectory($normalized);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	public function deleteDirectory(string $directory): void
	{
		$normalized = StorageKey::normalizeDirectory($directory);
		if ($normalized === '') {
			throw new InvalidStorageKeyException('Cannot delete the storage root directory.');
		}

		try {
			$this->filesystem->deleteDirectory($normalized);
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	/**
	 * @return list<StorageEntry>
	 */
	public function listContents(string $directory = '', bool $recursive = false): iterable
	{
		$normalized = StorageKey::normalizeDirectory($directory);

		try {
			$listing = $this->filesystem->listContents($normalized, $recursive);
			$entries = [];
			/** @var StorageAttributes $attributes */
			foreach ($listing as $attributes) {
				$entries[] = new StorageEntry(
					path: $attributes->path(),
					isDirectory: $attributes instanceof DirectoryAttributes || $attributes->isDir(),
					size: $attributes instanceof FileAttributes ? $attributes->fileSize() : null,
					lastModified: $attributes->lastModified(),
				);
			}

			usort($entries, static fn (StorageEntry $left, StorageEntry $right): int => $left->path <=> $right->path);

			return $entries;
		} catch (Throwable $exception) {
			throw $this->translateException($exception, $normalized);
		}
	}

	private function translateException(Throwable $exception, string $key): StorageException
	{
		if ($exception instanceof StorageException) {
			return $exception;
		}

		if (
			(class_exists(UnableToReadFile::class) && $exception instanceof UnableToReadFile)
			|| (class_exists(UnableToRetrieveMetadata::class) && $exception instanceof UnableToRetrieveMetadata)
		) {
			return new FileNotFoundException(sprintf('Storage key "%s" was not found.', $key), 0, $exception);
		}

		if (interface_exists(FilesystemException::class) && $exception instanceof FilesystemException) {
			return new StorageException($exception->getMessage(), 0, $exception);
		}

		return new StorageException($exception->getMessage(), 0, $exception);
	}
}
