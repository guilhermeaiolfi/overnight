<?php

declare(strict_types=1);

namespace ON\RestApi\Mutation;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationEditor;
use ON\Data\ORM\Session;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\Mutation\Payload\DirectusMutation;
use ON\RestApi\Mutation\Payload\PayloadPath;
use ON\RestApi\Mutation\Payload\RelatedItemInput;
use ON\RestApi\Mutation\Payload\RelationMutation;
use ON\RestApi\Mutation\Payload\ToManyExplicitMutation;
use ON\RestApi\Mutation\Payload\ToManyImplicitMutation;
use ON\RestApi\Mutation\Payload\ToOneKind;
use ON\RestApi\Mutation\Payload\ToOneMutation;
use ON\RestApi\Repository\ItemRepositoryInterface;
use ON\RestApi\Support\PrimaryKey;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Binds Directus-normalized mutations onto ON\Data Session save intents and RelationEditor edits.
 */
final class DirectusMutationBinder
{
	private readonly RelationBaselineReader $baselines;
	private readonly MutationSchemaFactory $schemas;

	/** @var array<string, array<string, mixed>|null> collection|hash => row */
	private array $identityLookupCache = [];

	/** @var array<string, true> collection|hash => true */
	private array $pendingRemovedIdentities = [];

	public function __construct(
		private readonly ItemRepositoryInterface $items,
		DataRuntime|MutationSchemaFactory $runtimeOrSchemas,
		SessionFactory|RelationBaselineReader|null $sessionsOrBaselines = null,
	) {
		$this->schemas = $runtimeOrSchemas instanceof MutationSchemaFactory
			? $runtimeOrSchemas
			: new MutationSchemaFactory($runtimeOrSchemas, $items);
		$this->baselines = $sessionsOrBaselines instanceof RelationBaselineReader
			? $sessionsOrBaselines
			: new RelationBaselineReader($items);
	}

	public function resetLookupCache(): void
	{
		$this->identityLookupCache = [];
		$this->pendingRemovedIdentities = [];
	}

	public function normalizeRootValues(CollectionInterface $collection, array $values, string $from): array
	{
		$fields = array_filter(
			$values,
			static fn ($value, $field): bool => $collection->hasField((string) $field) && ! $value instanceof UploadedFileInterface,
			ARRAY_FILTER_USE_BOTH,
		);
		if ($fields === []) {
			return $values;
		}

		$typed = $from === PhpRepresentation::class
			? $this->schemas->toPhpValues($collection, $fields)
			: map($fields)->args($collection)->from($from)->as(PhpRepresentation::class)->to([]);

		return array_replace($values, $typed);
	}

	public function bindCreate(
		Session $session,
		CollectionInterface $collection,
		DirectusMutation $mutation,
		?BoundItemState $state = null,
		bool $valuesArePhp = false,
	): BoundMutation {
		return $this->bindRoot($session, $collection, $mutation, 'create', null, $state, $valuesArePhp);
	}

	public function bindUpdate(
		Session $session,
		CollectionInterface $collection,
		DirectusMutation $mutation,
		Key|string|int $identity,
		?BoundItemState $state = null,
		bool $valuesArePhp = false,
	): BoundMutation {
		return $this->bindRoot(
			$session,
			$collection,
			$mutation,
			'update',
			$identity instanceof Key ? $identity : PrimaryKey::of($collection)->getValue($identity),
			$state,
			$valuesArePhp,
		);
	}

	public function bindDelete(
		Session $session,
		CollectionInterface $collection,
		Key|string|int $identity,
		?BoundItemState $state = null,
	): BoundMutation {
		$key = $identity instanceof Key ? $identity : PrimaryKey::of($collection)->getValue($identity);
		$previous = $this->findRow($collection, $key) ?? throw RestApiError::notFound();

		return $this->stageRow($session, $collection, new DirectusMutation([]), 'delete', $key, $previous, state: $state);
	}

	private function bindRoot(
		Session $session,
		CollectionInterface $collection,
		DirectusMutation $mutation,
		string $operation,
		?Key $identity,
		?BoundItemState $state,
		bool $valuesArePhp,
	): BoundMutation {
		$primaryKey = PrimaryKey::of($collection);
		$values = $operation === 'update' ? $primaryKey->withoutFields($mutation->values) : $mutation->values;
		foreach (array_keys($values) as $field) {
			if (! $collection->hasField((string) $field)) {
				throw RestApiError::invalidField((string) $field);
			}
		}
		if (! $valuesArePhp) {
			$values = $this->schemas->toPhpValues($collection, $values);
		}

		$previous = null;
		if ($operation === 'create') {
			$identity = $primaryKey->extractFromInput($values);
		} else {
			$previous = ($identity === null ? null : $this->findRow($collection, $identity))
				?? throw RestApiError::notFound();
		}

		return $this->stageRow(
			$session,
			$collection,
			new DirectusMutation($values, $mutation->relations, $mutation->path),
			$operation,
			$identity,
			$previous,
			state: $state,
		);
	}

	/**
	 * @param array<string, mixed>|null $previous
	 * @param array<string, mixed> $submittedValues
	 * @param array<string, array{RecordState, string}> $parentKeys
	 */
	private function stageRow(
		Session $session,
		CollectionInterface $collection,
		DirectusMutation $mutation,
		string $operation,
		?Key $identity,
		?array $previous,
		?object $representation = null,
		?BoundItemState $state = null,
		array $submittedValues = [],
		array $parentKeys = [],
	): BoundMutation {
		$creating = $operation === 'create';
		$deleting = $operation === 'delete';
		$fields = array_map('strval', array_keys($mutation->values));
		$fieldPaths = array_combine($fields, $fields);

		if ($creating) {
			$seed = $mutation->values + ($identity?->getValues() ?? []);
			$representation = (object) $seed;
			$session->create($representation, $this->schemas->projectFields($collection, array_keys($seed)));
			$session->sync($representation);
		} else {
			assert($identity !== null);
			if ($operation === 'reference') {
				$representation ??= $session->identify($collection, $identity);
			} else {
				$representation ??= $this->schemas->loadWritable($session, $collection, $identity, $deleting ? null : $fields);
				if ($deleting) {
					$session->remove($representation);
					$this->pendingRemovedIdentities[$this->identityCacheKey($collection, $identity)] = true;
				}
			}
		}

		$record = $session->getRepresentations()->get($representation)?->getSingleRecord()
			?? throw RestApiError::validationFailed(['_root' => ['Unable to resolve Session record for mutation binding.']]);
		if ($previous !== null) {
			$record->mergeCleanValues($previous);
		}

		$values = $deleting ? $previous : $mutation->values;
		assert($values !== null);
		if ($state === null) {
			$state = new BoundItemState(
				$collection,
				$representation,
				$values,
				$previous,
				! $creating,
				$mutation->path,
				$fieldPaths,
				identityMutable: $creating,
				creating: $creating,
			);
		} else {
			$state->attachRepresentation($representation, $values, $previous, $fieldPaths);
		}

		$bound = new BoundMutation(
			operation: $operation,
			collection: $collection,
			representation: $representation,
			state: $state,
			mutation: $mutation,
			identity: $identity,
			path: $mutation->path,
			rootRecord: $record,
			submittedValues: $submittedValues,
			parentKeys: $parentKeys,
		);
		if ($mutation->relations !== []) {
			$bound->related = $this->bindRelations($session, $record, $mutation->relations);
		}

		return $bound;
	}

	/**
	 * @param list<RelationMutation> $relations
	 * @return list<BoundMutation>
	 */
	private function bindRelations(Session $session, RecordState $ownerRecord, array $relations): array
	{
		$bound = [];
		foreach ($relations as $mutation) {
			if ($mutation->relation()->getCollection()->isHidden()) {
				throw RestApiError::invalidField($mutation->path()->toString());
			}

			$children = match (true) {
				$mutation instanceof ToOneMutation => $this->bindToOne($session, $ownerRecord, $mutation),
				$mutation instanceof ToManyImplicitMutation => $this->bindToManyImplicit($session, $ownerRecord, $mutation),
				$mutation instanceof ToManyExplicitMutation => $this->bindToManyExplicit($session, $ownerRecord, $mutation),
				default => [],
			};
			array_push($bound, ...$children);
		}

		return $bound;
	}

	/** @return list<BoundMutation> */
	private function bindToOne(Session $session, RecordState $ownerRecord, ToOneMutation $mutation): array
	{
		$mutation->assertValid();
		$relation = $mutation->relation();
		$baseline = $relation instanceof HasOneRelation
			? $this->baselines->seed($session, $ownerRecord, $relation)
			: RelationBaseline::empty();
		$editor = $session->relation($ownerRecord, $relation->getName());
		$removedBefore = $this->removedHashes($editor);

		if ($mutation->kind === ToOneKind::Clear) {
			$editor->clear();

			return $this->stageUnlinked($session, $relation, $editor, $removedBefore, $mutation->path());
		}

		$item = $mutation->item ?? ($mutation->identity !== null
			? new RelatedItemInput($mutation->identity, [], [], $mutation->path())
			: null);
		if ($item === null) {
			return [];
		}

		[$target, $child] = $this->bindItem(
			$session,
			$ownerRecord,
			$relation,
			$item,
			$baseline,
			$mutation->item === null ? 'assign' : 'reference',
		);
		$editor->set($target);

		return [
			...($child === null ? [] : [$child]),
			...$this->stageUnlinked($session, $relation, $editor, $removedBefore, $mutation->path()),
		];
	}

	/** @return list<BoundMutation> */
	private function bindToManyImplicit(Session $session, RecordState $ownerRecord, ToManyImplicitMutation $mutation): array
	{
		$relation = $mutation->relation();
		$baseline = $this->baselines->seed($session, $ownerRecord, $relation);
		$editor = $session->relation($ownerRecord, $relation->getName());
		$removedBefore = $this->removedHashes($editor);

		$targets = $bound = [];
		foreach ($mutation->items as $item) {
			[$target, $child] = $this->bindItem($session, $ownerRecord, $relation, $item, $baseline, 'reference');
			$targets[] = $target;
			if ($child !== null) {
				$bound[] = $child;
			}
		}

		$editor->replace($targets);

		return [
			...$bound,
			...$this->stageUnlinked($session, $relation, $editor, $removedBefore, $mutation->path()),
		];
	}

	/** @return list<BoundMutation> */
	private function bindToManyExplicit(Session $session, RecordState $ownerRecord, ToManyExplicitMutation $mutation): array
	{
		$relation = $mutation->relation();
		$collection = $relation->getCollection();
		$baseline = ($mutation->update !== [] || $mutation->delete !== [])
			? $this->baselines->loadToMany($session, $ownerRecord, $relation)
			: RelationBaseline::empty();
		$editor = $session->relation($ownerRecord, $relation->getName());
		$bound = [];

		foreach ($mutation->create as $item) {
			[$target, $child] = $this->bindItem($session, $ownerRecord, $relation, $item, RelationBaseline::empty(), 'create');
			$editor->attach($target);
			assert($child instanceof BoundMutation);
			$bound[] = $child;
		}

		foreach ($mutation->update as $item) {
			$this->assertInRelationScope($baseline, $item->identity, $relation, $item->path, 'update');
			[, $child] = $this->bindItem($session, $ownerRecord, $relation, $item, $baseline, 'update', allowUpsert: false, allowSilentRef: false);
			assert($child instanceof BoundMutation);
			$bound[] = $child;
		}

		foreach ($mutation->delete as $index => $key) {
			$path = $mutation->path()->append('delete')->append((int) $index);
			$this->assertInRelationScope($baseline, $key, $relation, $path, 'delete');
			$previous = $this->findRow($collection, $key) ?? throw $this->relatedNotFound($relation, $key, $path, 'delete');
			$bound[] = $this->stageRow($session, $collection, new DirectusMutation([], path: $path), 'delete', $key, $previous);
		}

		return $bound;
	}

	/**
	 * @return array{0: RecordState|Key, 1: ?BoundMutation}
	 */
	private function bindItem(
		Session $session,
		RecordState $ownerRecord,
		RelationInterface $relation,
		RelatedItemInput $item,
		RelationBaseline $baseline,
		string $notFoundOp,
		bool $allowUpsert = true,
		bool $allowSilentRef = true,
	): array {
		$collection = $relation->getCollection();
		$identity = $item->identity;
		$isRetained = ! $item->forceNew && $identity !== null && $baseline->contains($identity);
		$isTargetOwnedFk = $relation instanceof HasOneRelation || $relation instanceof HasManyRelation;

		if ($allowSilentRef && $isRetained && $item->values === []) {
			if (isset($this->pendingRemovedIdentities[$this->identityCacheKey($collection, $identity)])) {
				throw $this->relatedNotFound($relation, $identity, $item->path, $notFoundOp);
			}

			$record = $baseline->findRecord($identity);
			assert($record instanceof RecordState);
			if ($item->relations === []) {
				return [$record, null];
			}

			$child = $this->stageRow(
				$session,
				$collection,
				new DirectusMutation([], $item->relations, $item->path),
				'reference',
				$identity,
				$this->findRow($collection, $identity),
				representation: $baseline->find($identity) ?? $session->identify($collection, $identity),
			);

			return [$record, $child];
		}

		$creating = $item->isNew();
		$previous = null;
		if (! $creating) {
			assert($identity !== null);
			$previous = $this->findRow($collection, $identity);
			if ($previous === null) {
				$creating = $allowUpsert
					&& ($item->values !== [] || $item->relations !== [])
					&& ! isset($this->pendingRemovedIdentities[$this->identityCacheKey($collection, $identity)]);
				if (! $creating) {
					throw $this->relatedNotFound($relation, $identity, $item->path, $notFoundOp);
				}
			} elseif ($allowSilentRef && $item->values === [] && ! $isTargetOwnedFk) {
				if ($item->relations === []) {
					return [$identity, null];
				}

				$child = $this->stageRow(
					$session,
					$collection,
					new DirectusMutation([], $item->relations, $item->path),
					'reference',
					$identity,
					$previous,
					representation: $session->identify($collection, $identity),
				);
				assert($child->rootRecord instanceof RecordState);

				return [$child->rootRecord, $child];
			}
		}

		$child = $this->stageRow(
			$session,
			$collection,
			new DirectusMutation($this->schemas->toPhpValues($collection, $item->values), $item->relations, $item->path),
			$creating ? 'create' : 'update',
			$identity,
			$previous,
			submittedValues: $item->values,
			parentKeys: $this->parentKeysFor($ownerRecord, $relation),
		);
		assert($child->rootRecord instanceof RecordState);

		return [$child->rootRecord, $child];
	}

	/**
	 * @return array<string, true>
	 */
	private function removedHashes(RelationEditor $editor): array
	{
		$hashes = [];
		foreach ($editor->diff()->getRemoved() as $record) {
			$hashes[$record->getStateHash()] = true;
		}

		return $hashes;
	}

	/**
	 * @param array<string, true> $removedBefore
	 * @return list<BoundMutation>
	 */
	private function stageUnlinked(
		Session $session,
		RelationInterface $relation,
		RelationEditor $editor,
		array $removedBefore,
		PayloadPath $basePath,
	): array {
		if (! $relation instanceof HasOneRelation && ! $relation instanceof HasManyRelation) {
			return [];
		}

		$exclusive = $relation->isExclusive();
		if (! $exclusive && ! $relation->isNullable()) {
			return [];
		}

		$collection = $relation->getCollection();
		$bound = [];
		$index = 0;
		foreach ($editor->diff()->getRemoved() as $removedRecord) {
			if (isset($removedBefore[$removedRecord->getStateHash()])) {
				continue;
			}
			$key = $removedRecord->getKey();
			$previous = $key === null ? null : $this->findRow($collection, $key);
			if ($key === null || $previous === null) {
				continue;
			}

			$bound[] = $this->stageRow(
				$session,
				$collection,
				new DirectusMutation([], path: $basePath->append($exclusive ? 'delete' : 'unlink')->append($index++)),
				$exclusive ? 'delete' : 'update',
				$key,
				$previous,
				representation: $session->identify($collection, $key),
			);
		}

		return $bound;
	}

	/** @return array<string, array{RecordState, string}> */
	private function parentKeysFor(RecordState $ownerRecord, RelationInterface $relation): array
	{
		$parentKeys = [];
		if ($relation instanceof HasManyRelation || $relation instanceof HasOneRelation) {
			foreach ($relation->getKeyPairing()->getPairs() as $pair) {
				$parentKeys[$pair['right']] = [$ownerRecord, $pair['left']];
			}
		}

		return $parentKeys;
	}

	private function assertInRelationScope(
		RelationBaseline $baseline,
		?Key $identity,
		RelationInterface $relation,
		PayloadPath $path,
		string $operation,
	): void {
		if ($identity === null) {
			throw RestApiError::validationFailed([$path->toString() => ['Related item identity is required.']]);
		}
		if ($baseline->contains($identity)) {
			return;
		}
		if ($this->findRow($relation->getCollection(), $identity) === null) {
			throw $this->relatedNotFound($relation, $identity, $path, $operation);
		}

		throw RestApiError::relationTargetOutOfScope(
			$relation->getCollection()->getName(),
			$identity->isComposite() ? $identity->getValues() : $identity->getValue(),
			$relation->getName(),
			$path->toString(),
			$operation,
		);
	}

	private function relatedNotFound(RelationInterface $relation, Key $identity, PayloadPath $path, string $operation): RestApiError
	{
		return RestApiError::relatedNotFound(
			$relation->getCollection()->getName(),
			$identity->isComposite() ? $identity->getValues() : $identity->getValue(),
			$relation->getName(),
			$path->toString(),
			$operation,
		);
	}

	/** @return array<string, mixed>|null */
	private function findRow(CollectionInterface $collection, Key $identity): ?array
	{
		$cacheKey = $this->identityCacheKey($collection, $identity);
		if (isset($this->pendingRemovedIdentities[$cacheKey])) {
			return null;
		}
		if (array_key_exists($cacheKey, $this->identityLookupCache)) {
			return $this->identityLookupCache[$cacheKey];
		}

		return $this->identityLookupCache[$cacheKey] = $this->items->findByIdentity($collection, $identity);
	}

	private function identityCacheKey(CollectionInterface $collection, Key $identity): string
	{
		return $collection->getName() . '|' . $identity->getHash();
	}
}
