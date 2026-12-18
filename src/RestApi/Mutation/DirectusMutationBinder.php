<?php

declare(strict_types=1);

namespace ON\RestApi\Mutation;

use DateTimeInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationEditor;
use ON\Data\ORM\Session;
use ON\Data\Policy\PolicyGate;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\Mutation\Payload\DirectusMutation;
use ON\RestApi\Mutation\Payload\PayloadPath;
use ON\RestApi\Mutation\Payload\RelatedItemInput;
use ON\RestApi\Mutation\Payload\RelationMutation;
use ON\RestApi\Mutation\Payload\ToManyExplicitMutation;
use ON\RestApi\Mutation\Payload\ToManyImplicitMutation;
use ON\RestApi\Mutation\Payload\ToOneKind;
use ON\RestApi\Mutation\Payload\ToOneMutation;
use ON\RestApi\Support\PrimaryKey;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Binds Directus-normalized mutations onto ON\Data Session save intents and RelationEditor edits,
 * enforcing collection policies and planned query scopes at every node.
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
		private readonly DataRuntime $runtime,
		?MutationSchemaFactory $schemas = null,
		?RelationBaselineReader $baselines = null,
	) {
		$this->schemas = $schemas ?? new MutationSchemaFactory($runtime);
		$this->baselines = $baselines ?? new RelationBaselineReader($runtime);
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

	/** @return array<string, mixed>|null */
	public function findExistingRow(CollectionInterface $collection, Key $identity, DataRuntime $scopedRuntime): ?array
	{
		return $this->findRow($collection, $identity, $scopedRuntime);
	}

	/**
	 * @param array<string, mixed> $submittedValues
	 */
	public function bindCreate(
		Session $session,
		CollectionInterface $collection,
		DirectusMutation $mutation,
		DataRuntime $scopedRuntime,
		?OperationContext $authorizedContext = null,
		?PolicyGate $authorization = null,
		bool $valuesArePhp = false,
		array $submittedValues = [],
	): BoundMutation {
		return $this->bindRoot(
			$session,
			$collection,
			$mutation,
			'create',
			null,
			$scopedRuntime,
			$authorizedContext,
			$authorization,
			$valuesArePhp,
			$submittedValues,
		);
	}

	/**
	 * @param array<string, mixed> $submittedValues
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 */
	public function bindUpdate(
		Session $session,
		CollectionInterface $collection,
		DirectusMutation $mutation,
		Key|string|int $identity,
		DataRuntime $scopedRuntime,
		?OperationContext $authorizedContext = null,
		?PolicyGate $authorization = null,
		bool $valuesArePhp = false,
		array $submittedValues = [],
		?callable $checkPrecondition = null,
	): BoundMutation {
		return $this->bindRoot(
			$session,
			$collection,
			$mutation,
			'update',
			$identity instanceof Key ? $identity : PrimaryKey::of($collection)->getValue($identity),
			$scopedRuntime,
			$authorizedContext,
			$authorization,
			$valuesArePhp,
			$submittedValues,
			$checkPrecondition,
		);
	}

	/**
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 */
	public function bindDelete(
		Session $session,
		CollectionInterface $collection,
		Key|string|int $identity,
		DataRuntime $scopedRuntime,
		?callable $checkPrecondition = null,
	): BoundMutation {
		$key = $identity instanceof Key ? $identity : PrimaryKey::of($collection)->getValue($identity);
		$previous = $this->findRow($collection, $key, $scopedRuntime) ?? throw RestApiError::notFound();
		if ($checkPrecondition !== null) {
			$checkPrecondition($collection, $key, $previous);
		}

		$bound = $this->stageRow(
			$session,
			$collection,
			new DirectusMutation([]),
			'delete',
			$key,
			$previous,
			$scopedRuntime,
		);
		$session->remove($bound->representation);

		return $bound;
	}

	/**
	 * @param array<string, mixed> $submittedValues
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 */
	private function bindRoot(
		Session $session,
		CollectionInterface $collection,
		DirectusMutation $mutation,
		string $operation,
		?Key $identity,
		DataRuntime $scopedRuntime,
		?OperationContext $authorizedContext,
		?PolicyGate $authorization,
		bool $valuesArePhp,
		array $submittedValues,
		?callable $checkPrecondition = null,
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
			$previous = ($identity === null ? null : $this->findRow($collection, $identity, $scopedRuntime))
				?? throw RestApiError::notFound();
			if ($checkPrecondition !== null) {
				assert($identity instanceof Key);
				$checkPrecondition($collection, $identity, $previous);
			}
		}

		$bound = $this->stageRow(
			$session,
			$collection,
			new DirectusMutation($values, $mutation->relations, $mutation->path),
			$operation,
			$identity,
			$previous,
			$scopedRuntime,
			authorizedContext: $authorizedContext,
			authorization: $authorization,
			submittedValues: $submittedValues,
		);
		if ($operation === 'update') {
			foreach ($values as $field => $value) {
				$bound->representation->{$field} = $value;
			}
		}

		return $bound;
	}

	/**
	 * @param array<string, mixed>|null $previous
	 * @param array<string, mixed> $submittedValues
	 */
	private function stageRow(
		Session $session,
		CollectionInterface $collection,
		DirectusMutation $mutation,
		string $operation,
		?Key $identity,
		?array $previous,
		DataRuntime $scopedRuntime,
		?object $representation = null,
		?OperationContext $authorizedContext = null,
		?PolicyGate $authorization = null,
		array $submittedValues = [],
	): BoundMutation {
		$creating = $operation === 'create';
		$deleting = $operation === 'delete';
		$fields = array_map('strval', array_keys($mutation->values));

		if ($creating) {
			$seed = $mutation->values + ($identity?->getValues() ?? []);
			$representation = (object) $seed;
			$session->create($representation, $this->schemas->projectFields($collection, array_keys($seed), $scopedRuntime));
			$session->sync($representation);
			$record = $session->getRepresentations()->get($representation)?->getSingleRecord()
				?? throw RestApiError::validationFailed(['_root' => ['Unable to resolve Session record for mutation binding.']]);
		} else {
			assert($identity !== null);
			if ($operation === 'reference') {
				$representation ??= $session->identify($collection, $identity);
			} else {
				$representation ??= $this->schemas->loadWritable(
					$session,
					$collection,
					$identity,
					$deleting ? null : $fields,
					$scopedRuntime,
				);
			}
			$record = $session->getRepresentations()->get($representation)?->getSingleRecord()
				?? throw RestApiError::validationFailed(['_root' => ['Unable to resolve Session record for mutation binding.']]);
			if ($previous !== null) {
				$record->mergeCleanValues($previous);
			}
			if ($deleting) {
				$this->pendingRemovedIdentities[$this->identityCacheKey($collection, $identity)] = true;
			}
		}

		$bound = new BoundMutation(
			operation: $operation,
			collection: $collection,
			representation: $representation,
			mutation: $mutation,
			identity: $identity,
			path: $mutation->path,
			rootRecord: $record,
			submittedValues: $submittedValues,
		);
		if ($mutation->relations !== []) {
			$bound->related = $this->bindRelations(
				$session,
				$record,
				$mutation->relations,
				$scopedRuntime,
				$authorizedContext,
				$authorization,
			);
		}

		return $bound;
	}

	/**
	 * @param list<RelationMutation> $relations
	 * @return list<BoundMutation>
	 */
	private function bindRelations(
		Session $session,
		RecordState $ownerRecord,
		array $relations,
		DataRuntime $scopedRuntime,
		?OperationContext $ownerContext,
		?PolicyGate $authorization,
	): array {
		$bound = [];
		foreach ($relations as $mutation) {
			if ($mutation->relation()->getCollection()->isHidden()) {
				throw RestApiError::invalidField($mutation->path()->toString());
			}

			$children = match (true) {
				$mutation instanceof ToOneMutation => $this->bindToOne($session, $ownerRecord, $mutation, $scopedRuntime, $ownerContext, $authorization),
				$mutation instanceof ToManyImplicitMutation => $this->bindToManyImplicit($session, $ownerRecord, $mutation, $scopedRuntime, $ownerContext, $authorization),
				$mutation instanceof ToManyExplicitMutation => $this->bindToManyExplicit($session, $ownerRecord, $mutation, $scopedRuntime, $ownerContext, $authorization),
				default => [],
			};
			array_push($bound, ...$children);
		}

		return $bound;
	}

	/** @return list<BoundMutation> */
	private function bindToOne(
		Session $session,
		RecordState $ownerRecord,
		ToOneMutation $mutation,
		DataRuntime $scopedRuntime,
		?OperationContext $ownerContext,
		?PolicyGate $authorization,
	): array {
		$mutation->assertValid();
		$relation = $mutation->relation();
		$baseline = $relation instanceof HasOneRelation
			? $this->baselines->seed($session, $ownerRecord, $relation, $scopedRuntime)
			: RelationBaseline::empty();
		$editor = $session->relation($ownerRecord, $relation->getName());
		$removedBefore = $this->removedHashes($editor);

		if ($mutation->kind === ToOneKind::Clear) {
			$editor->clear();

			return $this->stageUnlinked($session, $relation, $editor, $removedBefore, $mutation->path(), $scopedRuntime, $ownerContext, $authorization);
		}

		$item = $mutation->item ?? ($mutation->identity !== null
			? new RelatedItemInput($mutation->identity, [], [], $mutation->path())
			: null);
		if ($item === null) {
			return [];
		}

		[$target, $child] = $this->bindItem(
			$session,
			$relation,
			$item,
			$baseline,
			$mutation->item === null ? 'assign' : 'reference',
			$scopedRuntime,
			$ownerContext,
			$authorization,
		);
		$editor->set($target);
		if ($child !== null) {
			$this->stageMemberUpdate($editor, $child);
		}

		return [
			...($child === null ? [] : [$child]),
			...$this->stageUnlinked($session, $relation, $editor, $removedBefore, $mutation->path(), $scopedRuntime, $ownerContext, $authorization),
		];
	}

	/** @return list<BoundMutation> */
	private function bindToManyImplicit(
		Session $session,
		RecordState $ownerRecord,
		ToManyImplicitMutation $mutation,
		DataRuntime $scopedRuntime,
		?OperationContext $ownerContext,
		?PolicyGate $authorization,
	): array {
		$relation = $mutation->relation();
		$baseline = $this->baselines->seed($session, $ownerRecord, $relation, $scopedRuntime);
		$editor = $session->relation($ownerRecord, $relation->getName());
		$removedBefore = $this->removedHashes($editor);

		$targets = $bound = [];
		foreach ($mutation->items as $item) {
			[$target, $child] = $this->bindItem($session, $relation, $item, $baseline, 'reference', $scopedRuntime, $ownerContext, $authorization);
			$targets[] = $target;
			if ($child !== null) {
				$bound[] = $child;
			}
		}

		$editor->replace($targets);
		foreach ($bound as $child) {
			$this->stageMemberUpdate($editor, $child);
		}

		return [
			...$bound,
			...$this->stageUnlinked($session, $relation, $editor, $removedBefore, $mutation->path(), $scopedRuntime, $ownerContext, $authorization),
		];
	}

	/** @return list<BoundMutation> */
	private function bindToManyExplicit(
		Session $session,
		RecordState $ownerRecord,
		ToManyExplicitMutation $mutation,
		DataRuntime $scopedRuntime,
		?OperationContext $ownerContext,
		?PolicyGate $authorization,
	): array {
		$relation = $mutation->relation();
		$collection = $relation->getCollection();
		$baseline = ($mutation->update !== [] || $mutation->delete !== [])
			? $this->baselines->seed($session, $ownerRecord, $relation, $scopedRuntime)
			: RelationBaseline::empty();
		$editor = $session->relation($ownerRecord, $relation->getName());
		$bound = [];

		foreach ($mutation->create as $item) {
			[$target, $child] = $this->bindItem($session, $relation, $item, RelationBaseline::empty(), 'create', $scopedRuntime, $ownerContext, $authorization);
			$editor->attach($target);
			assert($child instanceof BoundMutation);
			$bound[] = $child;
		}

		foreach ($mutation->update as $item) {
			$this->assertInRelationScope($baseline, $item->identity, $relation, $item->path, 'update', $scopedRuntime);
			[, $child] = $this->bindItem($session, $relation, $item, $baseline, 'update', $scopedRuntime, $ownerContext, $authorization, allowUpsert: false, allowSilentRef: false);
			assert($child instanceof BoundMutation);
			$this->stageMemberUpdate($editor, $child);
			$bound[] = $child;
		}

		foreach ($mutation->delete as $index => $key) {
			$path = $mutation->path()->append('delete')->append((int) $index);
			$this->assertInRelationScope($baseline, $key, $relation, $path, 'delete', $scopedRuntime);
			$this->authorizeChild($collection, Action::Delete, $key, [], $ownerContext, $relation->getName(), $authorization);
			$previous = $this->findRow($collection, $key, $scopedRuntime) ?? throw $this->relatedNotFound($relation, $key, $path, 'delete');
			$editor->delete($key);
			$bound[] = $this->stageRow($session, $collection, new DirectusMutation([], path: $path), 'delete', $key, $previous, $scopedRuntime);
		}

		return $bound;
	}

	/** Membership must be established before an existing member can be patched. */
	private function stageMemberUpdate(RelationEditor $editor, BoundMutation $child): void
	{
		if ($child->operation !== 'create') {
			$editor->update($child->representation, $child->mutation->values);
		}
	}

	/**
	 * @return array{0: RecordState|Key, 1: ?BoundMutation}
	 */
	private function bindItem(
		Session $session,
		RelationInterface $relation,
		RelatedItemInput $item,
		RelationBaseline $baseline,
		string $notFoundOp,
		DataRuntime $scopedRuntime,
		?OperationContext $ownerContext,
		?PolicyGate $authorization,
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

			$childContext = $this->authorizeChild(
				$collection,
				Action::Update,
				$identity,
				$this->relationDataKeys($item->relations),
				$ownerContext,
				$relation->getName(),
				$authorization,
			);
			$child = $this->stageRow(
				$session,
				$collection,
				new DirectusMutation([], $item->relations, $item->path),
				'reference',
				$identity,
				$this->findRow($collection, $identity, $scopedRuntime),
				$scopedRuntime,
				representation: $baseline->find($identity) ?? $session->identify($collection, $identity),
				authorizedContext: $childContext,
				authorization: $authorization,
			);

			return [$record, $child];
		}

		$creating = $item->isNew();
		$previous = null;
		if (! $creating) {
			assert($identity !== null);
			$previous = $this->findRow($collection, $identity, $scopedRuntime);
			if ($previous === null) {
				$creating = $allowUpsert
					&& ($item->values !== [] || $item->relations !== [])
					&& ! isset($this->pendingRemovedIdentities[$this->identityCacheKey($collection, $identity)]);
				if (! $creating) {
					throw $this->relatedNotFound($relation, $identity, $item->path, $notFoundOp);
				}
			} elseif ($allowSilentRef && $item->values === [] && ! $isTargetOwnedFk) {
				$this->authorizeChild($collection, Action::Get, $identity, [], $ownerContext, $relation->getName(), $authorization);
				if ($item->relations === []) {
					return [$identity, null];
				}

				$childContext = $this->authorizeChild(
					$collection,
					Action::Update,
					$identity,
					$this->relationDataKeys($item->relations),
					$ownerContext,
					$relation->getName(),
					$authorization,
				);
				$child = $this->stageRow(
					$session,
					$collection,
					new DirectusMutation([], $item->relations, $item->path),
					'reference',
					$identity,
					$previous,
					$scopedRuntime,
					representation: $session->identify($collection, $identity),
					authorizedContext: $childContext,
					authorization: $authorization,
				);
				assert($child->rootRecord instanceof RecordState);

				return [$child->rootRecord, $child];
			}
		}

		$action = $creating ? Action::Create : Action::Update;
		$phpValues = $this->schemas->toPhpValues($collection, $item->values);
		$childData = $phpValues + $this->relationDataKeys($item->relations);
		if ($creating && $identity !== null) {
			$childData += $identity->getValues();
		}
		if (! $creating && $isTargetOwnedFk && ! $baseline->contains($identity)) {
			foreach ($relation->getOuterKeys() as $fkField) {
				if (! array_key_exists($fkField, $childData)) {
					$childData[$fkField] = null;
				}
			}
		}
		$childContext = $this->authorizeChild(
			$collection,
			$action,
			$creating ? null : $identity,
			$childData,
			$ownerContext,
			$relation->getName(),
			$authorization,
		);

		// A bare assignment has only the FK effect generated by set()/replace().
		if ($allowSilentRef && ! $creating && $item->values === [] && $item->relations === []) {
			return [$identity, null];
		}

		$submittedDates = [];
		foreach ($item->values as $field => $rawValue) {
			if (is_string($rawValue) && ($phpValues[$field] ?? null) instanceof DateTimeInterface) {
				$submittedDates[(string) $field] = ['raw' => $rawValue, 'php' => $phpValues[$field]];
			}
		}

		$child = $this->stageRow(
			$session,
			$collection,
			new DirectusMutation($phpValues, $item->relations, $item->path),
			$creating ? 'create' : 'update',
			$identity,
			$previous,
			$scopedRuntime,
			authorizedContext: $childContext,
			authorization: $authorization,
			submittedValues: $submittedDates,
		);
		assert($child->rootRecord instanceof RecordState);

		return [$child->rootRecord, $child];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function authorizeChild(
		CollectionInterface $collection,
		Action $action,
		?Key $key,
		array $data,
		?OperationContext $parent,
		string $relationName,
		?PolicyGate $authorization,
	): ?OperationContext {
		if ($authorization === null || $parent === null) {
			return null;
		}

		$context = new OperationContext(
			$collection,
			$action,
			$parent->user,
			$key,
			data: $data,
			parent: $parent,
			relation: $relationName,
		);
		$authorization->authorize($context);

		return $context;
	}

	/**
	 * @param list<RelationMutation> $relations
	 * @return array<string, mixed>
	 */
	private function relationDataKeys(array $relations): array
	{
		$data = [];
		foreach ($relations as $relation) {
			$data[$relation->relation()->getName()] = [];
		}

		return $data;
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
		DataRuntime $scopedRuntime,
		?OperationContext $ownerContext,
		?PolicyGate $authorization,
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
			$previous = $key === null ? null : $this->findRow($collection, $key, $scopedRuntime);
			if ($key === null || $previous === null) {
				continue;
			}

			$this->authorizeChild(
				$collection,
				$exclusive ? Action::Delete : Action::Update,
				$key,
				$exclusive ? [] : array_fill_keys($relation->getOuterKeys(), null),
				$ownerContext,
				$relation->getName(),
				$authorization,
			);

			$bound[] = $this->stageRow(
				$session,
				$collection,
				new DirectusMutation([], path: $basePath->append($exclusive ? 'delete' : 'unlink')->append($index++)),
				$exclusive ? 'delete' : 'update',
				$key,
				$previous,
				$scopedRuntime,
				representation: $session->identify($collection, $key),
			);
		}

		return $bound;
	}

	private function assertInRelationScope(
		RelationBaseline $baseline,
		?Key $identity,
		RelationInterface $relation,
		PayloadPath $path,
		string $operation,
		DataRuntime $scopedRuntime,
	): void {
		if ($identity === null) {
			throw RestApiError::validationFailed([$path->toString() => ['Related item identity is required.']]);
		}
		if ($baseline->contains($identity)) {
			return;
		}
		if ($this->findRow($relation->getCollection(), $identity, $scopedRuntime) === null) {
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
	private function findRow(CollectionInterface $collection, Key $identity, DataRuntime $scopedRuntime): ?array
	{
		$cacheKey = $this->identityCacheKey($collection, $identity);
		if (isset($this->pendingRemovedIdentities[$cacheKey])) {
			return null;
		}
		if (array_key_exists($cacheKey, $this->identityLookupCache)) {
			return $this->identityLookupCache[$cacheKey];
		}

		return $this->identityLookupCache[$cacheKey] = $this->schemas->findByIdentity($collection, $identity, $scopedRuntime);
	}

	private function identityCacheKey(CollectionInterface $collection, Key $identity): string
	{
		return $collection->getName() . '|' . $identity->getHash();
	}
}
