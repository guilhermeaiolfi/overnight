<?php

declare(strict_types=1);

namespace League\Flysystem;

use RuntimeException;
use Throwable;

interface FilesystemException extends Throwable
{
}

final class UnableToReadFile extends RuntimeException implements FilesystemException
{
}

final class UnableToRetrieveMetadata extends RuntimeException implements FilesystemException
{
}

final class UnableToWriteFile extends RuntimeException implements FilesystemException
{
}

interface StorageAttributes
{
	public function path(): string;

	public function isDir(): bool;

	public function lastModified(): ?int;
}

final class FileAttributes implements StorageAttributes
{
	public function __construct(
		private readonly string $path,
		private readonly ?int $fileSize = null,
		private readonly ?int $lastModified = null,
	) {
	}

	public function path(): string
	{
		return $this->path;
	}

	public function isDir(): bool
	{
		return false;
	}

	public function fileSize(): ?int
	{
		return $this->fileSize;
	}

	public function lastModified(): ?int
	{
		return $this->lastModified;
	}
}

final class DirectoryAttributes implements StorageAttributes
{
	public function __construct(
		private readonly string $path,
		private readonly ?int $lastModified = null,
	) {
	}

	public function path(): string
	{
		return $this->path;
	}

	public function isDir(): bool
	{
		return true;
	}

	public function lastModified(): ?int
	{
		return $this->lastModified;
	}
}

interface FilesystemAdapter
{
	public function read(string $path): string;
}

interface FilesystemOperator
{
	public function write(string $location, string $contents, array $config = []): void;

	public function writeStream(string $location, mixed $contents, array $config = []): void;

	public function read(string $location): string;

	public function readStream(string $location): mixed;

	public function delete(string $location): void;

	public function fileExists(string $location): bool;

	public function fileSize(string $location): int;

	public function mimeType(string $location): string;

	public function lastModified(string $location): int;

	public function copy(string $source, string $destination, array $config = []): void;

	public function move(string $source, string $destination, array $config = []): void;

	public function createDirectory(string $location, array $config = []): void;

	public function deleteDirectory(string $location): void;

	public function listContents(string $location, bool $deep = false): iterable;
}

final class Filesystem implements FilesystemOperator
{
	public function __construct(
		public readonly FilesystemAdapter $adapter,
		public readonly array $config = [],
	) {
	}

	/** @var array<string, array{contents: string, mtime: int, mime: string}> */
	public array $files = [];

	/** @var array<string, bool> */
	public array $directories = [];

	public function write(string $location, string $contents, array $config = []): void
	{
		$this->files[$location] = [
			'contents' => $contents,
			'mtime' => 1700000000,
			'mime' => $config['mimetype'] ?? 'text/plain',
		];
	}

	public function writeStream(string $location, mixed $contents, array $config = []): void
	{
		$data = stream_get_contents($contents);
		$this->write($location, $data === false ? '' : $data, $config);
	}

	public function read(string $location): string
	{
		if (! isset($this->files[$location])) {
			throw new UnableToReadFile("Missing {$location}");
		}

		return $this->files[$location]['contents'];
	}

	public function readStream(string $location): mixed
	{
		$contents = $this->read($location);
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, $contents);
		rewind($stream);

		return $stream;
	}

	public function delete(string $location): void
	{
		unset($this->files[$location]);
	}

	public function fileExists(string $location): bool
	{
		return isset($this->files[$location]);
	}

	public function fileSize(string $location): int
	{
		if (! isset($this->files[$location])) {
			throw new UnableToRetrieveMetadata("Missing {$location}");
		}

		return strlen($this->files[$location]['contents']);
	}

	public function mimeType(string $location): string
	{
		if (! isset($this->files[$location])) {
			throw new UnableToRetrieveMetadata("Missing {$location}");
		}

		return $this->files[$location]['mime'];
	}

	public function lastModified(string $location): int
	{
		if (! isset($this->files[$location])) {
			throw new UnableToRetrieveMetadata("Missing {$location}");
		}

		return $this->files[$location]['mtime'];
	}

	public function copy(string $source, string $destination, array $config = []): void
	{
		$this->write($destination, $this->read($source), $config);
	}

	public function move(string $source, string $destination, array $config = []): void
	{
		$this->copy($source, $destination, $config);
		$this->delete($source);
	}

	public function createDirectory(string $location, array $config = []): void
	{
		$this->directories[$location] = true;
	}

	public function deleteDirectory(string $location): void
	{
		unset($this->directories[$location]);
		$prefix = $location . '/';
		foreach (array_keys($this->files) as $path) {
			if (str_starts_with($path, $prefix)) {
				unset($this->files[$path]);
			}
		}
	}

	public function listContents(string $location, bool $deep = false): iterable
	{
		$entries = [];
		$prefix = $location === '' ? '' : rtrim($location, '/') . '/';

		foreach ($this->directories as $dir => $unused) {
			if ($prefix !== '' && ! str_starts_with($dir, $prefix)) {
				continue;
			}
			$rest = $prefix === '' ? $dir : substr($dir, strlen($prefix));
			if (! $deep && str_contains($rest, '/')) {
				continue;
			}
			$entries[] = new DirectoryAttributes($dir, 1700000000);
		}

		foreach ($this->files as $path => $file) {
			if ($prefix !== '' && ! str_starts_with($path, $prefix)) {
				continue;
			}
			$rest = $prefix === '' ? $path : substr($path, strlen($prefix));
			if (! $deep && str_contains($rest, '/')) {
				continue;
			}
			$entries[] = new FileAttributes($path, strlen($file['contents']), $file['mtime']);
		}

		return $entries;
	}
}
