<?php

declare(strict_types=1);

namespace ON\Storage;

use ON\Storage\Exception\InvalidStorageKeyException;

final class StorageKey
{
	public static function normalize(string $key): string
	{
		if (trim($key) === '') {
			throw new InvalidStorageKeyException('Storage key must be a non-empty string.');
		}

		if (preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
			throw new InvalidStorageKeyException('Storage key must not contain control characters.');
		}

		if (str_contains($key, '\\')) {
			throw new InvalidStorageKeyException('Storage key must use forward slashes only.');
		}

		if (str_starts_with($key, '/') || str_ends_with($key, '/')) {
			throw new InvalidStorageKeyException('Storage key must be a relative path without leading or trailing slashes.');
		}

		if (preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $key) === 1) {
			throw new InvalidStorageKeyException('Storage key must not contain a scheme or drive prefix.');
		}

		$segments = explode('/', $key);
		foreach ($segments as $segment) {
			if (
				$segment === ''
				|| $segment === '.'
				|| $segment === '..'
				|| str_contains($segment, ':')
				|| rtrim($segment, ' .') !== $segment
			) {
				throw new InvalidStorageKeyException(sprintf('Storage key "%s" contains an invalid path segment.', $key));
			}
		}

		return implode('/', $segments);
	}

	public static function normalizeDirectory(string $directory): string
	{
		if ($directory === '' || $directory === '.' || $directory === '/') {
			return '';
		}

		if (preg_match('/[\x00-\x1F\x7F]/', $directory) === 1) {
			throw new InvalidStorageKeyException('Storage directory must not contain control characters.');
		}

		if (str_contains($directory, '\\')) {
			throw new InvalidStorageKeyException('Storage directory must use forward slashes only.');
		}

		if (str_starts_with($directory, '/')) {
			throw new InvalidStorageKeyException('Storage directory must be a relative path without a leading slash.');
		}

		$trimmed = rtrim($directory, '/');
		if ($trimmed === '') {
			return '';
		}

		return self::normalize($trimmed);
	}
}
