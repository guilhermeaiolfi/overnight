<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use DateTimeImmutable;
use finfo;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\Container\DataRuntimeProvider;
use ON\DataIntegration\OperationContext;
use ON\Storage\StorageKey;
use ON\Storage\StorageManager;
use ON\Validation\ValidationFailedException;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Declarative upload behavior supporting three storage modes:
 * 1. Direct field key (default)
 * 2. Key + metadata columns on the current collection (`metadata`)
 * 3. Asset-reference row in a dedicated `targetCollection`
 */
final class FileUpload extends Behavior
{
	/** @var list<string> */
	private const METADATA_SLOTS = [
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

	/** @var array<string, string> */
	private const DEFAULT_TARGET_COLUMNS = [
		'key' => 'filename_disk',
		'disk' => 'storage',
		'filename' => 'filename_download',
		'mimeType' => 'type',
		'size' => 'filesize',
		'title' => 'title',
		'uploadedAt' => 'uploaded_on',
		'extension' => 'extension',
		'checksum' => 'checksum',
		'width' => 'width',
		'height' => 'height',
	];

	/** @var list<string> */
	private const SHARED_KEYS = [
		'disk',
		'directory',
		'maxSize',
		'allowedMimeTypes',
		'allowedExtensions',
		'preserveExtension',
		'checksumAlgo',
		'deleteReplaced',
		'deleteRemoved',
		'deleteTargetRow',
		'metadata',
		'targetCollection',
		'targetKey',
		'targetColumns',
	];

	/** @var WeakMap<OperationContext, array<string, mixed>> */
	private WeakMap $states;

	public function __construct(
		private readonly StorageManager $storage,
		private readonly DataRuntimeProvider $runtime,
		private readonly Clock $clock,
	) {
		$this->states = new WeakMap();
	}

	public function define(CollectionInterface $collection, array $options): void
	{
		$configs = $this->normalizeFieldConfigs($options);
		$registry = $collection->getRegistry();

		foreach ($configs as $field => $cfg) {
			if ($cfg['targetCollection'] !== null) {
				$target = $registry->getCollection($cfg['targetCollection']);
				if ($target === null) {
					throw new InvalidArgumentException(sprintf(
						"FileUpload on '%s.%s' references unknown targetCollection '%s'.",
						$collection->getName(),
						$field,
						$cfg['targetCollection'],
					));
				}

				$targetPk = $this->resolveTargetPrimaryKey($target, $cfg['targetKey'], $collection->getName(), $field);
				$keyCol = $cfg['targetColumns']['key'] ?? null;
				if (! is_string($keyCol) || $keyCol === '' || ! $target->hasField($keyCol)) {
					throw new InvalidArgumentException(sprintf(
						"FileUpload targetCollection '%s' must define key field '%s'.",
						$target->getName(),
						(string) $keyCol,
					));
				}

				if (! $collection->hasField($field)) {
					$pkField = $target->getField($targetPk);
					$created = $collection->field($field, $pkField?->getType() ?? 'int')->nullable(true);
					if ($pkField !== null && $pkField->getMaxLength() > 0) {
						$created->maxLength($pkField->getMaxLength());
					}
				}

				$collection->getField($field)->metadata('upload', true);

				continue;
			}

			if (! $collection->hasField($field)) {
				$collection->field($field, 'string')->nullable(true);
			}
			$collection->getField($field)->metadata('upload', true);

			foreach ($cfg['metadata'] as $slot => $column) {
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
	}

	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
		$state = $this->initState($context);

		try {
			foreach ($session->getRecords()->getAll() as $record) {
				$collection = $record->getCollection();
				$collectionName = $collection->getName();
				if (! isset($registrations[$collectionName]) || $record->isRemoved() || $record->isClean()) {
					continue;
				}

				$configs = $this->normalizeFieldConfigs($registrations[$collectionName]);
				$values = $record->isNew() ? $record->getValues() : $record->getDirtyValues();
				$recordHash = $record->getStateHash();

				foreach ($configs as $field => $cfg) {
					$value = $values[$field] ?? null;
					if (! $value instanceof UploadedFileInterface) {
						continue;
					}

					$staged = $this->stageUpload($collection, $recordHash, $field, $value, $cfg, $state);
					$stagedIndex = array_key_last($state['staged']);
					if ($cfg['targetCollection'] !== null) {
						$target = $collection->getRegistry()->getCollection($cfg['targetCollection'])
							?? throw new InvalidArgumentException("Unknown targetCollection '{$cfg['targetCollection']}'.");
						$targetPk = $this->resolveTargetPrimaryKey($target, $cfg['targetKey'], $collectionName, $field);
						$targetValues = $this->buildTargetValues($target, $staged, $cfg['targetColumns']);
						$targetRow = (object) $targetValues;
						$session->create($targetRow, $this->schemaForTarget($target, array_keys($targetValues), $targetPk));
						$session->sync($targetRow);
						$targetRecord = $session->getRepresentations()->get($targetRow)?->getSingleRecord()
							?? throw new RuntimeException("Unable to stage '{$target->getName()}' record for upload.");

						if ($stagedIndex !== null) {
							$state['staged'][$stagedIndex]['targetCollection'] = $target;
							$state['staged'][$stagedIndex]['targetKey'] = $targetPk;
							$state['staged'][$stagedIndex]['fileStateHash'] = $targetRecord->getStateHash();
						}

						$state['pending'][$recordHash][$field] = [
							'mode' => 3,
							'disk' => $staged['disk'],
							'key' => $staged['key'],
							'targetCollection' => $target->getName(),
							'targetKey' => $targetPk,
							'fileStateHash' => $targetRecord->getStateHash(),
						];

						continue;
					}

					$state['pending'][$recordHash][$field] = [
						'mode' => $cfg['metadata'] !== [] ? 2 : 1,
						'disk' => $staged['disk'],
						'key' => $staged['key'],
						'meta' => $staged['meta'],
					];
				}
			}
		} finally {
			$this->states[$context] = $state;
		}
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		$state = $this->states[$context] ?? $this->emptyState();
		$configs = $this->normalizeFieldConfigs($options);
		$hash = $effect->record?->getStateHash();

		if ($effect->operation === RowEffectOperation::Delete) {
			if ($hash !== null) {
				$previous = $this->loadPreviousColumns($effect, $configs);
				foreach ($configs as $field => $cfg) {
					if (! $cfg['deleteRemoved']) {
						continue;
					}
					$entry = $this->captureCleanupTarget($effect->collection, $field, $cfg, $previous);
					if ($entry !== null) {
						$state['cleanupOnDelete'][$hash][$field] = $entry;
					}
				}
				$this->states[$context] = $state;
			}

			return;
		}

		$updates = [];
		$needsPrevious = [];
		foreach ($configs as $field => $cfg) {
			if ($effect->operation === RowEffectOperation::Update && array_key_exists($field, $effect->values) && $cfg['deleteReplaced']) {
				$needsPrevious[$field] = $cfg;
			}
		}
		$previous = $needsPrevious !== [] ? $this->loadPreviousColumns($effect, $needsPrevious) : [];

		foreach ($configs as $field => $cfg) {
			if (isset($needsPrevious[$field]) && $hash !== null) {
				$entry = $this->captureCleanupTarget($effect->collection, $field, $cfg, $previous);
				if ($entry !== null) {
					$state['cleanupOnUpdate'][$hash][$field] = $entry;
				}
			}

			$pending = $hash !== null ? ($state['pending'][$hash][$field] ?? null) : null;
			if ($pending !== null) {
				if ($pending['mode'] === 3) {
					$fileSnapshot = $draft->getChangeSet()->getRecord($pending['fileStateHash']);
					if ($fileSnapshot === null) {
						throw new RuntimeException('Unable to resolve staged target file record in FlushDraft.');
					}
					$updates[$field] = $fileSnapshot->getValueRef($pending['targetKey']);
				} else {
					$updates[$field] = $pending['key'];
					if ($pending['mode'] === 2) {
						$updates = array_replace(
							$updates,
							$this->mapMetadataValues($cfg['metadata'], $pending['meta'], $effect->values),
						);
					}
				}

				continue;
			}

			if (
				$effect->operation === RowEffectOperation::Update
				&& array_key_exists($field, $effect->values)
				&& $effect->values[$field] === null
				&& $cfg['metadata'] !== []
			) {
				foreach ($cfg['metadata'] as $slot => $column) {
					if ($slot === 'title' && array_key_exists($column, $effect->values)) {
						continue;
					}
					$colDef = $effect->collection->getField($column);
					if (($colDef === null || $colDef->isNullable()) && ! array_key_exists($column, $effect->values)) {
						$updates[$column] = null;
					}
				}
			}
		}

		$this->states[$context] = $state;
		if ($updates !== []) {
			$draft->replace($id, $effect->withValues($updates));
		}
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
	{
		$state = $this->popState($context);
		if ($state === null) {
			return;
		}

		$this->deleteFiles($state['staged']);
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
		$state = $this->popState($context);
		if ($state === null) {
			return;
		}

		$appliedByHash = [];
		foreach ($result->getExecutedWrites() as $write) {
			if (! $write->wasApplied() || $write->record === null) {
				continue;
			}
			$appliedByHash[$write->record->getStateHash()] = $write;
		}

		// Any staged upload whose source record was not actually written must be removed (along with its Mode 3 target row).
		$orphans = [];
		$executor = null;
		foreach ($state['staged'] as $staged) {
			$write = $appliedByHash[$staged['sourceHash']] ?? null;
			if ($write === null || $write->operation === RowEffectOperation::Delete) {
				if (isset($staged['fileStateHash'], $staged['targetCollection'], $staged['targetKey'])) {
					$targetWrite = $appliedByHash[$staged['fileStateHash']] ?? null;
					$targetKeyVal = $targetWrite?->identity[$staged['targetKey']] ?? $targetWrite?->values[$staged['targetKey']] ?? null;
					if ($targetWrite !== null && $targetKeyVal !== null) {
						try {
							$executor ??= $this->runtime->get()->getCommandExecutor();
							$executor->execute(new DeleteCommand(
								$staged['targetCollection'],
								[$staged['targetKey'] => $targetKeyVal],
							));
						} catch (Throwable) {
							// Best-effort cleanup of orphaned target row.
						}
					}
				}
				$orphans[] = $staged;
			}
		}
		if ($orphans !== []) {
			$this->deleteFiles($orphans);
		}

		$cleanups = [];
		foreach ($state['cleanupOnUpdate'] as $hash => $fields) {
			$write = $appliedByHash[$hash] ?? null;
			if ($write === null || $write->operation !== RowEffectOperation::Update) {
				continue;
			}
			foreach ($fields as $field => $target) {
				// SoftDeletes converts Delete to Update(deleted_at); preserve files unless the upload field itself changed.
				if ($write->removesRecord && ! array_key_exists($field, $write->values)) {
					continue;
				}
				if (! array_key_exists($field, $write->values)) {
					continue;
				}
				$newValue = $write->values[$field];
				if ($target['mode'] === 3) {
					if ((string) $newValue === (string) $target['targetId']) {
						continue;
					}
				} elseif ($newValue === $target['key'] && ($target['disk'] === ($write->values[$target['diskColumn'] ?? ''] ?? $target['disk']))) {
					continue;
				}
				$cleanups[] = $target;
			}
		}

		foreach ($state['cleanupOnDelete'] as $hash => $fields) {
			$write = $appliedByHash[$hash] ?? null;
			if ($write === null || $write->operation !== RowEffectOperation::Delete) {
				continue;
			}
			foreach ($fields as $target) {
				$cleanups[] = $target;
			}
		}

		$this->executePostCommitCleanups($cleanups);
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, array<string, mixed>>
	 */
	private function normalizeFieldConfigs(array $options): array
	{
		if (isset($options['field']) && isset($options['fields'])) {
			throw new InvalidArgumentException('FileUpload options cannot specify both "field" and "fields".');
		}

		$shared = [];
		foreach (self::SHARED_KEYS as $key) {
			if (array_key_exists($key, $options)) {
				$shared[$key] = $options[$key];
			}
		}

		if (array_key_exists('fields', $options)) {
			if (! is_array($options['fields']) || $options['fields'] === []) {
				throw new InvalidArgumentException('FileUpload "fields" must be a non-empty array.');
			}
			$normalized = [];
			foreach ($options['fields'] as $field => $fieldOptions) {
				if (! is_string($field) || $field === '' || ! is_array($fieldOptions)) {
					throw new InvalidArgumentException('FileUpload "fields" keys must be field names mapped to option arrays.');
				}
				$normalized[$field] = $this->normalizeSingleFieldConfig($field, array_replace($shared, $fieldOptions));
			}

			return $normalized;
		}

		$field = $options['field'] ?? 'file';
		if (! is_string($field) || $field === '') {
			throw new InvalidArgumentException('FileUpload "field" must be a non-empty string.');
		}

		return [$field => $this->normalizeSingleFieldConfig($field, $options)];
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>
	 */
	private function normalizeSingleFieldConfig(string $field, array $raw): array
	{
		$disk = $raw['disk'] ?? null;
		if ($disk !== null && (! is_string($disk) || $disk === '')) {
			throw new InvalidArgumentException("FileUpload disk for '{$field}' must be a non-empty string or null.");
		}

		$directory = (string) ($raw['directory'] ?? '');
		if ($directory !== '') {
			StorageKey::normalizeDirectory(strtr($directory, ['{Y}' => '2026', '{m}' => '01', '{d}' => '01', '{H}' => '00']));
		}

		$maxSize = $raw['maxSize'] ?? null;
		if ($maxSize !== null && (! is_int($maxSize) || $maxSize <= 0)) {
			throw new InvalidArgumentException("FileUpload maxSize for '{$field}' must be a positive integer or null.");
		}

		$allowedMimeTypes = array_values(array_map(
			static fn (mixed $mime): string => strtolower(trim((string) $mime)),
			is_array($raw['allowedMimeTypes'] ?? null) ? $raw['allowedMimeTypes'] : [],
		));
		$allowedExtensions = array_values(array_map(
			static fn (mixed $ext): string => ltrim(strtolower(trim((string) $ext)), '.'),
			is_array($raw['allowedExtensions'] ?? null) ? $raw['allowedExtensions'] : [],
		));

		$checksumAlgo = (string) ($raw['checksumAlgo'] ?? 'sha256');
		if ($checksumAlgo === '' || ! in_array($checksumAlgo, hash_algos(), true)) {
			throw new InvalidArgumentException("Unsupported FileUpload checksum algorithm '{$checksumAlgo}'.");
		}

		$metadata = $raw['metadata'] ?? [];
		if (! is_array($metadata)) {
			throw new InvalidArgumentException("FileUpload metadata for '{$field}' must be an array.");
		}

		$targetCollection = $raw['targetCollection'] ?? null;
		if ($targetCollection !== null && (! is_string($targetCollection) || $targetCollection === '')) {
			throw new InvalidArgumentException("FileUpload targetCollection for '{$field}' must be a non-empty string.");
		}

		if ($metadata !== [] && $targetCollection !== null) {
			throw new InvalidArgumentException("FileUpload on '{$field}' cannot configure both 'metadata' and 'targetCollection'.");
		}

		$normalizedMetadata = [];
		$usedColumns = [$field => true];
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
			$normalizedMetadata[$slot] = $column;
		}

		$targetKey = $raw['targetKey'] ?? null;
		if ($targetKey !== null && (! is_string($targetKey) || $targetKey === '')) {
			throw new InvalidArgumentException("FileUpload targetKey for '{$field}' must be a non-empty string or null.");
		}

		$targetColumns = self::DEFAULT_TARGET_COLUMNS;
		if (isset($raw['targetColumns'])) {
			if (! is_array($raw['targetColumns'])) {
				throw new InvalidArgumentException("FileUpload targetColumns for '{$field}' must be an array.");
			}
			foreach ($raw['targetColumns'] as $slot => $column) {
				if ($slot !== 'key' && ! in_array($slot, self::METADATA_SLOTS, true)) {
					throw new InvalidArgumentException("Unknown FileUpload targetColumns slot '{$slot}'.");
				}
				if ($column === null) {
					unset($targetColumns[$slot]);

					continue;
				}
				if (! is_string($column) || $column === '') {
					throw new InvalidArgumentException("FileUpload targetColumns mapping for '{$slot}' must be a non-empty string or null.");
				}
				$targetColumns[$slot] = $column;
			}
		}

		return [
			'disk' => $disk,
			'directory' => $directory,
			'maxSize' => $maxSize,
			'allowedMimeTypes' => array_values(array_filter($allowedMimeTypes, static fn (string $v): bool => $v !== '')),
			'allowedExtensions' => array_values(array_filter($allowedExtensions, static fn (string $v): bool => $v !== '')),
			'preserveExtension' => (bool) ($raw['preserveExtension'] ?? true),
			'checksumAlgo' => $checksumAlgo,
			'deleteReplaced' => (bool) ($raw['deleteReplaced'] ?? true),
			'deleteRemoved' => (bool) ($raw['deleteRemoved'] ?? true),
			'deleteTargetRow' => (bool) ($raw['deleteTargetRow'] ?? true),
			'metadata' => $normalizedMetadata,
			'targetCollection' => $targetCollection,
			'targetKey' => $targetKey,
			'targetColumns' => $targetColumns,
		];
	}

	private function resolveTargetPrimaryKey(
		CollectionInterface $target,
		?string $targetKey,
		string $sourceName,
		string $field,
	): string {
		$pks = $target->getPrimaryKey();
		if (count($pks) !== 1) {
			throw new InvalidArgumentException(sprintf(
				"FileUpload targetCollection '%s' for '%s.%s' must have a single-column primary key.",
				$target->getName(),
				$sourceName,
				$field,
			));
		}

		if ($targetKey !== null && $targetKey !== $pks[0]) {
			throw new InvalidArgumentException(sprintf(
				"FileUpload targetKey '%s' does not match '%s' primary key '%s'.",
				$targetKey,
				$target->getName(),
				$pks[0],
			));
		}

		return $pks[0];
	}

	/**
	 * @param array<string, mixed> $cfg
	 * @param array<string, mixed> $state
	 * @return array{disk: string, key: string, meta: array<string, mixed>}
	 */
	private function stageUpload(
		CollectionInterface $collection,
		string $recordHash,
		string $field,
		UploadedFileInterface $file,
		array $cfg,
		array &$state,
	): array {
		if ($file->getError() !== UPLOAD_ERR_OK) {
			throw ValidationFailedException::fromErrors([$field => [$this->uploadErrorMessage($file->getError())]]);
		}

		$clientFilename = $this->sanitizeFilename($file->getClientFilename());
		$extension = strtolower((string) pathinfo($clientFilename, PATHINFO_EXTENSION));
		if (
			$cfg['allowedExtensions'] !== []
			&& ($extension === '' || ! in_array($extension, $cfg['allowedExtensions'], true))
		) {
			throw ValidationFailedException::fromErrors([
				$field => [sprintf('File extension "%s" is not allowed.', $extension !== '' ? $extension : 'none')],
			]);
		}

		$maxSize = $cfg['maxSize'];
		$reportedSize = $file->getSize();
		if ($maxSize !== null && $reportedSize !== null && $reportedSize > $maxSize) {
			throw ValidationFailedException::fromErrors([
				$field => [sprintf('Uploaded file exceeds the maximum allowed size of %d bytes.', $maxSize)],
			]);
		}

		$needChecksum = $this->needsSlot($collection, $cfg, 'checksum');
		$needDimensions = $this->needsSlot($collection, $cfg, 'width') || $this->needsSlot($collection, $cfg, 'height');
		$hashCtx = $needChecksum ? hash_init($cfg['checksumAlgo']) : null;

		$temp = @fopen('php://temp', 'w+b');
		if ($temp === false) {
			throw new RuntimeException('Unable to allocate temporary upload stream.');
		}

		try {
			$stream = $file->getStream();
			if ($stream->isSeekable()) {
				$stream->rewind();
			}

			$size = 0;
			$sniff = '';
			while (! $stream->eof()) {
				$chunk = $stream->read(8192);
				if ($chunk === '') {
					break;
				}
				$chunkLen = strlen($chunk);
				$size += $chunkLen;
				if ($maxSize !== null && $size > $maxSize) {
					throw ValidationFailedException::fromErrors([
						$field => [sprintf('Uploaded file exceeds the maximum allowed size of %d bytes.', $maxSize)],
					]);
				}
				if (strlen($sniff) < 8192) {
					$sniff .= substr($chunk, 0, 8192 - strlen($sniff));
				}
				if ($hashCtx !== null) {
					hash_update($hashCtx, $chunk);
				}
				if (@fwrite($temp, $chunk) === false) {
					throw new RuntimeException('Failed buffering uploaded file.');
				}
			}

			$mimeType = $this->detectMimeType($sniff, $file->getClientMediaType());
			if ($cfg['allowedMimeTypes'] !== [] && ! $this->isAllowedMimeType($mimeType, $cfg['allowedMimeTypes'])) {
				throw ValidationFailedException::fromErrors([
					$field => [sprintf('File MIME type "%s" is not allowed.', $mimeType)],
				]);
			}

			$width = null;
			$height = null;
			if ($needDimensions && str_starts_with($mimeType, 'image/') && function_exists('getimagesizefromstring')) {
				@rewind($temp);
				$imageBytes = @stream_get_contents($temp);
				if (is_string($imageBytes) && $imageBytes !== '') {
					$dimensions = @getimagesizefromstring($imageBytes);
					if (is_array($dimensions)) {
						$width = (int) $dimensions[0];
						$height = (int) $dimensions[1];
					}
				}
			}

			$now = $this->clock->now();
			$directory = $this->expandDirectory($cfg['directory'], $now);
			$safeExt = $cfg['preserveExtension'] && preg_match('/^[a-z0-9]{1,16}$/', $extension) === 1
				? '.' . $extension
				: '';
			$basename = bin2hex(random_bytes(16)) . $safeExt;
			$key = StorageKey::normalize($directory === '' ? $basename : $directory . '/' . $basename);

			$diskName = $cfg['disk'] ?? $this->storage->getDefaultDiskName();
			$disk = $this->storage->disk($diskName);
			@rewind($temp);
			$disk->putStream($key, $temp);
		} finally {
			@fclose($temp);
		}

		$state['staged'][] = [
			'disk' => $diskName,
			'key' => $key,
			'sourceHash' => $recordHash,
			'field' => $field,
		];

		$stem = trim((string) pathinfo($clientFilename, PATHINFO_FILENAME));
		$meta = [
			'key' => $key,
			'disk' => $diskName,
			'filename' => $clientFilename,
			'mimeType' => $mimeType,
			'size' => $size,
			'title' => $stem !== '' ? $stem : $clientFilename,
			'uploadedAt' => $now,
			'extension' => $extension !== '' ? $extension : null,
			'checksum' => $hashCtx !== null ? hash_final($hashCtx) : null,
			'width' => $width,
			'height' => $height,
		];

		return [
			'disk' => $diskName,
			'key' => $key,
			'meta' => $meta,
		];
	}

	/**
	 * @param array<string, mixed> $cfg
	 */
	private function needsSlot(CollectionInterface $collection, array $cfg, string $slot): bool
	{
		if ($cfg['targetCollection'] !== null) {
			$col = $cfg['targetColumns'][$slot] ?? null;
			$target = $collection->getRegistry()->getCollection($cfg['targetCollection']);

			return is_string($col) && $col !== '' && $target !== null && $target->hasField($col);
		}

		return isset($cfg['metadata'][$slot]);
	}

	/**
	 * @param array{disk: string, key: string, meta: array<string, mixed>} $staged
	 * @param array<string, string> $targetColumns
	 * @return array<string, mixed>
	 */
	private function buildTargetValues(CollectionInterface $target, array $staged, array $targetColumns): array
	{
		$values = [];
		foreach ($targetColumns as $slot => $column) {
			if (! $target->hasField($column)) {
				continue;
			}
			$values[$column] = $slot === 'key' ? $staged['key'] : ($staged['meta'][$slot] ?? null);
		}

		return $values;
	}

	/**
	 * @param array<string, string> $metadataMap
	 * @param array<string, mixed> $meta
	 * @param array<string, mixed> $effectValues
	 * @return array<string, mixed>
	 */
	private function mapMetadataValues(array $metadataMap, array $meta, array $effectValues): array
	{
		$mapped = [];
		foreach ($metadataMap as $slot => $column) {
			if ($slot === 'title' && array_key_exists($column, $effectValues) && $effectValues[$column] !== null && $effectValues[$column] !== '') {
				continue;
			}
			$mapped[$column] = $meta[$slot] ?? null;
		}

		return $mapped;
	}

	/**
	 * @param array<string, array<string, mixed>> $configs
	 * @return array<string, mixed>
	 */
	private function loadPreviousColumns(RowEffect $effect, array $configs): array
	{
		$previous = $effect->record?->getOriginalValues() ?? [];
		$needed = [];
		foreach ($configs as $field => $cfg) {
			$needed[$field] = true;
			$diskCol = $cfg['metadata']['disk'] ?? null;
			if ($diskCol !== null) {
				$needed[$diskCol] = true;
			}
		}

		$missing = array_values(array_filter(
			array_keys($needed),
			static fn (string $col): bool => ! array_key_exists($col, $previous) && $effect->collection->hasField($col),
		));

		$key = $effect->record?->getKey();
		if ($missing !== [] && $key !== null) {
			$query = $this->runtime->get()->query($effect->collection);
			$query->select(...array_map($query->field(...), $missing));
			$row = $query->fetchOne($key);
			if (is_array($row)) {
				$previous += $row;
			}
		}

		return $previous;
	}

	/**
	 * @param array<string, mixed> $cfg
	 * @param array<string, mixed> $previous
	 * @return array<string, mixed>|null
	 */
	private function captureCleanupTarget(
		CollectionInterface $collection,
		string $field,
		array $cfg,
		array $previous,
	): ?array {
		$value = $previous[$field] ?? null;
		if ($value === null || $value === '') {
			return null;
		}

		if ($cfg['targetCollection'] !== null) {
			$target = $collection->getRegistry()->getCollection($cfg['targetCollection']);
			if ($target === null) {
				return null;
			}
			$targetPk = $this->resolveTargetPrimaryKey($target, $cfg['targetKey'], $collection->getName(), $field);
			$keyCol = $cfg['targetColumns']['key'] ?? null;
			if (! is_string($keyCol) || ! $target->hasField($keyCol)) {
				return null;
			}

			$diskCol = $cfg['targetColumns']['disk'] ?? null;
			$select = [$keyCol];
			if (is_string($diskCol) && $diskCol !== '' && $target->hasField($diskCol)) {
				$select[] = $diskCol;
			}

			$query = $this->runtime->get()->query($target);
			$query->select(...array_map($query->field(...), $select));
			$query->where(x()->eq($query->field($targetPk), $value));
			$row = $query->limit(1)->fetchOne();
			if (! is_array($row) || ! is_string($row[$keyCol] ?? null) || $row[$keyCol] === '') {
				return null;
			}

			$disk = is_string($diskCol) && is_string($row[$diskCol] ?? null) && $row[$diskCol] !== ''
				? $row[$diskCol]
				: ($cfg['disk'] ?? $this->storage->getDefaultDiskName());

			return [
				'mode' => 3,
				'targetCollection' => $target,
				'targetKey' => $targetPk,
				'targetId' => $value,
				'deleteTargetRow' => $cfg['deleteTargetRow'],
				'disk' => $disk,
				'key' => $row[$keyCol],
			];
		}

		if (! is_string($value)) {
			return null;
		}

		$diskCol = $cfg['metadata']['disk'] ?? null;
		$disk = is_string($diskCol) && is_string($previous[$diskCol] ?? null) && $previous[$diskCol] !== ''
			? $previous[$diskCol]
			: ($cfg['disk'] ?? $this->storage->getDefaultDiskName());

		return [
			'mode' => $cfg['metadata'] !== [] ? 2 : 1,
			'disk' => $disk,
			'diskColumn' => $diskCol,
			'key' => $value,
		];
	}

	/**
	 * @param list<array<string, mixed>> $cleanups
	 */
	private function executePostCommitCleanups(array $cleanups): void
	{
		$seen = [];
		$executor = null;

		foreach ($cleanups as $item) {
			if ($item['mode'] === 3) {
				if (! $item['deleteTargetRow']) {
					continue;
				}
				$sig = '3:' . $item['targetCollection']->getName() . ':' . (string) $item['targetId'];
				if (isset($seen[$sig])) {
					continue;
				}
				$seen[$sig] = true;

				try {
					$executor ??= $this->runtime->get()->getCommandExecutor();
					$result = $executor->execute(new DeleteCommand(
						$item['targetCollection'],
						[$item['targetKey'] => $item['targetId']],
					));
					if ($result->getAffectedRows() > 0) {
						$this->storage->disk($item['disk'])->delete($item['key']);
					}
				} catch (Throwable) {
					// Preserve target row & physical file when another FK still references it or cleanup fails post-commit.
				}

				continue;
			}

			$sig = '1:' . $item['disk'] . ':' . $item['key'];
			if (isset($seen[$sig])) {
				continue;
			}
			$seen[$sig] = true;

			try {
				$this->storage->disk($item['disk'])->delete($item['key']);
			} catch (Throwable) {
				// Post-commit cleanup must never fail an already-committed DB write.
			}
		}
	}

	/**
	 * @param list<array{disk: string, key: string}> $entries
	 */
	private function deleteFiles(array $entries): void
	{
		foreach ($entries as $entry) {
			try {
				$this->storage->disk($entry['disk'])->delete($entry['key']);
			} catch (Throwable) {
				// Rollback/orphan cleanup continues removing remaining files.
			}
		}
	}

	/**
	 * @param list<string> $fieldNames
	 */
	private function schemaForTarget(CollectionInterface $collection, array $fieldNames, string $targetPk): RepresentationSchema
	{
		$schema = new RepresentationSchema($collection);
		$names = array_values(array_unique([$targetPk, ...$fieldNames]));
		foreach ($names as $name) {
			if ($collection->hasField($name)) {
				$schema->addField(new RepresentationFieldSchema($name, $collection, $name));
			}
		}

		return $schema;
	}

	private function expandDirectory(string $template, DateTimeImmutable $now): string
	{
		if ($template === '') {
			return '';
		}

		$expanded = strtr($template, [
			'{Y}' => $now->format('Y'),
			'{m}' => $now->format('m'),
			'{d}' => $now->format('d'),
			'{H}' => $now->format('H'),
		]);

		return StorageKey::normalizeDirectory($expanded);
	}

	private function sanitizeFilename(?string $filename): string
	{
		$normalized = str_replace('\\', '/', (string) $filename);
		$base = trim(basename($normalized));
		$base = preg_replace('/[\x00-\x1F\x7F]/', '', $base) ?? '';

		return $base === '' || $base === '.' || $base === '..' ? 'upload' : $base;
	}

	private function detectMimeType(string $sniff, ?string $clientMediaType): string
	{
		if ($sniff !== '' && class_exists(finfo::class)) {
			$finfo = new finfo(FILEINFO_MIME_TYPE);
			$detected = $finfo->buffer($sniff);
			if (is_string($detected) && $detected !== '') {
				return strtolower($detected);
			}
		}

		$client = strtolower(trim(explode(';', (string) $clientMediaType, 2)[0]));

		return $client !== '' ? $client : 'application/octet-stream';
	}

	/**
	 * @param list<string> $allowed
	 */
	private function isAllowedMimeType(string $mimeType, array $allowed): bool
	{
		foreach ($allowed as $pattern) {
			if ($pattern === $mimeType) {
				return true;
			}
			if (str_ends_with($pattern, '/*')) {
				$prefix = substr($pattern, 0, -1);
				if (str_starts_with($mimeType, $prefix)) {
					return true;
				}
			}
		}

		return false;
	}

	private function uploadErrorMessage(int $error): string
	{
		return match ($error) {
			UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds the maximum allowed upload size.',
			UPLOAD_ERR_PARTIAL => 'Uploaded file was only partially uploaded.',
			UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
			UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary upload folder.',
			UPLOAD_ERR_CANT_WRITE => 'Failed to write uploaded file to disk.',
			UPLOAD_ERR_EXTENSION => 'File upload stopped by PHP extension.',
			default => 'Invalid file upload.',
		};
	}

	/**
	 * @return array{staged: list<array{disk: string, key: string, sourceHash: string, field: string, targetCollection?: CollectionInterface, targetKey?: string, fileStateHash?: string}>, pending: array<string, array<string, array<string, mixed>>>, cleanupOnUpdate: array<string, array<string, array<string, mixed>>>, cleanupOnDelete: array<string, array<string, array<string, mixed>>>}
	 */
	private function emptyState(): array
	{
		return [
			'staged' => [],
			'pending' => [],
			'cleanupOnUpdate' => [],
			'cleanupOnDelete' => [],
		];
	}

	/**
	 * @return array{staged: list<array{disk: string, key: string, sourceHash: string, field: string, targetCollection?: CollectionInterface, targetKey?: string, fileStateHash?: string}>, pending: array<string, array<string, array<string, mixed>>>, cleanupOnUpdate: array<string, array<string, array<string, mixed>>>, cleanupOnDelete: array<string, array<string, array<string, mixed>>>}
	 */
	private function initState(OperationContext $context): array
	{
		return $this->states[$context] ?? $this->emptyState();
	}

	/**
	 * @return array{staged: list<array{disk: string, key: string, sourceHash: string, field: string, targetCollection?: CollectionInterface, targetKey?: string, fileStateHash?: string}>, pending: array<string, array<string, array<string, mixed>>>, cleanupOnUpdate: array<string, array<string, array<string, mixed>>>, cleanupOnDelete: array<string, array<string, array<string, mixed>>>}|null
	 */
	private function popState(OperationContext $context): ?array
	{
		if (! isset($this->states[$context])) {
			return null;
		}

		$state = $this->states[$context];
		unset($this->states[$context]);

		return $state;
	}
}
