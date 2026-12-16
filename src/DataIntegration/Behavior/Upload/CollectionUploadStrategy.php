<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior\Upload;

use InvalidArgumentException;
use ON\Auth\CollectionPolicyInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Session;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\DataIntegration\Behavior\FileUpload;
use ON\DataIntegration\Container\DataRuntimeProvider;
use ON\DataIntegration\Definition\Collection as ManagedCollection;
use ON\DataIntegration\OperationContext;
use ON\Storage\StagedUpload;
use ON\Storage\StorageManager;
use RuntimeException;
use Throwable;

/**
 * Mode 3 strategy: persists a metadata row in a related target collection (`targetCollection`)
 * in the same transaction via ValueRef and cleans up unreferenced target rows + files post-commit.
 */
class CollectionUploadStrategy extends AbstractUploadStrategy
{
	/** @var array<string, string> */
	public const DEFAULT_COLUMNS = [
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

	public function __construct(
		private readonly StorageManager $storage,
		private readonly DataRuntimeProvider $runtime,
	) {
	}

	public function define(CollectionInterface $collection, UploadFieldOptions $options): void
	{
		$cfg = $this->parseConfig($options);
		$registry = $collection->getRegistry();
		$target = $registry->getCollection($cfg['targetCollection']);

		if ($target === null) {
			$shouldCreate = ($options->raw['createTarget'] ?? false) === true
				|| array_key_exists('targetPolicy', $options->raw)
				|| array_key_exists('targetIdType', $options->raw);

			if (! $shouldCreate) {
				throw new InvalidArgumentException(sprintf(
					"FileUpload on '%s.%s' references unknown targetCollection '%s'.",
					$collection->getName(),
					$options->field,
					$cfg['targetCollection'],
				));
			}

			$target = $this->createTargetCollection($collection, $cfg['targetCollection'], $options);
		}

		$targetPk = $this->resolveTargetPrimaryKey($target, $cfg['targetKey'], $collection->getName(), $options->field);
		$keyCol = $cfg['targetColumns']['key'] ?? null;
		if (! is_string($keyCol) || $keyCol === '' || ! $target->hasField($keyCol)) {
			throw new InvalidArgumentException(sprintf(
				"FileUpload targetCollection '%s' must define key field '%s'.",
				$target->getName(),
				(string) $keyCol,
			));
		}

		if (! $collection->hasField($options->field)) {
			$pkField = $target->getField($targetPk);
			$created = $collection->field($options->field, $pkField?->getType() ?? 'int')->nullable(true);
			if ($pkField !== null && $pkField->getMaxLength() > 0) {
				$created->maxLength($pkField->getMaxLength());
			}
		}

		$collection->getField($options->field)->metadata('upload', true);

		if ($cfg['relation'] !== null && ! $collection->hasRelation($cfg['relation'])) {
			$field = $collection->getField($options->field);
			$collection->belongsTo($cfg['relation'], $target->getName())
				->innerKey($options->field)
				->outerKey($targetPk)
				->nullable($field->isNullable())
				->end();
		}
	}

	public function stagingRequirements(CollectionInterface $collection, UploadFieldOptions $options): array
	{
		$cfg = $this->parseConfig($options);
		$target = $collection->getRegistry()->getCollection($cfg['targetCollection']);
		if ($target === null) {
			return ['checksum' => false, 'dimensions' => false];
		}

		$hasSlot = static fn (string $slot): bool => isset($cfg['targetColumns'][$slot])
			&& $target->hasField($cfg['targetColumns'][$slot]);

		return [
			'checksum' => $hasSlot('checksum'),
			'dimensions' => $hasSlot('width') || $hasSlot('height'),
		];
	}

	public function prepare(
		Session $session,
		CollectionInterface $collection,
		StagedUpload $staged,
		UploadFieldOptions $options,
		OperationContext $context,
	): mixed {
		$cfg = $this->parseConfig($options);
		$target = $collection->getRegistry()->getCollection($cfg['targetCollection'])
			?? throw new InvalidArgumentException("Unknown targetCollection '{$cfg['targetCollection']}'.");
		$targetPk = $this->resolveTargetPrimaryKey($target, $cfg['targetKey'], $collection->getName(), $options->field);

		$meta = $staged->metadata();
		$values = [];
		foreach ($cfg['targetColumns'] as $slot => $column) {
			if ($target->hasField($column)) {
				$values[$column] = $slot === 'key' ? $staged->key : ($meta[$slot] ?? null);
			}
		}

		$row = (object) $values;
		$session->create($row, $this->schemaForTarget($target, array_keys($values), $targetPk));
		$session->sync($row);
		$record = $session->getRepresentations()->get($row)?->getSingleRecord()
			?? throw new RuntimeException("Unable to stage '{$target->getName()}' record for upload.");

		return [
			'targetCollection' => $target,
			'targetKey' => $targetPk,
			'fileStateHash' => $record->getStateHash(),
		];
	}

	public function apply(
		FlushDraft $draft,
		RowEffect $effect,
		StagedUpload $staged,
		mixed $prepared,
		UploadFieldOptions $options,
	): array {
		if (! is_array($prepared) || ! isset($prepared['fileStateHash'], $prepared['targetKey'])) {
			throw new RuntimeException('Missing staged target record reference for CollectionUploadStrategy.');
		}

		$snapshot = $draft->getChangeSet()->getRecord($prepared['fileStateHash']);
		if ($snapshot === null) {
			throw new RuntimeException('Unable to resolve staged target file record in FlushDraft.');
		}

		return [$options->field => $snapshot->getValueRef($prepared['targetKey'])];
	}

	public function captureCleanup(CollectionInterface $collection, array $previous, UploadFieldOptions $options): ?array
	{
		$value = $previous[$options->field] ?? null;
		if ($value === null || $value === '') {
			return null;
		}

		$cfg = $this->parseConfig($options);
		$target = $collection->getRegistry()->getCollection($cfg['targetCollection']);
		if ($target === null) {
			return null;
		}

		$targetPk = $this->resolveTargetPrimaryKey($target, $cfg['targetKey'], $collection->getName(), $options->field);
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
			: ($options->disk ?? $this->storage->getDefaultDiskName());

		return [
			'targetCollection' => $target,
			'targetKey' => $targetPk,
			'targetId' => $value,
			'deleteTargetRow' => $cfg['deleteTargetRow'],
			'disk' => $disk,
			'key' => $row[$keyCol],
		];
	}

	public function shouldCleanupAfterUpdate(ExecutedWrite $write, mixed $captured, UploadFieldOptions $options): bool
	{
		return is_array($captured)
			&& (string) ($write->values[$options->field] ?? '') !== (string) $captured['targetId'];
	}

	public function cleanupSignature(mixed $captured): ?string
	{
		return is_array($captured)
			? 'collection:' . $captured['targetCollection']->getName() . ':' . (string) $captured['targetId']
			: null;
	}

	public function cleanupCommitted(mixed $captured): void
	{
		if (! is_array($captured) || ! $captured['deleteTargetRow']) {
			return;
		}

		try {
			$executor = $this->runtime->get()->getCommandExecutor();
			$result = $executor->execute(new DeleteCommand(
				$captured['targetCollection'],
				[$captured['targetKey'] => $captured['targetId']],
			));
			if ($result->getAffectedRows() > 0) {
				$this->storage->disk($captured['disk'])->delete($captured['key']);
			}
		} catch (Throwable) {
			// Preserve target row & file when another FK still references it or cleanup fails post-commit.
		}
	}

	public function cleanupOrphan(mixed $prepared, array $appliedByHash): void
	{
		if (! is_array($prepared) || ! isset($prepared['fileStateHash'], $prepared['targetCollection'], $prepared['targetKey'])) {
			return;
		}

		$targetWrite = $appliedByHash[$prepared['fileStateHash']] ?? null;
		$targetKeyVal = $targetWrite?->identity[$prepared['targetKey']] ?? $targetWrite?->values[$prepared['targetKey']] ?? null;
		if ($targetWrite === null || $targetKeyVal === null) {
			return;
		}

		try {
			$this->runtime->get()->getCommandExecutor()->execute(new DeleteCommand(
				$prepared['targetCollection'],
				[$prepared['targetKey'] => $targetKeyVal],
			));
		} catch (Throwable) {
			// Best-effort cleanup of orphaned target row.
		}
	}

	/**
	 * @return array{targetCollection: string, targetKey: ?string, targetColumns: array<string, string>, deleteTargetRow: bool, relation: ?string}
	 */
	private function parseConfig(UploadFieldOptions $options): array
	{
		$raw = $options->raw;
		if (($raw['metadata'] ?? []) !== []) {
			throw new InvalidArgumentException("FileUpload on '{$options->field}' cannot configure both 'metadata' and 'targetCollection'.");
		}

		$targetCollection = $raw['targetCollection'] ?? null;
		if (! is_string($targetCollection) || $targetCollection === '') {
			throw new InvalidArgumentException("CollectionUploadStrategy for '{$options->field}' requires a non-empty 'targetCollection'.");
		}

		$targetKey = $raw['targetKey'] ?? null;
		if ($targetKey !== null && (! is_string($targetKey) || $targetKey === '')) {
			throw new InvalidArgumentException("FileUpload targetKey for '{$options->field}' must be a non-empty string or null.");
		}

		$targetColumns = self::DEFAULT_COLUMNS;
		if (isset($raw['targetColumns'])) {
			if (! is_array($raw['targetColumns'])) {
				throw new InvalidArgumentException("FileUpload targetColumns for '{$options->field}' must be an array.");
			}
			foreach ($raw['targetColumns'] as $slot => $column) {
				if ($slot !== 'key' && ! in_array($slot, InlineUploadStrategy::METADATA_SLOTS, true)) {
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

		$relation = $raw['relation'] ?? null;
		if ($relation !== null && (! is_string($relation) || $relation === '')) {
			throw new InvalidArgumentException("FileUpload relation for '{$options->field}' must be a non-empty string or null.");
		}

		return [
			'targetCollection' => $targetCollection,
			'targetKey' => $targetKey,
			'targetColumns' => $targetColumns,
			'deleteTargetRow' => (bool) ($raw['deleteTargetRow'] ?? true),
			'relation' => $relation,
		];
	}

	private function createTargetCollection(CollectionInterface $source, string $name, UploadFieldOptions $options): CollectionInterface
	{
		$idType = $options->raw['targetIdType'] ?? 'int';
		if (! in_array($idType, ['int', 'string'], true)) {
			throw new InvalidArgumentException("FileUpload targetIdType for '{$options->field}' must be 'int' or 'string'.");
		}

		$targetPolicy = $options->raw['targetPolicy'] ?? null;
		if ($targetPolicy !== null && (! is_string($targetPolicy) || ! is_a($targetPolicy, CollectionPolicyInterface::class, true))) {
			throw new InvalidArgumentException('FileUpload targetPolicy must implement ' . CollectionPolicyInterface::class . '.');
		}

		$target = $source->getRegistry()->collection($name)->primaryKey('id');
		if ($idType === 'int') {
			$target->field('id', 'int')->autoIncrement(true)->end();
		} else {
			$target->field('id', 'string')->maxLength(36)->generator(UuidGenerator::class)->end();
		}

		$target
			->field('storage', 'string')->maxLength(64)->nullable(false)->end()
			->field('filename_disk', 'string')->maxLength(255)->nullable(false)->metadata('upload', true)->end()
			->field('filename_download', 'string')->maxLength(255)->nullable(true)->end()
			->field('title', 'string')->maxLength(255)->nullable(true)->end()
			->field('type', 'string')->maxLength(128)->nullable(true)->end()
			->field('filesize', 'int')->nullable(true)->end()
			->field('uploaded_on', 'datetime')->nullable(true)->end();

		$targetUploadOptions = array_replace(
			[
				'field' => 'filename_disk',
				'disk' => $options->disk,
				'directory' => (string) ($options->raw['targetDirectory'] ?? ''),
				'metadata' => [
					'disk' => 'storage',
					'filename' => 'filename_download',
					'title' => 'title',
					'mimeType' => 'type',
					'size' => 'filesize',
					'uploadedAt' => 'uploaded_on',
				],
			],
			is_array($options->raw['targetUploadOptions'] ?? null) ? $options->raw['targetUploadOptions'] : [],
		);

		if ($target instanceof ManagedCollection) {
			if ($targetPolicy !== null) {
				$target->policy($targetPolicy);
			}
			$target->use(FileUpload::class, $targetUploadOptions);
		} else {
			if ($targetPolicy !== null) {
				$target->metadata('overnight.policy', $targetPolicy);
			}
			$target->metadata('overnight.behaviors', [FileUpload::class => $targetUploadOptions]);
		}

		return $target;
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
	 * @param list<string> $fieldNames
	 */
	private function schemaForTarget(CollectionInterface $collection, array $fieldNames, string $targetPk): RepresentationSchema
	{
		$schema = new RepresentationSchema($collection);
		foreach (array_values(array_unique([$targetPk, ...$fieldNames])) as $name) {
			if ($collection->hasField($name)) {
				$schema->addField(new RepresentationFieldSchema($name, $collection, $name));
			}
		}

		return $schema;
	}
}
