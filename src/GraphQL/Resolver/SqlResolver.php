<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use DateTimeInterface;
use GraphQL\Deferred;
use GraphQL\Type\Definition\ResolveInfo;
use InvalidArgumentException;
use LogicException;
use ON\Auth\Action;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\Mapper\Exception\ConversionException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Session;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationSchema;
use ON\DataIntegration\BehaviorResolver;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DataIntegration\FlushHooks;
use ON\DataIntegration\OperationContext;
use ON\DataIntegration\QueryScopePlanner;
use ON\GraphQL\DataLoader\GenericDataLoader;
use ON\GraphQL\Error\GraphQLUserError;
use ON\GraphQL\GraphQLContext;
use ON\Validation\ValidationFailedException;
use Psr\Http\Message\UploadedFileInterface;
use stdClass;
use Throwable;
use UnitEnum;
use WeakMap;

class SqlResolver implements GraphQLResolverInterface
{
	private const BATCH_CHUNK_SIZE = 500;

	protected GenericDataLoader $dataLoader;

	/** @var WeakMap<object, array{context: OperationContext, row: array<string, mixed>}> */
	private WeakMap $nodeMeta;

	public function __construct(
		protected Registry $ormRegistry,
		protected DataRuntime $runtime,
		protected PolicyGate $authorization,
		protected PolicyResolver $policies,
		protected BehaviorResolver $behaviors,
		protected QueryScopePlanner $scopes,
		protected ExecutedWriteValidator $validate,
		protected int $defaultLimit = 100,
		protected int $maxLimit = 1000,
		?GenericDataLoader $dataLoader = null,
	) {
		$this->dataLoader = $dataLoader ?? new GenericDataLoader($ormRegistry);
		$this->nodeMeta = new WeakMap();
	}

	public function getNodeOperationContext(object $node): ?OperationContext
	{
		return $this->nodeMeta[$node]['context'] ?? null;
	}

	public function resolveCollection(
		CollectionInterface $collection,
		array $args = [],
		mixed $context = null,
		?ResolveInfo $info = null,
	): array {
		return $this->executeList($collection, $args, $context, $info, null);
	}

	public function resolveById(
		CollectionInterface $collection,
		string $id,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object {
		return $this->executeGet($collection, $id, $context, $info, null);
	}

	public function resolveCreate(
		CollectionInterface $collection,
		array $input,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object {
		$user = $this->extractUser($context);
		[$rawScalars, $nestedInput] = $this->splitWriteInput($collection, $input, allowPrimaryKey: false);
		$this->assertNoConflictingBelongsToKeys($collection, $rawScalars, $nestedInput);
		[$typedScalars, $submittedDates] = $this->normalizeWriteScalars($collection, $rawScalars);

		$operation = new OperationContext(
			$collection,
			Action::Create,
			$user,
			data: $typedScalars + $nestedInput,
		);
		$this->authorize($operation);
		$authorized = clone $operation;

		return $this->runWithErrorTranslation($collection, function () use (
			$collection,
			$operation,
			$authorized,
			$submittedDates,
			$context,
			$info,
		): ?object {
			return $this->behaviors->run($operation, function () use (
				$collection,
				$operation,
				$authorized,
				$submittedDates,
				$context,
				$info,
			): ?object {
				[$rootScalars, $rootNested] = $this->splitOperationData($collection, $operation->data);
				$relations = NestedCreateRelations::resolve($collection, $rootNested);
				$touched = $this->collectTouchedCollections($collection, $relations);
				$scopes = $this->scopes->plan($this->runtime->getScopes(), $touched, $operation->user, $operation);

				$session = $this->runtime->session();
				$rootRep = (object) $rootScalars;
				$session->create($rootRep, $this->projectWriteSchema($collection, array_keys($rootScalars)));
				$session->sync($rootRep);
				$rootRecord = $this->requireSingleRecord($session, $rootRep);
				$rootHash = $rootRecord->getStateHash();

				$pathsByHash = [];
				$submittedDatesByHash = [$rootHash => $submittedDates];

				$this->stageNestedCreates(
					$session,
					$collection,
					$rootRep,
					$rootHash,
					$rootRecord,
					$relations,
					$rootNested,
					$authorized,
					$operation,
					$this->runtime->withScopes($scopes),
					isUpdate: false,
					pathsByHash: $pathsByHash,
					submittedDatesByHash: $submittedDatesByHash,
				);

				$this->flushSession($session, $operation, $scopes, $pathsByHash, $submittedDatesByHash);
				$this->clearLoaderResults($context);

				$key = $this->resolveKeyAfterFlush($session, $collection, $rootRep, $rootRecord, null);

				return $this->reloadAuthorized($collection, $key, $operation->user, $info);
			});
		});
	}

	public function resolveUpdate(
		CollectionInterface $collection,
		string $id,
		array $input,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object {
		$user = $this->extractUser($context);
		$key = $this->parsePrimaryKey($collection, $id);
		[$rawScalars, $nestedInput] = $this->splitWriteInput($collection, $input, allowPrimaryKey: true);
		$rawScalars = $this->withoutPrimaryKeyFields($collection, $rawScalars);
		$this->assertNoConflictingBelongsToKeys($collection, $rawScalars, $nestedInput);
		[$typedScalars, $submittedDates] = $this->normalizeWriteScalars($collection, $rawScalars);

		$operation = new OperationContext(
			$collection,
			Action::Update,
			$user,
			$key,
			data: $typedScalars + $nestedInput,
		);
		$this->authorize($operation);
		$authorized = clone $operation;

		return $this->runWithErrorTranslation($collection, function () use (
			$collection,
			$key,
			$operation,
			$authorized,
			$submittedDates,
			$context,
			$info,
		): ?object {
			return $this->behaviors->run($operation, function () use (
				$collection,
				$key,
				$operation,
				$authorized,
				$submittedDates,
				$context,
				$info,
			): ?object {
				[$rootScalars, $rootNested] = $this->splitOperationData($collection, $operation->data);
				$relations = NestedCreateRelations::resolve($collection, $rootNested);
				$touched = $this->collectTouchedCollections($collection, $relations);
				$scopes = $this->scopes->plan($this->runtime->getScopes(), $touched, $operation->user, $operation);
				$scopedRuntime = $this->runtime->withScopes($scopes);

				$session = $this->runtime->session();
				$rootRep = $this->loadWritableByKey($session, $collection, $key, $scopedRuntime);
				if ($rootRep === null) {
					return null;
				}
				$rootRecord = $this->requireSingleRecord($session, $rootRep);
				$rootHash = $rootRecord->getStateHash();

				foreach ($rootScalars as $fieldName => $value) {
					$rootRep->{$fieldName} = $value;
				}

				$pathsByHash = [];
				$submittedDatesByHash = [$rootHash => $submittedDates];

				$this->stageNestedCreates(
					$session,
					$collection,
					$rootRep,
					$rootHash,
					$rootRecord,
					$relations,
					$rootNested,
					$authorized,
					$operation,
					$scopedRuntime,
					isUpdate: true,
					pathsByHash: $pathsByHash,
					submittedDatesByHash: $submittedDatesByHash,
				);

				$this->flushSession($session, $operation, $scopes, $pathsByHash, $submittedDatesByHash);
				$this->clearLoaderResults($context);

				return $this->reloadAuthorized($collection, $key, $operation->user, $info);
			});
		});
	}

	public function resolveDelete(
		CollectionInterface $collection,
		string $id,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object {
		$user = $this->extractUser($context);
		$key = $this->parsePrimaryKey($collection, $id);
		$operation = new OperationContext($collection, Action::Delete, $user, $key);
		$this->authorize($operation);

		return $this->executeDeleteOperation($collection, $key, $operation, $context, $info);
	}

	public function resolvePerform(
		CollectionInterface $collection,
		UnitEnum $permission,
		array $args = [],
		mixed $context = null,
		?ResolveInfo $info = null,
	): mixed {
		$user = $this->extractUser($context);
		$action = $this->behaviors->operationFor($collection, $permission);
		if ($action === null) {
			throw GraphQLUserError::fromAccessDenied(new AccessDeniedException($user));
		}

		return match ($action) {
			Action::List => $this->executeList($collection, $args, $context, $info, $permission),
			Action::Get => $this->executeGet($collection, (string) ($args['id'] ?? ''), $context, $info, $permission),
			Action::Update => $this->executePerformUpdate($collection, $permission, (string) ($args['id'] ?? ''), $context, $info),
			Action::Delete => $this->executePerformDelete($collection, $permission, (string) ($args['id'] ?? ''), $context, $info),
			default => throw new InvalidArgumentException("Unsupported permission operation '{$action->value}' for '{$permission->name}'."),
		};
	}

	public function resolveRelation(
		mixed $source,
		RelationInterface $relation,
		mixed $context = null,
		?ResolveInfo $info = null,
	): mixed {
		$targetCollection = $relation->getCollection();
		$isSingle = $relation->getCardinality()->isSingle();

		if ($targetCollection->isHidden()) {
			return $isSingle ? null : [];
		}

		$meta = is_object($source) ? ($this->nodeMeta[$source] ?? null) : null;
		$parentContext = $meta['context'] ?? null;
		$user = $parentContext !== null ? $parentContext->user : $this->extractUser($context);
		$requestedFields = SelectionExtractor::extractFields($info);
		$action = $isSingle ? Action::Get : Action::List;

		$childContext = new OperationContext(
			$targetCollection,
			$action,
			$user,
			fields: $requestedFields ?? [],
			parent: $parentContext,
			relation: $relation->getName(),
		);
		$this->authorize($childContext);
		$readable = $this->policies->readableFields($childContext);

		$parentCollection = $relation->getParent();
		$isCustomPermissionSelfRelation = $parentCollection === $targetCollection
			&& $parentContext !== null
			&& $parentContext->permission !== $parentContext->operation;

		if ($relation instanceof MembershipCollectionsInterface) {
			if ($isCustomPermissionSelfRelation) {
				throw new GraphQLUserError(
					'Self-referencing many-to-many relations cannot be traversed from a custom-permission root.',
					'INVALID_OPERATION',
					$relation->getName(),
				);
			}

			return $this->loadRelationViaParentQuery(
				$source,
				$meta['row'] ?? null,
				$relation,
				$parentContext,
				$childContext,
				$readable,
				$requestedFields,
				$context,
			);
		}

		if ($relation instanceof FirstOfManyRelation) {
			if ($isCustomPermissionSelfRelation) {
				return $this->loadDirectTargetRelation(
					$source,
					$meta['row'] ?? null,
					$relation,
					$parentContext,
					$childContext,
					$readable,
					$requestedFields,
					$context,
					$relation->getOrderBy(),
				);
			}

			return $this->loadRelationViaParentQuery(
				$source,
				$meta['row'] ?? null,
				$relation,
				$parentContext,
				$childContext,
				$readable,
				$requestedFields,
				$context,
			);
		}

		return $this->loadDirectTargetRelation(
			$source,
			$meta['row'] ?? null,
			$relation,
			$parentContext,
			$childContext,
			$readable,
			$requestedFields,
			$context,
		);
	}

	public function clearCache(): void
	{
		$this->dataLoader->clear();
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array{items: list<object>, totalCount: int}
	 */
	private function executeList(
		CollectionInterface $collection,
		array $args,
		mixed $context,
		?ResolveInfo $info,
		?UnitEnum $permission,
	): array {
		$user = $this->extractUser($context);
		['items' => $itemFields, 'totalCount' => $wantsCount] = SelectionExtractor::extractConnectionSelection($info);
		$operation = new OperationContext(
			$collection,
			Action::List,
			$user,
			fields: $itemFields ?? [],
			permission: $permission,
		);
		$this->authorize($operation);
		$readable = $this->policies->readableFields($operation);
		$this->assertReadableFilterAndSort($collection, $args, $readable, $user);

		return $this->runWithErrorTranslation($collection, function () use (
			$collection,
			$args,
			$operation,
			$readable,
			$itemFields,
			$wantsCount,
			$info,
		): array {
			return $this->behaviors->run($operation, function () use (
				$collection,
				$args,
				$operation,
				$readable,
				$itemFields,
				$wantsCount,
				$info,
			): array {
				$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $operation->user, $operation);
				$scopedRuntime = $this->runtime->withScopes($scopes);

				$query = $scopedRuntime->query($collection);
				$this->applyFilters($query, $collection, $args);

				$totalCount = $wantsCount ? $query->count() : 0;
				if ($info !== null && $itemFields === null) {
					return [
						'items' => [],
						'totalCount' => $totalCount,
					];
				}

				$selectFields = $this->buildSelectFields($collection, $readable, $itemFields);
				$query->select(...array_map($query->field(...), $selectFields));
				$this->applyOrderBy($query, $collection, $args);
				$this->applyPagination($query, $args);

				$rows = $query->fetchAll();
				$items = array_map(
					fn (array $row): object => $this->exportRecord($collection, $row, $operation, $readable, $itemFields),
					$rows,
				);

				return [
					'items' => $items,
					'totalCount' => $totalCount,
				];
			});
		});
	}

	private function executeGet(
		CollectionInterface $collection,
		string $id,
		mixed $context,
		?ResolveInfo $info,
		?UnitEnum $permission,
	): ?object {
		$user = $this->extractUser($context);
		$key = $this->parsePrimaryKey($collection, $id);
		$requestedFields = SelectionExtractor::extractFields($info);
		$operation = new OperationContext(
			$collection,
			Action::Get,
			$user,
			$key,
			fields: $requestedFields ?? [],
			permission: $permission,
		);
		$this->authorize($operation);
		$readable = $this->policies->readableFields($operation);

		return $this->runWithErrorTranslation($collection, function () use (
			$collection,
			$key,
			$operation,
			$readable,
			$requestedFields,
		): ?object {
			return $this->behaviors->run($operation, function () use (
				$collection,
				$key,
				$operation,
				$readable,
				$requestedFields,
			): ?object {
				$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $operation->user, $operation);
				$scopedRuntime = $this->runtime->withScopes($scopes);

				$query = $scopedRuntime->query($collection);
				$selectFields = $this->buildSelectFields($collection, $readable, $requestedFields);
				$query->select(...array_map($query->field(...), $selectFields));

				$row = $query->fetchOne($key);

				return is_array($row)
					? $this->exportRecord($collection, $row, $operation, $readable, $requestedFields)
					: null;
			});
		});
	}

	private function executePerformUpdate(
		CollectionInterface $collection,
		UnitEnum $permission,
		string $id,
		mixed $context,
		?ResolveInfo $info,
	): ?object {
		$user = $this->extractUser($context);
		$key = $this->parsePrimaryKey($collection, $id);
		$operation = new OperationContext($collection, Action::Update, $user, $key, permission: $permission);
		$this->authorize($operation);

		return $this->runWithErrorTranslation($collection, function () use (
			$collection,
			$permission,
			$key,
			$operation,
			$context,
			$info,
		): ?object {
			return $this->behaviors->run($operation, function () use (
				$collection,
				$permission,
				$key,
				$operation,
				$context,
				$info,
			): ?object {
				if ($operation->data === []) {
					throw new LogicException("Behavior permission '{$permission->name}' must supply write data.");
				}

				[$rootScalars, $rootNested] = $this->splitOperationData($collection, $operation->data);
				if ($rootNested !== []) {
					throw new InvalidArgumentException("Behavior permission '{$permission->name}' does not support nested relation writes.");
				}

				$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $operation->user, $operation);
				$scopedRuntime = $this->runtime->withScopes($scopes);

				$session = $this->runtime->session();
				$rootRep = $this->loadWritableByKey($session, $collection, $key, $scopedRuntime);
				if ($rootRep === null) {
					return null;
				}
				foreach ($rootScalars as $fieldName => $value) {
					$rootRep->{$fieldName} = $value;
				}

				$this->flushSession($session, $operation, $scopes, [], []);
				$this->clearLoaderResults($context);

				// Reload via fresh ordinary Action::Get scope (e.g., restored row is now live).
				return $this->reloadAuthorized($collection, $key, $operation->user, $info);
			});
		});
	}

	private function executePerformDelete(
		CollectionInterface $collection,
		UnitEnum $permission,
		string $id,
		mixed $context,
		?ResolveInfo $info,
	): ?object {
		$user = $this->extractUser($context);
		$key = $this->parsePrimaryKey($collection, $id);
		$operation = new OperationContext($collection, Action::Delete, $user, $key, permission: $permission);
		$this->authorize($operation);

		return $this->executeDeleteOperation($collection, $key, $operation, $context, $info);
	}

	private function executeDeleteOperation(
		CollectionInterface $collection,
		Key $key,
		OperationContext $operation,
		mixed $context,
		?ResolveInfo $info,
	): ?object {
		return $this->runWithErrorTranslation($collection, function () use (
			$collection,
			$key,
			$operation,
			$context,
			$info,
		): ?object {
			return $this->behaviors->run($operation, function () use (
				$collection,
				$key,
				$operation,
				$context,
				$info,
			): ?object {
				$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $operation->user, $operation);
				$scopedRuntime = $this->runtime->withScopes($scopes);

				$session = $this->runtime->session();
				$rootRep = $this->loadWritableByKey($session, $collection, $key, $scopedRuntime);
				if ($rootRep === null) {
					return null;
				}
				$rootRecord = $this->requireSingleRecord($session, $rootRep);
				$snapshot = $this->buildPreDeleteSnapshot(
					$collection,
					$key,
					$rootRecord->getOriginalValues(),
					$operation->user,
					$info,
				);

				$session->remove($rootRep);
				$this->flushSession($session, $operation, $scopes, [], []);
				$this->clearLoaderResults($context);

				return $snapshot;
			});
		});
	}

	/**
	 * Batch-load a direct key-paired relation (HasMany, HasOne, BelongsTo, or self-referencing FirstOfMany)
	 * through a single scoped target SelectQuery using RelationKeyQuery.
	 *
	 * @param array<string, mixed>|null $parentRow
	 * @param list<string> $readable
	 * @param list<string>|null $requestedFields
	 * @param array<string, string> $orderBy
	 */
	private function loadDirectTargetRelation(
		mixed $source,
		?array $parentRow,
		RelationInterface $relation,
		?OperationContext $parentContext,
		OperationContext $childContext,
		array $readable,
		?array $requestedFields,
		mixed $context,
		array $orderBy = [],
	): mixed {
		$parentCollection = $this->parentCollection($relation);
		$targetCollection = $relation->getCollection();
		$isSingle = $relation->getCardinality()->isSingle();
		$pairing = $relation->getKeyPairing();
		$innerFields = $pairing->getLeftFields();
		$outerFields = $pairing->getRightFields();

		$sourceTuple = $this->extractTuple($parentCollection, $source, $parentRow, $innerFields);
		if ($sourceTuple === null) {
			return $isSingle ? null : [];
		}

		$selectFields = $this->buildSelectFields($targetCollection, $readable, $requestedFields, $outerFields);
		$batchBucket = $this->buildBatchBucket(
			'direct',
			$relation,
			$parentContext,
			$childContext->user,
			$selectFields,
		);
		$loader = $this->getDataLoader($context);

		$loaded = $loader->load($batchBucket, $sourceTuple, function (array $batchKeys) use (
			$parentCollection,
			$targetCollection,
			$pairing,
			$outerFields,
			$selectFields,
			$childContext,
			$orderBy,
		): array {
			if ($batchKeys === []) {
				return [];
			}

			$scopes = $this->scopes->plan(
				$this->runtime->getScopes(),
				[$targetCollection],
				$childContext->user,
				$childContext,
			);
			$scopedRuntime = $this->runtime->withScopes($scopes);

			$grouped = [];
			foreach (array_chunk($batchKeys, self::BATCH_CHUNK_SIZE) as $chunk) {
				$coercedChunk = array_map(
					fn (array $keySet): array => $this->coerceTupleValues($parentCollection, $keySet),
					$chunk,
				);
				$condition = RelationKeyQuery::referencesCondition($pairing, $query = $scopedRuntime->query($targetCollection), $coercedChunk);
				if ($condition === null) {
					continue;
				}
				$query->select(...array_map($query->field(...), $selectFields));
				$query->where($condition);
				foreach ($orderBy as $fieldName => $direction) {
					if ($targetCollection->hasField($fieldName)) {
						$query->orderBy(
							strtoupper($direction) === 'DESC'
								? x()->desc($query->field($fieldName))
								: x()->asc($query->field($fieldName))
						);
					}
				}
				foreach ($query->fetchAll() as $row) {
					$tuple = [];
					$missing = false;
					foreach ($outerFields as $outerField) {
						if (! isset($row[$outerField])) {
							$missing = true;

							break;
						}
						$tuple[] = (string) $row[$outerField];
					}
					if (! $missing) {
						$grouped[$this->tupleSignature($tuple)][] = $row;
					}
				}
			}

			$results = [];
			$innerFields = $pairing->getLeftFields();
			foreach ($batchKeys as $i => $keySet) {
				$tuple = [];
				foreach ($innerFields as $innerField) {
					$tuple[] = (string) ($keySet[$innerField] ?? '');
				}
				$results[$i] = $grouped[$this->tupleSignature($tuple)] ?? [];
			}

			return $results;
		});

		return $this->finalizeRelationResult($loaded, $targetCollection, $childContext, $readable, $requestedFields, $isSingle);
	}

	/**
	 * Batch-load M2M (MembershipCollectionsInterface) or FirstOfMany relations via
	 * a scoped parent SelectQuery::relation() so ORM pre-ranking and membership table scopes run natively.
	 *
	 * @param array<string, mixed>|null $parentRow
	 * @param list<string> $readable
	 * @param list<string>|null $requestedFields
	 */
	private function loadRelationViaParentQuery(
		mixed $source,
		?array $parentRow,
		RelationInterface $relation,
		?OperationContext $parentContext,
		OperationContext $childContext,
		array $readable,
		?array $requestedFields,
		mixed $context,
	): mixed {
		$parentCollection = $this->parentCollection($relation);
		$targetCollection = $relation->getCollection();
		$isSingle = $relation->getCardinality()->isSingle();
		$parentKeyFields = $parentCollection->hasPrimaryKey()
			? $parentCollection->getPrimaryKey()
			: $relation->getInnerKeys();

		$sourceTuple = $this->extractTuple($parentCollection, $source, $parentRow, $parentKeyFields);
		if ($sourceTuple === null) {
			return $isSingle ? null : [];
		}

		$selectFields = $this->buildSelectFields($targetCollection, $readable, $requestedFields);
		$batchBucket = $this->buildBatchBucket(
			'parent',
			$relation,
			$parentContext,
			$childContext->user,
			$selectFields,
		);
		$loader = $this->getDataLoader($context);

		$loaded = $loader->load($batchBucket, $sourceTuple, function (array $batchKeys) use (
			$parentCollection,
			$targetCollection,
			$relation,
			$parentKeyFields,
			$selectFields,
			$parentContext,
			$childContext,
			$isSingle,
		): array {
			if ($batchKeys === []) {
				return [];
			}

			$collections = [$parentCollection, $targetCollection];
			if ($relation instanceof MembershipCollectionsInterface) {
				array_push($collections, ...$relation->getMembershipCollections());
			}
			$scopes = $this->scopes->plan(
				$this->runtime->getScopes(),
				$collections,
				$childContext->user,
				$parentContext,
			);
			$scopedRuntime = $this->runtime->withScopes($scopes);

			$grouped = [];
			$relationName = $relation->getName();
			foreach (array_chunk($batchKeys, self::BATCH_CHUNK_SIZE) as $chunk) {
				$query = $scopedRuntime->query($parentCollection);
				$query->select(...array_map($query->field(...), $parentKeyFields));
				$relRef = $query->relation($relationName);
				$relRef->select(...array_map($relRef->field(...), $selectFields));
				$coercedChunk = array_map(
					fn (array $keySet): array => $this->coerceTupleValues($parentCollection, $keySet),
					$chunk,
				);
				$this->applyBatchKeyFilter($query, $parentKeyFields, $coercedChunk);

				foreach ($query->fetchAll() as $row) {
					$tuple = [];
					foreach ($parentKeyFields as $keyField) {
						$tuple[] = (string) ($row[$keyField] ?? '');
					}
					$related = $row[$relationName] ?? null;
					if ($isSingle) {
						$grouped[$this->tupleSignature($tuple)] = is_array($related) ? [$related] : [];
					} else {
						$grouped[$this->tupleSignature($tuple)] = is_array($related) ? $related : [];
					}
				}
			}

			$results = [];
			foreach ($batchKeys as $i => $keySet) {
				$tuple = [];
				foreach ($parentKeyFields as $keyField) {
					$tuple[] = (string) ($keySet[$keyField] ?? '');
				}
				$results[$i] = $grouped[$this->tupleSignature($tuple)] ?? [];
			}

			return $results;
		});

		return $this->finalizeRelationResult($loaded, $targetCollection, $childContext, $readable, $requestedFields, $isSingle);
	}

	/**
	 * Convert cached raw PHP rows into fresh wire stdClass objects tagged with the current child OperationContext.
	 *
	 * @param list<string> $readable
	 * @param list<string>|null $requestedFields
	 */
	private function finalizeRelationResult(
		mixed $loaded,
		CollectionInterface $targetCollection,
		OperationContext $childContext,
		array $readable,
		?array $requestedFields,
		bool $isSingle,
	): mixed {
		$project = function (mixed $rawRows) use ($targetCollection, $childContext, $readable, $requestedFields, $isSingle): mixed {
			$rows = is_array($rawRows) ? $rawRows : [];
			if ($isSingle) {
				$first = $rows[0] ?? null;

				return is_array($first)
					? $this->exportRecord($targetCollection, $first, $childContext, $readable, $requestedFields)
					: null;
			}

			return array_map(
				fn (array $row): object => $this->exportRecord($targetCollection, $row, $childContext, $readable, $requestedFields),
				$rows,
			);
		};

		if ($loaded instanceof Deferred) {
			return $loaded->then($project);
		}

		return $project($loaded);
	}

	/**
	 * @param array<string, RelationInterface> $relations
	 * @param array<string, mixed> $nestedInput
	 * @param array<string, string> $pathsByHash
	 * @param array<string, array<string, array{raw: string, php: DateTimeInterface}>> $submittedDatesByHash
	 */
	private function stageNestedCreates(
		Session $session,
		CollectionInterface $collection,
		object $rootRep,
		string $rootHash,
		RecordState $rootRecord,
		array $relations,
		array $nestedInput,
		OperationContext $authorizedParent,
		OperationContext $rootContext,
		DataRuntime $scopedRuntime,
		bool $isUpdate,
		array &$pathsByHash,
		array &$submittedDatesByHash,
	): void {
		foreach ($relations as $relationName => $relation) {
			$relationData = $nestedInput[$relationName];
			$targetCollection = $relation->getCollection();
			$isMany = $relation->getCardinality()->isMany();

			if ($isMany && (! is_array($relationData) || ! array_is_list($relationData))) {
				throw new GraphQLUserError("Expected a list for relation '{$relationName}'.", 'INVALID_INPUT', $relationName);
			}
			if (! $isMany && ! is_array($relationData)) {
				throw new GraphQLUserError("Expected an object for relation '{$relationName}'.", 'INVALID_INPUT', $relationName);
			}

			if ($isUpdate && $relation instanceof HasOneRelation) {
				$this->assertHasOneUnoccupiedAndSeedBaseline($session, $rootRecord, $relation, $scopedRuntime);
			}

			$children = $isMany ? $relationData : [$relationData];
			$editor = $session->relation($rootRep, $relationName);

			foreach ($children as $index => $childInput) {
				if (! is_array($childInput)) {
					throw new GraphQLUserError("Expected an object for relation '{$relationName}'.", 'INVALID_INPUT', $relationName);
				}

				[$childRawScalars, $childNested] = $this->splitWriteInput($targetCollection, $childInput, allowPrimaryKey: false);
				if ($childNested !== []) {
					throw new GraphQLUserError('Multi-level nested input is not supported.', 'INVALID_INPUT', $relationName);
				}

				[$childTypedScalars, $childSubmittedDates] = $this->normalizeWriteScalars($targetCollection, $childRawScalars);

				$childContext = new OperationContext(
					$targetCollection,
					Action::Create,
					$rootContext->user,
					data: $childTypedScalars,
					parent: $authorizedParent,
					relation: $relationName,
				);
				$this->authorize($childContext);

				$childRep = (object) $childTypedScalars;
				$session->create($childRep, $this->projectWriteSchema($targetCollection, array_keys($childTypedScalars)));
				$session->sync($childRep);
				$childRecord = $this->requireSingleRecord($session, $childRep);
				$childHash = $childRecord->getStateHash();

				$rootContext->recordParents[$childHash] = $rootHash;
				$pathsByHash[$childHash] = $isMany ? "{$relationName}.{$index}" : $relationName;
				$submittedDatesByHash[$childHash] = $childSubmittedDates;

				if ($isMany) {
					$editor->attach($childRep);
				} else {
					$editor->set($childRep);
				}
			}
		}
	}

	/**
	 * Under create-only nested semantics, an existing owner's HasOne relation must be empty.
	 * Reject occupied targets rather than silently unlinking/deleting an existing child, and
	 * seed the known empty baseline required by HasOnePersistencePlanner.
	 */
	private function assertHasOneUnoccupiedAndSeedBaseline(
		Session $session,
		RecordState $ownerRecord,
		HasOneRelation $relation,
		DataRuntime $scopedRuntime,
	): void {
		$pairing = $relation->getKeyPairing();
		$ownerValues = $ownerRecord->getOriginalValues() + $ownerRecord->getValues();
		$reference = [];
		foreach ($pairing->getLeftFields() as $leftField) {
			if (! isset($ownerValues[$leftField])) {
				$session->getRelations()->getOrCreateOne($ownerRecord, $relation->getName())->mergeBaseline(null, true);

				return;
			}
			$reference[$leftField] = $ownerValues[$leftField];
		}

		$target = $relation->getCollection();
		$query = $scopedRuntime->query($target);
		$query->select(...array_map($query->field(...), $target->getPrimaryKey()));
		$condition = RelationKeyQuery::referencesCondition($pairing, $query, [$reference]);
		if ($condition !== null) {
			$query->where($condition)->limit(1);
			if ($query->fetchOne() !== null) {
				throw new GraphQLUserError(
					"Relation '{$relation->getName()}' already has a related record.",
					'INVALID_INPUT',
					$relation->getName(),
				);
			}
		}

		$session->getRelations()->getOrCreateOne($ownerRecord, $relation->getName())->mergeBaseline(null, true);
	}

	/**
	 * @param array<string, string> $pathsByHash
	 * @param array<string, array<string, array{raw: string, php: DateTimeInterface}>> $submittedDatesByHash
	 */
	private function flushSession(
		Session $session,
		OperationContext $rootContext,
		ScopeSet $scopes,
		array $pathsByHash,
		array $submittedDatesByHash,
	): FlushResult {
		$prepareValues = function (array $values, ?string $stateHash) use ($submittedDatesByHash): array {
			$submitted = $stateHash !== null ? ($submittedDatesByHash[$stateHash] ?? []) : [];

			return $this->restoreSubmittedDateValues($values, $submitted);
		};
		$mapException = function (ValidationFailedException $exception, ?string $stateHash) use ($pathsByHash): GraphQLUserError {
			$prefix = $stateHash !== null ? ($pathsByHash[$stateHash] ?? null) : null;

			return $this->toValidationError($exception, $prefix);
		};

		$hooks = new FlushHooks($this->behaviors, $rootContext, $scopes);
		$transformer = $this->validate->wrapTransformer($hooks, $prepareValues, $mapException);

		$result = $session->flush(
			transformer: $transformer,
			beforeCommit: function (FlushResult $flushResult) use ($prepareValues, $mapException): void {
				$this->validate->validateFlushResult($flushResult, $prepareValues, $mapException);
			},
		);

		$hooks->afterCommit($result);

		return $result;
	}

	private function reloadAuthorized(
		CollectionInterface $collection,
		Key $key,
		mixed $user,
		?ResolveInfo $info,
	): ?object {
		if (! $this->authorization->can(new OperationContext($collection, Action::Get, $user, $key))) {
			return null;
		}

		$requestedFields = SelectionExtractor::extractFields($info);
		$getContext = new OperationContext($collection, Action::Get, $user, $key, fields: $requestedFields ?? []);
		$this->authorize($getContext);
		$readable = $this->policies->readableFields($getContext);

		$readScopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $user, $getContext);
		$query = $this->runtime->withScopes($readScopes)->query($collection);
		$selectFields = $this->buildSelectFields($collection, $readable, $requestedFields);
		$query->select(...array_map($query->field(...), $selectFields));
		$row = $query->fetchOne($key);

		return is_array($row)
			? $this->exportRecord($collection, $row, $getContext, $readable, $requestedFields)
			: null;
	}

	/**
	 * @param array<string, mixed> $originalRow
	 */
	private function buildPreDeleteSnapshot(
		CollectionInterface $collection,
		Key $key,
		array $originalRow,
		mixed $user,
		?ResolveInfo $info,
	): ?object {
		if (! $this->authorization->can(new OperationContext($collection, Action::Get, $user, $key))) {
			return null;
		}

		$requestedFields = SelectionExtractor::extractFields($info);
		$getContext = new OperationContext($collection, Action::Get, $user, $key, fields: $requestedFields ?? []);
		$this->authorize($getContext);
		$readable = $this->policies->readableFields($getContext);

		return $this->exportRecord($collection, $originalRow, $getContext, $readable, $requestedFields);
	}

	private function loadWritableByKey(
		Session $session,
		CollectionInterface $collection,
		Key $key,
		DataRuntime $scopedRuntime,
	): ?object {
		$fields = array_values(array_unique([
			...$collection->getPrimaryKey(),
			...$collection->getVisibleFields(),
			...$this->collectRelationInnerKeys($collection, null),
		]));

		$query = $scopedRuntime->query($collection);
		$query->select(...array_map($query->field(...), $fields));
		foreach ($key->getValues() as $fieldName => $value) {
			$query->where(x()->eq($query->field((string) $fieldName), $value));
		}
		$query->limit(1);

		$object = $query->to(stdClass::class)->writable($session)->fetchOne();

		return is_object($object) ? $object : null;
	}

	/**
	 * @param array<string, mixed> $rawRow
	 * @param list<string> $readable
	 * @param list<string>|null $requestedFields
	 */
	private function exportRecord(
		CollectionInterface $collection,
		array $rawRow,
		OperationContext $operationContext,
		array $readable,
		?array $requestedFields,
	): object {
		$visibleScalars = array_values(array_intersect($collection->getVisibleFields(), $readable));
		if ($requestedFields !== null) {
			$allowed = array_values(array_intersect($visibleScalars, $requestedFields));
		} else {
			$allowed = $visibleScalars;
		}

		$publicPhp = array_intersect_key($rawRow, array_flip($allowed));
		$wire = $publicPhp === []
			? []
			: map($publicPhp)
				->args($collection)
				->from(PhpRepresentation::class)
				->as(WireRepresentation::class)
				->to([]);

		$node = (object) $wire;
		$this->nodeMeta[$node] = [
			'context' => $operationContext,
			'row' => $rawRow,
		];

		return $node;
	}

	/**
	 * @param list<string> $readable
	 * @param list<string>|null $requestedFields
	 * @param list<string> $extraFields
	 * @return list<string>
	 */
	private function buildSelectFields(
		CollectionInterface $collection,
		array $readable,
		?array $requestedFields,
		array $extraFields = [],
	): array {
		$fields = [];
		$visibleScalars = array_values(array_intersect($collection->getVisibleFields(), $readable));

		if ($requestedFields !== null) {
			foreach ($requestedFields as $name) {
				if ($collection->hasField($name) && in_array($name, $visibleScalars, true)) {
					$fields[$name] = true;
				}
			}
		} else {
			foreach ($visibleScalars as $name) {
				$fields[$name] = true;
			}
		}

		foreach ($this->collectRelationInnerKeys($collection, $requestedFields) as $innerKey) {
			$fields[$innerKey] = true;
		}

		foreach ($extraFields as $extra) {
			if ($collection->hasField($extra)) {
				$fields[$extra] = true;
			}
		}

		if ($fields === [] && $collection->hasPrimaryKey()) {
			foreach ($collection->getPrimaryKey() as $pkField) {
				$fields[$pkField] = true;
			}
		}

		return array_keys($fields);
	}

	/**
	 * @param list<string>|null $requestedFields
	 * @return list<string>
	 */
	private function collectRelationInnerKeys(CollectionInterface $collection, ?array $requestedFields): array
	{
		$keys = [];
		$requestedMap = $requestedFields !== null ? array_flip($requestedFields) : null;

		foreach ($collection->getRelations() as $relationName => $relation) {
			if ($requestedMap !== null && ! isset($requestedMap[$relationName])) {
				continue;
			}
			$target = $this->ormRegistry->getCollection($relation->getCollectionName());
			if ($target !== null && $target->isHidden()) {
				continue;
			}

			try {
				$innerKeys = $relation->getInnerKeys();
			} catch (LogicException) {
				continue;
			}

			foreach ($innerKeys as $innerKey) {
				if ($collection->hasField($innerKey)) {
					$keys[$innerKey] = true;
				}
			}
			if ($collection->hasPrimaryKey() && ($relation instanceof MembershipCollectionsInterface || $relation instanceof FirstOfManyRelation)) {
				foreach ($collection->getPrimaryKey() as $pkField) {
					$keys[$pkField] = true;
				}
			}
		}

		return array_keys($keys);
	}

	/**
	 * @param array<string, mixed> $args
	 * @param list<string> $readable
	 */
	private function assertReadableFilterAndSort(
		CollectionInterface $collection,
		array $args,
		array $readable,
		mixed $user,
	): void {
		foreach ($collection->getFields() as $name => $field) {
			if ($field->isPrimaryKey() || $field->isHidden() || ! $field->isFilterable()) {
				continue;
			}
			if (array_key_exists($name, $args) && ! in_array($name, $readable, true)) {
				throw GraphQLUserError::fromAccessDenied(new AccessDeniedException($user));
			}
		}

		$sort = $args['sort'] ?? null;
		if (is_string($sort) && $sort !== '' && $collection->hasField($sort)) {
			$field = $collection->getField($sort);
			if ($field->isHidden() || ! in_array($sort, $readable, true)) {
				throw GraphQLUserError::fromAccessDenied(new AccessDeniedException($user));
			}
		}
	}

	/**
	 * @param array<string, mixed> $args
	 */
	private function applyFilters(SelectQuery $query, CollectionInterface $collection, array $args): void
	{
		foreach ($collection->getFields() as $name => $field) {
			if ($field->isPrimaryKey() || $field->isHidden() || ! $field->isFilterable()) {
				continue;
			}
			if (! array_key_exists($name, $args)) {
				continue;
			}

			$value = $args[$name];
			if (is_string($value) && str_contains($value, '%')) {
				$query->where(x()->like($query->field($name), $value));

				continue;
			}

			if ($value !== null) {
				try {
					$converted = map([$name => $value])
						->args($collection)
						->from(WireRepresentation::class)
						->as(PhpRepresentation::class)
						->to([]);
					$value = $converted[$name] ?? $value;
				} catch (ConversionException) {
					// Keep original filter value when already in PHP form.
				}
			}

			$query->where(x()->eq($query->field($name), $value));
		}
	}

	/**
	 * @param array<string, mixed> $args
	 */
	private function applyOrderBy(SelectQuery $query, CollectionInterface $collection, array $args): void
	{
		$sort = $args['sort'] ?? null;
		if (! is_string($sort) || $sort === '' || ! $collection->hasField($sort)) {
			return;
		}
		if ($collection->getField($sort)->isHidden()) {
			return;
		}

		$order = $args['order'] ?? 'ASC';
		$desc = is_string($order) && strtoupper($order) === 'DESC';
		$query->orderBy($desc ? x()->desc($query->field($sort)) : x()->asc($query->field($sort)));
	}

	/**
	 * @param array<string, mixed> $args
	 */
	private function applyPagination(SelectQuery $query, array $args): void
	{
		$limit = null;

		if (isset($args['limit'])) {
			$limit = max(0, (int) $args['limit']);
			if ($this->maxLimit > 0) {
				$limit = min($limit, $this->maxLimit);
			}
		} elseif ($this->defaultLimit > 0) {
			$limit = $this->maxLimit > 0
				? min($this->defaultLimit, $this->maxLimit)
				: $this->defaultLimit;
		} elseif ($this->maxLimit > 0) {
			$limit = $this->maxLimit;
		}

		$offset = isset($args['offset']) ? max(0, (int) $args['offset']) : null;
		if ($offset !== null && $limit === null) {
			$limit = PHP_INT_MAX;
		}

		if ($limit !== null) {
			$query->limit($limit);
		}
		if ($offset !== null) {
			$query->offset($offset);
		}
	}

	/**
	 * @param list<string> $keyFields
	 * @param list<array<string, mixed>> $chunk
	 */
	private function applyBatchKeyFilter(SelectQuery $query, array $keyFields, array $chunk): void
	{
		if (count($keyFields) === 1) {
			$field = $keyFields[0];
			$values = array_map(static fn (array $row): mixed => $row[$field], $chunk);
			$query->where(x()->in($query->field($field), $values));

			return;
		}

		$predicates = [];
		foreach ($chunk as $row) {
			$parts = [];
			foreach ($keyFields as $field) {
				$parts[] = x()->eq($query->field($field), $row[$field]);
			}
			$predicates[] = x()->and(...$parts);
		}
		$query->where(x()->or(...$predicates));
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function splitWriteInput(CollectionInterface $collection, array $input, bool $allowPrimaryKey): array
	{
		$scalars = [];
		$nested = [];

		foreach ($input as $key => $value) {
			$name = (string) $key;
			if ($name === '_empty') {
				continue;
			}

			if ($collection->hasField($name)) {
				$field = $collection->getField($name);
				if ($field->isHidden()) {
					throw new GraphQLUserError("Unknown field '{$name}'.", 'INVALID_INPUT', $name);
				}
				if ($field->isPrimaryKey() && ! $allowPrimaryKey) {
					throw new GraphQLUserError("Primary key field '{$name}' cannot be set directly.", 'INVALID_INPUT', $name);
				}
				$scalars[$name] = $value;

				continue;
			}

			if ($collection->hasRelation($name)) {
				$nested[$name] = $value;

				continue;
			}

			throw new GraphQLUserError("Unknown field '{$name}'.", 'INVALID_INPUT', $name);
		}

		return [$scalars, $nested];
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function splitOperationData(CollectionInterface $collection, array $data): array
	{
		$scalars = [];
		$nested = [];
		foreach ($data as $key => $value) {
			$name = (string) $key;
			if ($collection->hasField($name)) {
				$scalars[$name] = $value;
			} elseif ($collection->hasRelation($name)) {
				$nested[$name] = $value;
			} else {
				throw new GraphQLUserError("Unknown field '{$name}'.", 'INVALID_INPUT', $name);
			}
		}

		return [$scalars, $nested];
	}

	/**
	 * Reject conflicting scalar FK input when the corresponding BelongsTo nested relation is also supplied.
	 *
	 * @param array<string, mixed> $scalars
	 * @param array<string, mixed> $nested
	 */
	private function assertNoConflictingBelongsToKeys(
		CollectionInterface $collection,
		array $scalars,
		array $nested,
	): void {
		foreach (array_keys($nested) as $relationName) {
			$relation = $collection->getRelation((string) $relationName);
			if (! $relation instanceof BelongsToRelation) {
				continue;
			}
			foreach ($relation->getInnerKeys() as $innerKey) {
				if (array_key_exists($innerKey, $scalars)) {
					throw new GraphQLUserError(
						"Cannot provide both '{$innerKey}' and nested relation '{$relationName}'.",
						'INVALID_INPUT',
						(string) $relationName,
					);
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $scalars
	 * @return array{0: array<string, mixed>, 1: array<string, array{raw: string, php: DateTimeInterface}>}
	 */
	private function normalizeWriteScalars(CollectionInterface $collection, array $scalars): array
	{
		$convertible = [];
		foreach ($scalars as $field => $value) {
			if ($value instanceof UploadedFileInterface) {
				continue;
			}
			// GraphQL maps decimal fields to Float; convert finite floats to base-10 strings for DecimalFieldType.
			if (is_float($value) && $collection->hasField((string) $field) && $collection->getField((string) $field)->getType() === 'decimal') {
				$value = (string) $value;
			}
			$convertible[$field] = $value;
		}

		$typed = $scalars;
		if ($convertible !== []) {
			try {
				$mapped = map($convertible)
					->args($collection)
					->from(WireRepresentation::class)
					->as(PhpRepresentation::class)
					->to([]);
			} catch (ConversionException|InvalidArgumentException) {
				try {
					$mapped = map($convertible)
						->args($collection)
						->from(PhpRepresentation::class)
						->as(PhpRepresentation::class)
						->to([]);
				} catch (ConversionException|InvalidArgumentException $exception) {
					throw GraphQLUserError::validationFailed(['_root' => [$exception->getMessage()]]);
				}
			}
			$typed = array_replace($typed, $mapped);
		}

		$submittedDates = [];
		foreach ($scalars as $field => $rawValue) {
			if (is_string($rawValue) && ($typed[$field] ?? null) instanceof DateTimeInterface) {
				$submittedDates[(string) $field] = ['raw' => $rawValue, 'php' => $typed[$field]];
			}
		}

		return [$typed, $submittedDates];
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, array{raw: string, php: DateTimeInterface}> $submittedDates
	 * @return array<string, mixed>
	 */
	private function restoreSubmittedDateValues(array $values, array $submittedDates): array
	{
		if ($submittedDates === []) {
			return $values;
		}

		foreach ($values as $field => $value) {
			$name = (string) $field;
			$submitted = $submittedDates[$name] ?? null;
			if (
				$value instanceof DateTimeInterface
				&& $submitted !== null
				&& $value == $submitted['php']
			) {
				$values[$name] = $submitted['raw'];
			}
		}

		return $values;
	}

	private function toValidationError(ValidationFailedException $exception, ?string $prefix): GraphQLUserError
	{
		if ($prefix === null || $prefix === '') {
			return GraphQLUserError::validationFailed($exception->getErrors());
		}

		$errors = [];
		foreach ($exception->getErrors() as $field => $messages) {
			$errors["{$prefix}.{$field}"] = $messages;
		}

		return GraphQLUserError::validationFailed($errors);
	}

	/**
	 * @param array<string, mixed> $scalars
	 * @return array<string, mixed>
	 */
	private function withoutPrimaryKeyFields(CollectionInterface $collection, array $scalars): array
	{
		foreach ($collection->getPrimaryKey() as $pkField) {
			unset($scalars[$pkField]);
		}

		return $scalars;
	}

	/**
	 * @param array<string, RelationInterface> $relations
	 * @return list<CollectionInterface>
	 */
	private function collectTouchedCollections(CollectionInterface $root, array $relations): array
	{
		$touched = [$root];
		foreach ($relations as $relation) {
			$touched[] = $relation->getCollection();
			if ($relation instanceof MembershipCollectionsInterface) {
				foreach ($relation->getMembershipCollections() as $membership) {
					$touched[] = $membership;
				}
			}
		}

		return $touched;
	}

	/**
	 * @param list<string> $fieldNames
	 */
	private function projectWriteSchema(CollectionInterface $collection, array $fieldNames): RepresentationSchema
	{
		$names = array_values(array_unique(array_filter(
			[...$collection->getPrimaryKey(), ...$fieldNames],
			static fn (string $name): bool => $collection->hasField($name),
		)));
		if ($names === []) {
			return RepresentationSchema::forPrimaryKey($collection);
		}

		$query = $this->runtime->query($collection);

		return $query->select(...array_map($query->field(...), $names))->projection();
	}

	private function parsePrimaryKey(CollectionInterface $collection, string $id): Key
	{
		$pkFields = $collection->getPrimaryKey();
		if (count($pkFields) === 1) {
			$pkField = $pkFields[0];
			$value = $id;

			try {
				$mapped = map([$pkField => $id])
					->args($collection)
					->from(WireRepresentation::class)
					->as(PhpRepresentation::class)
					->to([]);
				$value = $mapped[$pkField] ?? $id;
			} catch (ConversionException) {
				// Keep raw value when conversion fails; query/key handles validation.
			}

			return $collection->getKey([$pkField => $value]);
		}

		$decoded = base64_decode(strtr($id, '-_', '+/') . str_repeat('=', (4 - strlen($id) % 4) % 4), true);
		if ($decoded === false) {
			throw new GraphQLUserError('Invalid primary key.', 'INVALID_INPUT', 'id');
		}
		$data = json_decode($decoded, true);
		if (! is_array($data)) {
			throw new GraphQLUserError('Invalid primary key.', 'INVALID_INPUT', 'id');
		}

		try {
			$typed = map($data)
				->args($collection)
				->from(WireRepresentation::class)
				->as(PhpRepresentation::class)
				->to([]);

			return $collection->getKey($typed);
		} catch (Throwable $exception) {
			throw new GraphQLUserError('Invalid primary key.', 'INVALID_INPUT', 'id', $exception);
		}
	}

	private function resolveKeyAfterFlush(
		Session $session,
		CollectionInterface $collection,
		object $representation,
		RecordState $rootRecord,
		?Key $fallback,
	): Key {
		if ($rootRecord->hasKey()) {
			return $rootRecord->getKey();
		}

		$repState = $session->getRepresentations()->get($representation);
		if ($repState instanceof RepresentationState) {
			foreach ($repState->getRecordsForCollection($collection) as $record) {
				if ($record->hasKey()) {
					return $record->getKey();
				}
			}
		}

		if ($fallback !== null) {
			return $fallback;
		}

		throw new GraphQLUserError('Created record could not be loaded.', 'DATABASE_ERROR');
	}

	private function requireSingleRecord(Session $session, object $representation): RecordState
	{
		$record = $session->getRepresentations()->get($representation)?->getSingleRecord();
		if (! $record instanceof RecordState) {
			throw new GraphQLUserError('Unable to resolve session record.', 'INTERNAL_ERROR');
		}

		return $record;
	}

	/**
	 * @param array<string, mixed>|null $rawRow
	 * @param list<string> $fieldNames
	 * @return array<string, mixed>|null
	 */
	private function extractTuple(
		CollectionInterface $collection,
		mixed $source,
		?array $rawRow,
		array $fieldNames,
	): ?array {
		$tuple = [];
		foreach ($fieldNames as $fieldName) {
			$value = null;
			if ($rawRow !== null && array_key_exists($fieldName, $rawRow)) {
				$value = $rawRow[$fieldName];
			} else {
				$column = $collection->hasField($fieldName) ? $collection->getField($fieldName)->getColumn() : $fieldName;
				if (is_array($source)) {
					$value = $source[$fieldName] ?? $source[$column] ?? null;
				} elseif (is_object($source)) {
					$value = $source->{$fieldName} ?? $source->{$column} ?? null;
				}
			}

			if ($value === null) {
				return null;
			}

			$tuple[$fieldName] = $value;
		}

		return $tuple;
	}

	/**
	 * @param array<string, mixed> $tuple
	 * @return array<string, mixed>
	 */
	private function coerceTupleValues(CollectionInterface $collection, array $tuple): array
	{
		$fields = [];
		foreach ($tuple as $fieldName => $value) {
			if ($collection->hasField((string) $fieldName) && $value !== null) {
				$fields[(string) $fieldName] = $value;
			}
		}
		if ($fields === []) {
			return $tuple;
		}

		try {
			$typed = map($fields)
				->args($collection)
				->from(WireRepresentation::class)
				->as(PhpRepresentation::class)
				->to([]);

			return array_replace($tuple, $typed);
		} catch (ConversionException) {
			return $tuple;
		}
	}

	/**
	 * @param list<string> $selectFields
	 */
	private function buildBatchBucket(
		string $mode,
		RelationInterface $relation,
		?OperationContext $parentContext,
		mixed $user,
		array $selectFields,
	): string {
		$sorted = $selectFields;
		sort($sorted);

		$parentKey = $parentContext !== null
			? spl_object_id($parentContext) . ':' . $parentContext->permission::class . ':' . $parentContext->permission->name
			: 'root';
		$userKey = match (true) {
			$user === null => 'guest',
			is_object($user) => 'obj:' . spl_object_id($user),
			is_scalar($user) => 'scalar:' . (string) $user,
			default => 'hash:' . md5(serialize($user)),
		};

		return implode('|', [
			$mode,
			$relation->getParent()->getName(),
			$relation->getName(),
			$relation->getCollection()->getName(),
			$relation->getCardinality()->name,
			$parentKey,
			$userKey,
			implode(',', $sorted),
		]);
	}

	/**
	 * @param list<string> $values
	 */
	private function tupleSignature(array $values): string
	{
		return json_encode($values, JSON_THROW_ON_ERROR);
	}

	private function getDataLoader(mixed $context): GenericDataLoader
	{
		if ($context instanceof GraphQLContext) {
			return $context->getDataLoader($this->ormRegistry);
		}

		return $this->dataLoader;
	}

	private function clearLoaderResults(mixed $context): void
	{
		if ($context instanceof GraphQLContext) {
			$context->clearDataLoaderResults();
		}
		$this->dataLoader->clearResults();
	}

	private function parentCollection(RelationInterface $relation): CollectionInterface
	{
		$parent = $relation->getParent();
		assert($parent instanceof CollectionInterface);

		return $parent;
	}

	private function extractUser(mixed $context): mixed
	{
		if ($context instanceof GraphQLContext) {
			return $context->getUser();
		}
		if (is_array($context) && array_key_exists('user', $context)) {
			return $context['user'];
		}

		return null;
	}

	private function authorize(OperationContext $operation): void
	{
		try {
			$this->authorization->authorize($operation);
		} catch (AccessDeniedException $exception) {
			throw GraphQLUserError::fromAccessDenied($exception);
		}
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private function runWithErrorTranslation(CollectionInterface $collection, callable $callback): mixed
	{
		try {
			return $callback();
		} catch (GraphQLUserError $exception) {
			throw $exception;
		} catch (AccessDeniedException $exception) {
			throw GraphQLUserError::fromAccessDenied($exception);
		} catch (ValidationFailedException $exception) {
			throw GraphQLUserError::validationFailed($exception->getErrors());
		} catch (Throwable $exception) {
			$constraint = GraphQLUserError::databaseConstraint($exception, $collection);
			if ($constraint !== null) {
				throw $constraint;
			}

			throw $exception;
		}
	}
}
