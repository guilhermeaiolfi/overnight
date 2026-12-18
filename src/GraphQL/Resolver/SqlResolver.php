<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use Closure;
use GraphQL\Type\Definition\ResolveInfo;
use InvalidArgumentException;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\Mapper\Exception\MappingException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\QueryScopePlanner;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Session;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\GraphQL\Error\GraphQLUserError;
use ON\GraphQL\GraphQLContext;
use ON\Validation\ValidationFailedException;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * GraphQL adapter over ON\Data's unified DataRuntime::forUser() query and Session pipelines.
 */
final class SqlResolver implements GraphQLResolverInterface
{
	private readonly GraphQLQueryArguments $queryArgs;
	private readonly GraphQLMutationInput $mutationInput;

	/** @var WeakMap<object, OperationContext> */
	private WeakMap $eagerNodes;

	public function __construct(
		private readonly DataRuntime $runtime,
		private readonly ExecutedWriteValidator $validate,
		private readonly PolicyGate $authorization,
		private readonly PolicyResolver $policies,
		int $defaultLimit = 100,
		int $maxLimit = 1000,
	) {
		$this->queryArgs = new GraphQLQueryArguments($defaultLimit, $maxLimit);
		$this->mutationInput = new GraphQLMutationInput();
		$this->eagerNodes = new WeakMap();
	}

	public function resolveCollection(
		CollectionInterface $collection,
		array $args = [],
		mixed $context = null,
		?ResolveInfo $info = null,
	): array {
		return $this->executeList($collection, $args, $context, $info);
	}

	public function resolveById(
		CollectionInterface $collection,
		string $id,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object {
		return $this->executeGet($collection, $id, $context, $info);
	}

	public function resolveCreate(
		CollectionInterface $collection,
		array $input,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object {
		$user = $this->extractUser($context);

		return $this->runWithErrorTranslation($collection, function () use ($collection, $input, $user, $context, $info): ?object {
			$data = $this->mutationInput->prepareRoot($collection, $input, allowPrimaryKey: false);
			$data = $this->mutationInput->prepareNested($collection, $data);

			/** @var array<string, string> $pathsByHash */
			$pathsByHash = [];
			$validator = $this->validate->decorate(mapException: $this->pathValidationMapper($pathsByHash));
			$session = $this->runtime
				->forUser($user)
				->withValidator($validator, validateDraft: true)
				->session();

			$rootRep = $session->create($data, $collection)->getRepresentation();
			$session->sync();
			$rootRecord = $this->requireRecord($session, $rootRep);
			$this->indexRelationPaths($session, $rootRecord, $pathsByHash);

			try {
				$session->flush();
			} catch (InvalidArgumentException $exception) {
				throw new GraphQLUserError($exception->getMessage(), 'INVALID_INPUT', previous: $exception);
			}

			$this->clearLoaderResults($context);

			$key = $this->resolveKeyAfterFlush($session, $collection, $rootRep, $rootRecord)
				?? throw new LogicException("Unable to determine primary key after creating '{$collection->getName()}'.");

			return $this->reloadAuthorized($collection, $key, $user, $info);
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

		return $this->runWithErrorTranslation($collection, function () use ($collection, $id, $input, $user, $context, $info): ?object {
			$key = $this->mutationInput->parseKey($collection, $id);
			$data = $this->mutationInput->prepareRoot($collection, $input, allowPrimaryKey: true);
			$data = $this->mutationInput->prepareNested($collection, $data);

			$rootOp = new OperationContext($collection, Action::Update, $user, $key, data: $data);
			$this->authorization->authorize($rootOp);

			$existing = $this->scopedLookupRuntime([$collection], $rootOp)->query($collection)->fetchOne($key);
			if (! is_array($existing)) {
				return null;
			}

			/** @var array<string, string> $pathsByHash */
			$pathsByHash = [];
			$validator = $this->validate->decorate(mapException: $this->pathValidationMapper($pathsByHash));
			$session = $this->runtime
				->forUser($user)
				->withValidator($validator, validateDraft: true)
				->session();

			$session->identify($collection, $key);
			$session->getRecords()->get($key)?->mergeCleanValues($existing);

			$rootRep = $session->update($data + $key->getValues(), $collection)->identity($key)->getRepresentation();
			$session->sync();
			$rootRecord = $this->requireRecord($session, $rootRep);
			$this->indexRelationPaths($session, $rootRecord, $pathsByHash);

			try {
				$session->flush();
			} catch (InvalidArgumentException $exception) {
				throw new GraphQLUserError($exception->getMessage(), 'INVALID_INPUT', previous: $exception);
			}

			$this->clearLoaderResults($context);

			return $this->reloadAuthorized($collection, $key, $user, $info);
		});
	}

	public function resolveDelete(
		CollectionInterface $collection,
		string $id,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object {
		$user = $this->extractUser($context);

		return $this->runWithErrorTranslation($collection, function () use ($collection, $id, $user, $context, $info): ?object {
			$key = $this->mutationInput->parseKey($collection, $id);
			$operation = new OperationContext($collection, Action::Delete, $user, $key);
			$this->authorization->authorize($operation);

			$existing = $this->scopedLookupRuntime([$collection], $operation)->query($collection)->fetchOne($key);
			if (! is_array($existing)) {
				return null;
			}

			$snapshot = $this->reloadAuthorized($collection, $key, $user, $info);

			$session = $this->runtime->forUser($user)->session();
			$rep = $session->identify($collection, $key);
			$session->getRecords()->get($key)?->mergeCleanValues($existing);
			$session->remove($rep);
			$session->flush();

			$this->clearLoaderResults($context);

			return $snapshot;
		});
	}

	public function resolvePerform(
		CollectionInterface $collection,
		UnitEnum $permission,
		array $args = [],
		mixed $context = null,
		?ResolveInfo $info = null,
	): mixed {
		$user = $this->extractUser($context);
		$action = $this->runtime->getBehaviors()->operationFor($collection, $permission);
		if ($action === null) {
			throw GraphQLUserError::fromAccessDenied(AccessDeniedException::forUser($user));
		}

		return match ($action) {
			Action::List => $this->executeList($collection, $args, $context, $info, $permission),
			Action::Get => $this->executeGet($collection, (string) ($args['id'] ?? ''), $context, $info, $permission),
			Action::Update => $this->executePerformWrite($collection, $permission, Action::Update, (string) ($args['id'] ?? ''), $user, $context, $info),
			Action::Delete => $this->executePerformWrite($collection, $permission, Action::Delete, (string) ($args['id'] ?? ''), $user, $context, $info),
			default => throw new InvalidArgumentException("Unsupported permission operation '{$action->value}' for '{$permission->name}'."),
		};
	}

	public function resolveRelation(
		mixed $source,
		RelationInterface $relation,
		mixed $context = null,
		?ResolveInfo $info = null,
	): mixed {
		$target = $relation->getCollection();
		$isSingle = $relation->getCardinality()->isSingle();
		if ($target->isHidden()) {
			return $isSingle ? null : [];
		}

		$name = $relation->getName();
		if (is_object($source) && isset($this->eagerNodes[$source]) && property_exists($source, $name)) {
			return $source->{$name};
		}

		// Fallback for detached/custom-resolver parent objects or direct unit calls.
		$parentContext = is_object($source) ? ($this->eagerNodes[$source] ?? null) : null;
		$user = $parentContext !== null ? $parentContext->user : $this->extractUser($context);
		$tree = SelectionExtractor::extractTree($info, $target);
		$fields = $tree['fields'] ?? ['*'];
		$childContext = new OperationContext(
			$target,
			$isSingle ? Action::Get : Action::List,
			$user,
			fields: $fields,
			parent: $parentContext,
			relation: $name,
		);

		return $this->runWithErrorTranslation($target, function () use ($source, $relation, $target, $isSingle, $tree, $fields, $childContext): mixed {
			$this->assertCustomRelationsReadable($tree['customRelations'], $childContext);

			$parent = $relation->getParent();
			$parentValues = $parent instanceof CollectionInterface
				? $this->extractSourceFields($source, $parent->getPrimaryKey())
				: null;

			if ($parent instanceof CollectionInterface && $parentValues !== null) {
				$this->authorization->authorize($childContext);
				$collections = [$parent, $target];
				if ($relation instanceof MembershipCollectionsInterface) {
					array_push($collections, ...$relation->getMembershipCollections());
				}
				$this->collectSelectionCollections($target, $fields, $collections);

				$scopedRuntime = $this->scopedLookupRuntime($collections, $childContext);
				$parentQuery = $scopedRuntime->query($parent);
				$parentQuery->select(...array_map($parentQuery->field(...), $parent->getPrimaryKey()));
				$relRef = $parentQuery->relation($relation->getName());
				$this->applySelectionTree($relRef, $fields, $childContext);
				$row = $parentQuery->fetchOne($parent->getKey($parentValues));
				$related = is_array($row) ? ($row[$relation->getName()] ?? null) : null;

				if ($isSingle) {
					return is_array($related) ? $this->exportRow($target, $related, $childContext) : null;
				}

				return is_array($related)
					? array_map(fn (array $item): object => $this->exportRow($target, $item, $childContext), $related)
					: [];
			}

			if ($relation instanceof MembershipCollectionsInterface) {
				$this->authorization->authorize($childContext);

				return $isSingle ? null : [];
			}

			$pairing = $relation->getKeyPairing();
			$reference = $this->extractSourceFields($source, $pairing->getLeftFields());
			if ($reference === null) {
				$this->authorization->authorize($childContext);

				return $isSingle ? null : [];
			}

			$query = $this->runtime->forUser($childContext->user)->query($target);
			$condition = RelationKeyQuery::referencesCondition($pairing, $query, [$reference]);
			if ($condition === null) {
				$this->authorization->authorize($childContext);

				return $isSingle ? null : [];
			}
			$this->applySelectionTree($query, $fields);
			$query->where($condition);

			if ($isSingle) {
				$row = $query->limit(1)->fetchOne();

				return is_array($row) ? $this->exportRow($target, $row, $childContext) : null;
			}

			return array_map(
				fn (array $row): object => $this->exportRow($target, $row, $childContext),
				$query->fetchAll(),
			);
		});
	}

	public function clearCache(): void
	{
		$this->eagerNodes = new WeakMap();
	}

	/**
	 * @internal Used by GraphQLRegistryGenerator to resolve parent OperationContext for custom field/relation resolvers.
	 */
	public function getNodeOperationContext(object $node): ?OperationContext
	{
		return $this->eagerNodes[$node] ?? null;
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
		?UnitEnum $permission = null,
	): array {
		$user = $this->extractUser($context);
		$conn = SelectionExtractor::extractConnectionSelection($info, $collection);
		$fields = $info === null ? ['*'] : ($conn['items'] ?? []);

		$operation = new OperationContext($collection, Action::List, $user, permission: $permission);

		return $this->runWithErrorTranslation($collection, function () use ($collection, $args, $info, $conn, $fields, $operation, $permission): array {
			$requestRuntime = $this->runtime->forUser($operation->user);
			$query = $requestRuntime->query($collection, permission: $permission);
			$this->queryArgs->applyFilters($query, $collection, $args);

			if ($info !== null && $conn['items'] === null) {
				$this->queryArgs->applyOrderAndPagination($query, $collection, $args);
				if ($conn['totalCount']) {
					$totalCount = $query->count();
				} else {
					$this->authorization->authorize($operation);
					$totalCount = 0;
				}

				return ['items' => [], 'totalCount' => $totalCount];
			}

			$this->applySelectionTree($query, $fields);
			$this->queryArgs->applyOrderAndPagination($query, $collection, $args);
			$this->assertCustomRelationsReadable($conn['customRelations'], $operation);

			$page = $query->fetchWithCounts($conn['totalCount'] ? ['total' => []] : []);
			$rows = $page['rows'];
			$totalCount = $page['counts']['total'] ?? 0;

			$items = array_map(
				fn (array $row): object => $this->exportRow($collection, $row, $operation),
				$rows,
			);

			return ['items' => $items, 'totalCount' => $totalCount];
		});
	}

	private function executeGet(
		CollectionInterface $collection,
		string $id,
		mixed $context,
		?ResolveInfo $info,
		?UnitEnum $permission = null,
	): ?object {
		$user = $this->extractUser($context);

		return $this->runWithErrorTranslation($collection, function () use ($collection, $id, $user, $info, $permission): ?object {
			$key = $this->mutationInput->parseKey($collection, $id);
			$tree = SelectionExtractor::extractTree($info, $collection);
			$fields = $tree['fields'] ?? ['*'];

			$operation = new OperationContext($collection, Action::Get, $user, $key, permission: $permission);
			$query = $this->runtime->forUser($user)->query($collection, permission: $permission);
			$this->applySelectionTree($query, $fields);
			$this->assertCustomRelationsReadable($tree['customRelations'], $operation);

			$row = $query->fetchOne($key);

			return is_array($row) ? $this->exportRow($collection, $row, $operation) : null;
		});
	}

	private function executePerformWrite(
		CollectionInterface $collection,
		UnitEnum $permission,
		Action $action,
		string $id,
		mixed $user,
		mixed $context,
		?ResolveInfo $info,
	): ?object {
		return $this->runWithErrorTranslation($collection, function () use ($collection, $permission, $action, $id, $user, $context, $info): ?object {
			$key = $this->mutationInput->parseKey($collection, $id);
			$operation = new OperationContext($collection, $action, $user, $key, permission: $permission);
			$this->authorization->authorize($operation);

			$existing = $this->scopedLookupRuntime([$collection], $operation)->query($collection)->fetchOne($key);
			if (! is_array($existing)) {
				return null;
			}

			$snapshot = $action === Action::Delete
				? $this->reloadAuthorized($collection, $key, $user, $info)
				: null;

			$requestRuntime = $this->runtime->forUser($user);
			if ($action === Action::Update) {
				$requestRuntime = $requestRuntime->withValidator($this->validate, validateDraft: true);
			}

			$session = $requestRuntime->session();
			$session->perform($collection, $permission, $key);
			$session->getRecords()->get($key)?->mergeCleanValues($existing);
			$session->flush();

			$this->clearLoaderResults($context);

			if ($action === Action::Delete) {
				return $snapshot;
			}

			return $this->reloadAuthorized($collection, $key, $user, $info);
		});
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

		$tree = SelectionExtractor::extractTree($info, $collection);
		$fields = $tree['fields'] ?? ['*'];
		$operation = new OperationContext($collection, Action::Get, $user, $key);
		$query = $this->runtime->forUser($user)->query($collection);
		$this->applySelectionTree($query, $fields);
		$this->assertCustomRelationsReadable($tree['customRelations'], $operation);

		$row = $query->fetchOne($key);

		return is_array($row) ? $this->exportRow($collection, $row, $operation) : null;
	}

	/**
	 * Apply a recursive SelectionExtractor field tree onto a SelectQuery or RelationRef.
	 *
	 * @param array<int|string, mixed> $fields
	 */
	private function applySelectionTree(
		SelectQuery|RelationRef $source,
		array $fields,
		?OperationContext $manualFilterContext = null,
	): void {
		$collection = $source->getCollection();
		$selectAll = false;
		$scalars = [];
		/** @var array<string, array<int|string, mixed>> $relations */
		$relations = [];

		foreach ($fields as $key => $value) {
			if (is_string($key) && is_array($value)) {
				$relations[$key] = $value;

				continue;
			}
			if ($value === '*') {
				$selectAll = true;

				continue;
			}
			if (is_string($value)) {
				$scalars[] = $value;
			}
		}

		if ($manualFilterContext !== null) {
			$readable = $this->policies->readableFields($manualFilterContext);
			$visibleReadable = array_values(array_intersect($collection->getVisibleFields(), $readable));
			if ($selectAll) {
				$scalars = array_values(array_unique([...$visibleReadable, ...$scalars]));
				$selectAll = false;
			}
		}

		$scalars = array_values(array_unique($scalars));
		if ($source instanceof RelationRef) {
			if ($selectAll && $scalars !== []) {
				$source->select($source->all(), ...$scalars);
			} elseif ($selectAll) {
				$source->load();
			} elseif ($scalars !== []) {
				$source->select(...$scalars);
			} else {
				$source->getSelections()->clearDefault();
			}
		} else {
			if ($selectAll && $scalars !== []) {
				$source->select($source->all(), ...array_map($source->field(...), $scalars));
			} elseif (! $selectAll && $scalars !== []) {
				$source->select(...array_map($source->field(...), $scalars));
			} elseif (! $selectAll && $relations !== []) {
				$source->getSelections()->clear();
			} elseif (! $selectAll) {
				$source->getSelections()->clearDefault();
			}
		}

		foreach ($relations as $relationName => $childFields) {
			if (! $collection->hasRelation($relationName)) {
				continue;
			}
			$relation = $collection->getRelation($relationName);
			$childManual = null;
			if ($manualFilterContext !== null) {
				$childManual = new OperationContext(
					$relation->getCollection(),
					$relation->getCardinality()->isMany() ? Action::List : Action::Get,
					$manualFilterContext->user,
					fields: $childFields,
					parent: $manualFilterContext,
					relation: $relationName,
				);
				$this->authorization->authorize($childManual);
			}
			$relRef = $source->relation($relationName);
			$this->applySelectionTree($relRef, $childFields, $childManual);
		}
	}

	/**
	 * @param array<int|string, mixed> $fields
	 * @param list<CollectionInterface> $collections
	 */
	private function collectSelectionCollections(
		CollectionInterface $collection,
		array $fields,
		array &$collections,
	): void {
		foreach ($fields as $key => $value) {
			if (! is_string($key) || ! is_array($value) || ! $collection->hasRelation($key)) {
				continue;
			}
			$relation = $collection->getRelation($key);
			$target = $relation->getCollection();
			$collections[] = $target;
			if ($relation instanceof MembershipCollectionsInterface) {
				array_push($collections, ...$relation->getMembershipCollections());
			}
			$this->collectSelectionCollections($target, $value, $collections);
		}
	}

	/**
	 * Map scalar columns to wire representation, convert nested relations recursively to objects,
	 * and remember each node's OperationContext for custom GraphQL field/relation resolvers.
	 *
	 * @param array<string, mixed> $row
	 */
	private function exportRow(
		CollectionInterface $collection,
		array $row,
		OperationContext $context,
	): object {
		$scalars = [];
		$relations = [];
		foreach ($row as $name => $value) {
			if ($collection->hasRelation($name)) {
				$relations[$name] = $value;
			} else {
				$scalars[$name] = $value;
			}
		}

		$exported = $scalars === [] ? [] : $this->wireMapper($collection, $scalars);

		foreach ($relations as $name => $value) {
			$relation = $collection->getRelation($name);
			$target = $relation->getCollection();
			$childContext = new OperationContext(
				$target,
				$relation->getCardinality()->isMany() ? Action::List : Action::Get,
				$context->user,
				parent: $context,
				relation: $name,
			);

			if ($value === null) {
				$exported[$name] = null;
			} elseif ($relation->getCardinality()->isMany() && is_array($value)) {
				$exported[$name] = array_map(
					fn (mixed $item): mixed => is_array($item) ? $this->exportRow($target, $item, $childContext) : $item,
					$value,
				);
			} elseif (is_array($value)) {
				$exported[$name] = $this->exportRow($target, $value, $childContext);
			} else {
				$exported[$name] = $value;
			}
		}

		$object = (object) $exported;
		$this->eagerNodes[$object] = $context;

		return $object;
	}

	/**
	 * @param array<string, string> $pathsByHash
	 */
	private function indexRelationPaths(Session $session, RecordState $rootRecord, array &$pathsByHash): void
	{
		$rootHash = $rootRecord->getStateHash();
		foreach ($session->getRelations()->getChanged() as $state) {
			if ($state->getOwner()->getStateHash() !== $rootHash) {
				continue;
			}
			$name = $state->getRelationName();
			if ($state instanceof ToOneRelationState) {
				$target = $state->getTarget();
				if ($target !== null) {
					$pathsByHash[$target->getStateHash()] = $name;
				}
			} elseif ($state instanceof ToManyRelationState) {
				foreach ($state->getAdded() as $index => $target) {
					$pathsByHash[$target->getStateHash()] = $name . '.' . $index;
				}
			}
		}
	}

	/**
	 * @param array<string, string> $pathsByHash
	 * @return Closure(ValidationFailedException, ?string): GraphQLUserError
	 */
	private function pathValidationMapper(array &$pathsByHash): Closure
	{
		return static function (ValidationFailedException $exception, ?string $stateHash) use (&$pathsByHash): GraphQLUserError {
			$prefix = $stateHash !== null ? ($pathsByHash[$stateHash] ?? '') : '';
			if ($prefix === '') {
				return GraphQLUserError::validationFailed($exception->getErrors());
			}
			$prefixed = [];
			foreach ($exception->getErrors() as $field => $messages) {
				$prefixed["{$prefix}.{$field}"] = $messages;
			}

			return GraphQLUserError::validationFailed($prefixed);
		};
	}

	/**
	 * @param list<CollectionInterface> $collections
	 */
	private function scopedLookupRuntime(array $collections, OperationContext $context): DataRuntime
	{
		$planner = new QueryScopePlanner($this->runtime->getBehaviors(), $this->policies);
		$scopes = $planner->plan($this->runtime->getScopeContext(), $collections, $context->user, $context, includePolicies: true);

		return $this->runtime
			->withoutAuthorization()
			->withoutBehaviors()
			->withScopeContext($scopes);
	}

	private function requireRecord(Session $session, object $representation): RecordState
	{
		return $session->getRepresentations()->get($representation)?->getSingleRecord()
			?? throw new LogicException('Unable to resolve Session record for staged representation.');
	}

	private function resolveKeyAfterFlush(
		Session $session,
		CollectionInterface $collection,
		object $representation,
		RecordState $record,
	): ?Key {
		if ($record->hasKey()) {
			return $record->getKey();
		}

		$repState = $session->getRepresentations()->get($representation);
		if ($repState instanceof RepresentationState) {
			foreach ($repState->getRecordsForCollection($collection) as $candidate) {
				if ($candidate->hasKey()) {
					return $candidate->getKey();
				}
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $scalars
	 * @return array<string, mixed>
	 */
	private function wireMapper(CollectionInterface $collection, array $scalars): array
	{
		return map($scalars)
			->args($collection)
			->from(PhpRepresentation::class)
			->as(WireRepresentation::class)
			->to([]);
	}

	/**
	 * @param list<string> $customRelations
	 */
	private function assertCustomRelationsReadable(array $customRelations, OperationContext $context): void
	{
		if ($customRelations === []) {
			return;
		}
		$readable = $this->policies->readableFields($context);
		foreach ($customRelations as $relationName) {
			if (! in_array($relationName, $readable, true)) {
				throw AccessDeniedException::forUser($context->user);
			}
		}
	}

	/**
	 * @param list<string> $fieldNames
	 * @return array<string, mixed>|null
	 */
	private function extractSourceFields(mixed $source, array $fieldNames): ?array
	{
		$values = [];
		foreach ($fieldNames as $field) {
			$value = is_array($source) ? ($source[$field] ?? null) : (is_object($source) ? ($source->{$field} ?? null) : null);
			if ($value === null) {
				return null;
			}
			$values[$field] = $value;
		}

		return $values;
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

	private function clearLoaderResults(mixed $context): void
	{
		if ($context instanceof GraphQLContext) {
			$context->clearDataLoaderResults();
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
		} catch (MappingException $exception) {
			throw GraphQLUserError::validationFailed(['_root' => [$exception->getMessage()]]);
		} catch (ValidationFailedException $exception) {
			throw GraphQLUserError::validationFailed($exception->getErrors());
		} catch (Throwable $exception) {
			$mapped = GraphQLUserError::databaseConstraint($exception, $collection);
			if ($mapped !== null) {
				throw $mapped;
			}

			throw $exception;
		}
	}
}
