<?php

declare(strict_types=1);

namespace ON\Storage;

use Psr\Http\Message\StreamInterface;

interface StorageDriverInterface
{
	/**
	 * @param array<string, mixed> $options
	 */
	public function put(string $key, string|StreamInterface $contents, array $options = []): void;

	/**
	 * @param resource|StreamInterface $stream
	 * @param array<string, mixed> $options
	 */
	public function putStream(string $key, mixed $stream, array $options = []): void;

	public function get(string $key): string;

	public function readStream(string $key): StreamInterface;

	public function delete(string $key): void;

	public function exists(string $key): bool;

	public function size(string $key): int;

	public function mimeType(string $key): ?string;

	public function lastModified(string $key): int;

	public function url(string $key): ?string;

	public function copy(string $source, string $destination): void;

	public function move(string $source, string $destination): void;

	public function createDirectory(string $directory): void;

	public function deleteDirectory(string $directory): void;

	/**
	 * @return iterable<StorageEntry>
	 */
	public function listContents(string $directory = '', bool $recursive = false): iterable;
}
