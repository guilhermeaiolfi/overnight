<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior\Upload;

use InvalidArgumentException;
use ON\Storage\UploadedFileStager;

final readonly class UploadFieldOptions
{
	/**
	 * @param class-string<UploadStrategyInterface> $strategy
	 * @param list<string> $allowedMimeTypes
	 * @param list<string> $allowedExtensions
	 * @param array<string, mixed> $raw
	 */
	public function __construct(
		public string $field,
		public string $strategy,
		public ?string $disk,
		public string $directory,
		public ?int $maxSize,
		public array $allowedMimeTypes,
		public array $allowedExtensions,
		public bool $preserveExtension,
		public string $checksumAlgo,
		public bool $deleteReplaced,
		public bool $deleteRemoved,
		public array $raw,
	) {
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, self>
	 */
	public static function parseAll(array $options): array
	{
		if (isset($options['field']) && isset($options['fields'])) {
			throw new InvalidArgumentException('FileUpload options cannot specify both "field" and "fields".');
		}

		if (array_key_exists('fields', $options)) {
			if (! is_array($options['fields']) || $options['fields'] === []) {
				throw new InvalidArgumentException('FileUpload "fields" must be a non-empty array.');
			}

			$shared = $options;
			unset($shared['field'], $shared['fields']);

			$normalized = [];
			foreach ($options['fields'] as $field => $fieldOptions) {
				if (! is_string($field) || $field === '' || ! is_array($fieldOptions)) {
					throw new InvalidArgumentException('FileUpload "fields" keys must be field names mapped to option arrays.');
				}
				$normalized[$field] = self::parseSingle($field, array_replace($shared, $fieldOptions));
			}

			return $normalized;
		}

		$field = $options['field'] ?? 'file';
		if (! is_string($field) || $field === '') {
			throw new InvalidArgumentException('FileUpload "field" must be a non-empty string.');
		}

		return [$field => self::parseSingle($field, $options)];
	}

	/**
	 * @param array<string, mixed> $raw
	 */
	private static function parseSingle(string $field, array $raw): self
	{
		$disk = $raw['disk'] ?? null;
		if ($disk !== null && (! is_string($disk) || $disk === '')) {
			throw new InvalidArgumentException("FileUpload disk for '{$field}' must be a non-empty string or null.");
		}

		$directory = (string) ($raw['directory'] ?? '');
		UploadedFileStager::validateDirectoryTemplate($directory);

		$maxSize = $raw['maxSize'] ?? null;
		if ($maxSize !== null && (! is_int($maxSize) || $maxSize <= 0)) {
			throw new InvalidArgumentException("FileUpload maxSize for '{$field}' must be a positive integer or null.");
		}

		$allowedMimeTypes = array_values(array_filter(array_map(
			static fn (mixed $mime): string => strtolower(trim((string) $mime)),
			is_array($raw['allowedMimeTypes'] ?? null) ? $raw['allowedMimeTypes'] : [],
		), static fn (string $v): bool => $v !== ''));

		$allowedExtensions = array_values(array_filter(array_map(
			static fn (mixed $ext): string => ltrim(strtolower(trim((string) $ext)), '.'),
			is_array($raw['allowedExtensions'] ?? null) ? $raw['allowedExtensions'] : [],
		), static fn (string $v): bool => $v !== ''));

		$checksumAlgo = (string) ($raw['checksumAlgo'] ?? 'sha256');
		if ($checksumAlgo === '' || ! in_array($checksumAlgo, hash_algos(), true)) {
			throw new InvalidArgumentException("Unsupported FileUpload checksum algorithm '{$checksumAlgo}'.");
		}

		$strategy = $raw['strategy'] ?? (($raw['targetCollection'] ?? null) !== null
			? CollectionUploadStrategy::class
			: InlineUploadStrategy::class);
		if (! is_string($strategy) || ! is_a($strategy, UploadStrategyInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				"FileUpload strategy for '%s' must implement %s.",
				$field,
				UploadStrategyInterface::class,
			));
		}

		return new self(
			field: $field,
			strategy: $strategy,
			disk: $disk,
			directory: $directory,
			maxSize: $maxSize,
			allowedMimeTypes: $allowedMimeTypes,
			allowedExtensions: $allowedExtensions,
			preserveExtension: (bool) ($raw['preserveExtension'] ?? true),
			checksumAlgo: $checksumAlgo,
			deleteReplaced: (bool) ($raw['deleteReplaced'] ?? true),
			deleteRemoved: (bool) ($raw['deleteRemoved'] ?? true),
			raw: $raw,
		);
	}
}
