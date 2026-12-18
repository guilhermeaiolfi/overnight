<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior\Upload;

use InvalidArgumentException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Storage\StagedUpload;
use ON\Storage\StorageManager;
use Throwable;

/**
 * Default strategy for Mode 1 (key only) and Mode 2 (key + metadata columns on the same collection).
 */
class InlineUploadStrategy extends AbstractUploadStrategy
{
	/** @var list<string> */
	public const METADATA_SLOTS = [
		'filename',
		'mimeType',
		'size',
		'disk',
		'title',
		'uploadedAt',
		'extension',
		'checksum',
		'width',
		'height',
	];

	public function __construct(
		private readonly StorageManager $storage,
	) {
	}

	public function define(Collection $collection, UploadFieldOptions $options): void
	{
		$metadata = $this->normalizeMetadata($options);
		parent::define($collection, $options);

		foreach ($metadata as $slot => $column) {
			if (! $collection->hasField($column)) {
				$type = match ($slot) {
					'size', 'width', 'height' => 'int',
					'uploadedAt' => 'datetime',
					default => 'string',
				};
				$collection->field($column, $type)->nullable(true);
			}
		}
	}

	public function stagingRequirements(CollectionInterface $collection, UploadFieldOptions $options): array
	{
		$metadata = $this->normalizeMetadata($options);

		return [
			'checksum' => isset($metadata['checksum']),
			'dimensions' => isset($metadata['width']) || isset($metadata['height']),
		];
	}

	public function apply(
		FlushDraft $draft,
		RowEffect $effect,
		StagedUpload $staged,
		mixed $prepared,
		UploadFieldOptions $options,
	): array {
		$updates = [$options->field => $staged->key];
		$meta = $staged->metadata();
		foreach ($this->normalizeMetadata($options) as $slot => $column) {
			if ($slot === 'title' && array_key_exists($column, $effect->values) && $effect->values[$column] !== null && $effect->values[$column] !== '') {
				continue;
			}
			$updates[$column] = $meta[$slot] ?? null;
		}

		return $updates;
	}

	public function applyClear(RowEffect $effect, UploadFieldOptions $options): array
	{
		$updates = [];
		foreach ($this->normalizeMetadata($options) as $slot => $column) {
			if ($slot === 'title' && array_key_exists($column, $effect->values)) {
				continue;
			}
			$colDef = $effect->collection->getField($column);
			if (($colDef === null || $colDef->isNullable()) && ! array_key_exists($column, $effect->values)) {
				$updates[$column] = null;
			}
		}

		return $updates;
	}

	public function previousColumns(UploadFieldOptions $options): array
	{
		$metadata = $this->normalizeMetadata($options);

		return isset($metadata['disk']) ? [$metadata['disk']] : [];
	}

	public function captureCleanup(CollectionInterface $collection, array $previous, UploadFieldOptions $options): ?array
	{
		$value = $previous[$options->field] ?? null;
		if (! is_string($value) || $value === '') {
			return null;
		}

		$metadata = $this->normalizeMetadata($options);
		$diskCol = $metadata['disk'] ?? null;
		$disk = is_string($diskCol) && is_string($previous[$diskCol] ?? null) && $previous[$diskCol] !== ''
			? $previous[$diskCol]
			: ($options->disk ?? $this->storage->getDefaultDiskName());

		return [
			'disk' => $disk,
			'diskColumn' => $diskCol,
			'key' => $value,
		];
	}

	public function shouldCleanupAfterUpdate(ExecutedWrite $write, mixed $captured, UploadFieldOptions $options): bool
	{
		if (! is_array($captured)) {
			return false;
		}

		$newValue = $write->values[$options->field] ?? null;
		$diskColumn = $captured['diskColumn'] ?? '';
		$newDisk = $diskColumn !== '' ? ($write->values[$diskColumn] ?? $captured['disk']) : $captured['disk'];

		return ! ($newValue === $captured['key'] && $captured['disk'] === $newDisk);
	}

	public function cleanupSignature(mixed $captured): ?string
	{
		return is_array($captured) ? 'inline:' . $captured['disk'] . ':' . $captured['key'] : null;
	}

	public function cleanupCommitted(mixed $captured): void
	{
		if (! is_array($captured)) {
			return;
		}

		try {
			$this->storage->disk($captured['disk'])->delete($captured['key']);
		} catch (Throwable) {
			// Post-commit cleanup must never fail an already-committed DB write.
		}
	}

	/**
	 * @return array<string, string>
	 */
	private function normalizeMetadata(UploadFieldOptions $options): array
	{
		if (($options->raw['targetCollection'] ?? null) !== null) {
			throw new InvalidArgumentException("FileUpload on '{$options->field}' cannot configure both inline strategy and 'targetCollection'.");
		}

		$metadata = $options->raw['metadata'] ?? [];
		if (! is_array($metadata)) {
			throw new InvalidArgumentException("FileUpload metadata for '{$options->field}' must be an array.");
		}

		$normalized = [];
		$usedColumns = [$options->field => true];
		foreach ($metadata as $slot => $column) {
			if (! in_array($slot, self::METADATA_SLOTS, true)) {
				throw new InvalidArgumentException("Unknown FileUpload metadata slot '{$slot}'.");
			}
			if (! is_string($column) || $column === '') {
				throw new InvalidArgumentException("FileUpload metadata column for '{$slot}' must be a non-empty string.");
			}
			if (isset($usedColumns[$column])) {
				throw new InvalidArgumentException("Duplicate FileUpload column mapping '{$column}'.");
			}
			$usedColumns[$column] = true;
			$normalized[$slot] = $column;
		}

		return $normalized;
	}
}
