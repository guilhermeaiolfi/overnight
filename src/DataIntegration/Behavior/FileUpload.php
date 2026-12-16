<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\Behavior\Upload\UploadFieldOptions;
use ON\DataIntegration\Behavior\Upload\UploadStrategyInterface;
use ON\DataIntegration\Container\DataRuntimeProvider;
use ON\DataIntegration\OperationContext;
use ON\Storage\Exception\UploadValidationException;
use ON\Storage\UploadedFileStager;
use ON\Validation\ValidationFailedException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;
use WeakMap;

/**
 * Declarative upload behavior orchestrating validation, storage staging, rollback cleanup,
 * post-commit cleanup, and pluggable persistence strategies (inline columns, related target
 * collection, or any custom UploadStrategyInterface).
 */
final class FileUpload extends Behavior
{
	/** @var WeakMap<OperationContext, array<string, mixed>> */
	private WeakMap $states;

	public function __construct(
		private readonly UploadedFileStager $stager,
		private readonly DataRuntimeProvider $runtime,
		private readonly Clock $clock,
		private readonly ContainerInterface $container,
	) {
		$this->states = new WeakMap();
	}

	public function define(CollectionInterface $collection, array $options): void
	{
		foreach (UploadFieldOptions::parseAll($options) as $cfg) {
			$this->strategy($cfg->strategy)->define($collection, $cfg);
		}
	}

	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
		$state = $this->states[$context] ?? $this->emptyState();
		$now = null;

		try {
			foreach ($session->getRecords()->getAll() as $record) {
				$collection = $record->getCollection();
				$collectionName = $collection->getName();
				if (! isset($registrations[$collectionName]) || $record->isRemoved() || $record->isClean()) {
					continue;
				}

				$values = $record->isNew() ? $record->getValues() : $record->getDirtyValues();
				$recordHash = $record->getStateHash();

				foreach (UploadFieldOptions::parseAll($registrations[$collectionName]) as $field => $cfg) {
					$value = $values[$field] ?? null;
					if (! $value instanceof UploadedFileInterface) {
						continue;
					}

					$strategy = $this->strategy($cfg->strategy);
					$req = $strategy->stagingRequirements($collection, $cfg);

					try {
						$staged = $this->stager->stage($value, [
							'disk' => $cfg->disk,
							'directory' => $cfg->directory,
							'maxSize' => $cfg->maxSize,
							'allowedMimeTypes' => $cfg->allowedMimeTypes,
							'allowedExtensions' => $cfg->allowedExtensions,
							'preserveExtension' => $cfg->preserveExtension,
							'computeChecksum' => $req['checksum'],
							'checksumAlgo' => $cfg->checksumAlgo,
							'readDimensions' => $req['dimensions'],
							'now' => $now ??= $this->clock->now(),
						]);
					} catch (UploadValidationException $exception) {
						throw ValidationFailedException::fromErrors([$field => [$exception->getMessage()]]);
					}

					$stagedIndex = count($state['staged']);
					$state['staged'][] = [
						'disk' => $staged->disk,
						'key' => $staged->key,
						'sourceHash' => $recordHash,
						'strategy' => $cfg->strategy,
						'prepared' => null,
					];

					$prepared = $strategy->prepare($session, $collection, $staged, $cfg, $context);
					$state['staged'][$stagedIndex]['prepared'] = $prepared;
					$state['pending'][$recordHash][$field] = [
						'staged' => $staged,
						'prepared' => $prepared,
						'strategy' => $cfg->strategy,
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
		$configs = UploadFieldOptions::parseAll($options);
		$hash = $effect->record?->getStateHash();

		if ($effect->operation === RowEffectOperation::Delete) {
			if ($hash !== null) {
				$removable = array_filter($configs, static fn (UploadFieldOptions $cfg): bool => $cfg->deleteRemoved);
				$previous = $removable !== [] ? $this->loadPreviousColumns($effect, $removable) : [];
				foreach ($removable as $field => $cfg) {
					$strategy = $this->strategy($cfg->strategy);
					$captured = $strategy->captureCleanup($effect->collection, $previous, $cfg);
					if ($captured !== null) {
						$state['cleanupOnDelete'][$hash][$field] = [
							'strategy' => $cfg->strategy,
							'options' => $cfg,
							'captured' => $captured,
						];
					}
				}
				$this->states[$context] = $state;
			}

			return;
		}

		$needsPrevious = [];
		foreach ($configs as $field => $cfg) {
			if ($effect->operation === RowEffectOperation::Update && array_key_exists($field, $effect->values) && $cfg->deleteReplaced) {
				$needsPrevious[$field] = $cfg;
			}
		}
		$previous = $needsPrevious !== [] ? $this->loadPreviousColumns($effect, $needsPrevious) : [];

		$updates = [];
		foreach ($configs as $field => $cfg) {
			$strategy = $this->strategy($cfg->strategy);

			if (isset($needsPrevious[$field]) && $hash !== null) {
				$captured = $strategy->captureCleanup($effect->collection, $previous, $cfg);
				if ($captured !== null) {
					$state['cleanupOnUpdate'][$hash][$field] = [
						'strategy' => $cfg->strategy,
						'options' => $cfg,
						'captured' => $captured,
					];
				}
			}

			$pending = $hash !== null ? ($state['pending'][$hash][$field] ?? null) : null;
			if ($pending !== null) {
				$updates = array_replace(
					$updates,
					$strategy->apply($draft, $effect, $pending['staged'], $pending['prepared'], $cfg),
				);

				continue;
			}

			if (
				$effect->operation === RowEffectOperation::Update
				&& array_key_exists($field, $effect->values)
				&& $effect->values[$field] === null
			) {
				$updates = array_replace($updates, $strategy->applyClear($effect, $cfg));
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

		foreach ($state['staged'] as $staged) {
			$this->stager->deleteSilently($staged['disk'], $staged['key']);
		}
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
		$state = $this->popState($context);
		if ($state === null) {
			return;
		}

		$appliedByHash = [];
		foreach ($result->getExecutedWrites() as $write) {
			if ($write->wasApplied() && $write->record !== null) {
				$appliedByHash[$write->record->getStateHash()] = $write;
			}
		}

		foreach ($state['staged'] as $staged) {
			$write = $appliedByHash[$staged['sourceHash']] ?? null;
			if ($write === null || $write->operation === RowEffectOperation::Delete) {
				if ($staged['prepared'] !== null) {
					$this->strategy($staged['strategy'])->cleanupOrphan($staged['prepared'], $appliedByHash);
				}
				$this->stager->deleteSilently($staged['disk'], $staged['key']);
			}
		}

		$cleanups = [];
		foreach ($state['cleanupOnUpdate'] as $hash => $fields) {
			$write = $appliedByHash[$hash] ?? null;
			if ($write === null || $write->operation !== RowEffectOperation::Update) {
				continue;
			}
			foreach ($fields as $field => $entry) {
				// SoftDeletes converts Delete into Update(deleted_at); preserve files unless the upload field changed.
				if (($write->removesRecord && ! array_key_exists($field, $write->values)) || ! array_key_exists($field, $write->values)) {
					continue;
				}
				if ($this->strategy($entry['strategy'])->shouldCleanupAfterUpdate($write, $entry['captured'], $entry['options'])) {
					$cleanups[] = $entry;
				}
			}
		}

		foreach ($state['cleanupOnDelete'] as $hash => $fields) {
			$write = $appliedByHash[$hash] ?? null;
			if ($write === null || $write->operation !== RowEffectOperation::Delete) {
				continue;
			}
			foreach ($fields as $entry) {
				$cleanups[] = $entry;
			}
		}

		$seen = [];
		foreach ($cleanups as $entry) {
			$strategy = $this->strategy($entry['strategy']);
			$sig = $strategy->cleanupSignature($entry['captured']);
			if ($sig !== null) {
				if (isset($seen[$sig])) {
					continue;
				}
				$seen[$sig] = true;
			}
			$strategy->cleanupCommitted($entry['captured']);
		}
	}

	/**
	 * @param array<string, UploadFieldOptions> $configs
	 * @return array<string, mixed>
	 */
	private function loadPreviousColumns(RowEffect $effect, array $configs): array
	{
		$previous = $effect->record?->getOriginalValues() ?? [];
		$needed = [];
		foreach ($configs as $field => $cfg) {
			$needed[$field] = true;
			foreach ($this->strategy($cfg->strategy)->previousColumns($cfg) as $col) {
				$needed[$col] = true;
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
	 * @param class-string<UploadStrategyInterface> $strategyClass
	 */
	private function strategy(string $strategyClass): UploadStrategyInterface
	{
		return $this->container->get($strategyClass);
	}

	/**
	 * @return array{staged: list<array<string, mixed>>, pending: array<string, array<string, array<string, mixed>>>, cleanupOnUpdate: array<string, array<string, array<string, mixed>>>, cleanupOnDelete: array<string, array<string, array<string, mixed>>>}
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
	 * @return array<string, mixed>|null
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
