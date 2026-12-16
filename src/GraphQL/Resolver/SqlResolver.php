<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use Closure;
use GraphQL\Type\Definition\ResolveInfo;
use InvalidArgumentException;
use LogicException;
use ON\Auth\Action;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\Mapper\Exception\MappingException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Session;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\DataIntegration\AuthorizedSelection;
use ON\DataIntegration\BehaviorResolver;
use ON\DataIntegration\CollectionReader;
use ON\DataIntegration\CollectionWriter;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DataIntegration\OperationContext;
use ON\DataIntegration\QueryScopePlanner;
use ON\DataIntegration\WriteGraph;
use ON\GraphQL\Error\GraphQLUserError;
use ON\GraphQL\GraphQLContext;
use ON\Validation\ValidationFailedException;
use stdClass;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * Thin GraphQL adapter over ON\DataIntegration's shared CollectionReader, CollectionWriter,
 * AuthorizedSelection, and WriteGraph.
 */
final class SqlResolver implements GraphQLResolverInterface
{
	private readonly CollectionReader $reader;
	private readonly CollectionWriter $writer;
	private readonly GraphQLQueryArguments $queryArgs;
	private readonly GraphQLMutationInput $mutationInput;

	/** @var WeakMap<object, OperationContext> */
	private WeakMap $eagerNodes;

	public function __construct(
		private readonly DataRuntime $runtime,
		private readonly PolicyGate $authorization,
		private readonly PolicyResolver $policies,
		private readonly BehaviorResolver $behaviors,
		private readonly QueryScopePlanner $scopes,
		ExecutedWriteValidator $validate,
		int $defaultLimit = 100,
		int $maxLimit = 1000,
	) {
		$this->reader = new CollectionReader($runtime, $authorization, $policies, $behaviors, $scopes);
		$this->writer = new CollectionWriter($authorization, $behaviors, $validate);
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
		$data = $this->mutationInput->prepareRoot($collection, $input, allowPrimaryKey: false);
		$operation = new OperationContext($collection, Action::Create, $user, data: $data);

		return $this->runWithErrorTranslation($collection, function () use ($collection, $operation, $context, $info): ?object {
			return $this->writer->run($operation, function (OperationContext $authorized) use ($collection, $operation, $context, $info): ?object {
				$operation->data = $this->mutationInput->prepareNested($collection, $operation->data);
				$touched = WriteGraph::touchedCollections($collection, $operation->data);
				$scopes = $this->scopes->plan($this->runtime->getScopes(), $touched, $operation->user, $operation);

				$session = $this->runtime->session();
				$graph = new WriteGraph($session, $this->authorization);
				$rootRep = $graph->stage($operation, $authorized);
				$session->sync();
				$rootRecord = $this->requireRecord($session, $rootRep);
				$graph->populateRecordParents($operation);

				$this->flushGraph($session, $operation, $scopes, $graph);
				$this->clearLoaderResults($context);

				$key = $this->resolveKeyAfterFlush($session, $collection, $rootRep, $rootRecord)
					?? throw new LogicException("Unable to determine primary key after creating '{$collection->getName()}'.");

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
		$key = $this->mutationInput->parseKey($collection, $id);
		$data = $this->mutationInput->prepareRoot($collection, $input, allowPrimaryKey: true);
		$operation = new OperationContext($collection, Action::Update, $user, $key, data: $data);

		return $this->runWithErrorTranslation($collection, function () use ($collection, $key, $operation, $context, $info): ?object {
			return $this->writer->run($operation, function (OperationContext $authorized) use ($collection, $key, $operation, $context, $info): ?object {
				$operation->data = $this->mutationInput->prepareNested($collection, $operation->data);
				$touched = WriteGraph::touchedCollections($collection, $operation->data);
				$scopes = $this->scopes->plan($this->runtime->getScopes(), $touched, $operation->user, $operation);
				$scopedRuntime = $this->runtime->withScopes($scopes);

				$session = $this->runtime->session();
				$query = $scopedRuntime->query($collection);
				foreach (array_keys($operation->data) as $name) {
					$relation = $collection->getRelation((string) $name);
					if ($relation instanceof HasOneRelation) {
						$relRef = $query->relation((string) $name);
						$relRef->select(...array_map($relRef->field(...), $relation->getCollection()->getPrimaryKey()));
					}
				}
				$rootRep = $query->to(stdClass::class)->writable($session)->fetchOne($key);
				if (! is_object($rootRep)) {
					return null;
				}
				$rootRecord = $this->requireRecord($session, $rootRep);

				$graph = new WriteGraph($session, $this->authorization);

				try {
					$graph->stageIntoExisting($rootRep, $rootRecord, $operation, $authorized);
				} catch (InvalidArgumentException $exception) {
					throw new GraphQLUserError($exception->getMessage(), 'INVALID_INPUT', previous: $exception);
				}
				$session->sync();
				$graph->populateRecordParents($operation);

				$this->flushGraph($session, $operation, $scopes, $graph);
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
		$key = $this->mutationInput->parseKey($collection, $id);
		$operation = new OperationContext($collection, Action::Delete, $user, $key);

		return $this->executeDelete($collection, $key, $operation, $context, $info);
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
			Action::Delete => (function () use ($collection, $permission, $args, $user, $context, $info): ?object {
				$key = $this->mutationInput->parseKey($collection, (string) ($args['id'] ?? ''));

				return $this->executeDelete(
					$collection,
					$key,
					new OperationContext($collection, Action::Delete, $user, $key, permission: $permission),
					$context,
					$info,
				);
			})(),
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
		$childContext = new OperationContext(
			$target,
			$isSingle ? Action::Get : Action::List,
			$user,
			fields: $tree['fields'] ?? ['*'],
			parent: $parentContext,
			relation: $name,
		);

		return $this->runWithErrorTranslation($target, function () use ($source, $relation, $target, $isSingle, $tree, $childContext): mixed {
			$afterAuthorize = $this->assertCustomRelationsReadable($tree['customRelations'], $childContext->user);

			if ($relation instanceof MembershipCollectionsInterface || $relation instanceof FirstOfManyRelation) {
				return $this->resolveDetachedParentRelation($source, $relation, $childContext, $afterAuthorize);
			}

			$pairing = $relation->getKeyPairing();
			$reference = $this->extractSourceFields($source, $pairing->getLeftFields());
			if ($reference === null) {
				$this->authorization->authorize($childContext);

				return $isSingle ? null : [];
			}

			return $this->reader->run(
				$childContext,
				function (SelectQuery $query, AuthorizedSelection $selection, array $relationScopes) use ($pairing, $reference, $target, $isSingle): mixed {
					$condition = RelationKeyQuery::referencesCondition($pairing, $query, [$reference]);
					if ($condition === null) {
						return $isSingle ? null : [];
					}
					$selection->select($query, $relationScopes, $target);
					$query->where($condition);
					if ($isSingle) {
						$row = $query->limit(1)->fetchOne();

						return is_array($row) ? $this->exportObject($selection, $row) : null;
					}

					return array_map(
						fn (array $row): object => $this->exportObject($selection, $row),
						$query->fetchAll(),
					);
				},
				afterAuthorize: $afterAuthorize,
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
		if ($permission !== null) {
			$this->assertNoSelfM2M($collection, $fields);
		}

		$operation = new OperationContext($collection, Action::List, $user, fields: $fields, permission: $permission);

		return $this->runWithErrorTranslation($collection, function () use ($collection, $args, $info, $conn, $operation): array {
			return $this->reader->run(
				$operation,
				function (SelectQuery $query, AuthorizedSelection $selection, array $relationScopes) use ($collection, $args, $info, $conn): array {
					$this->queryArgs->applyFilters($query, $collection, $args);
					$totalCount = $conn['totalCount'] ? $query->count() : 0;

					if ($info !== null && $conn['items'] === null) {
						return ['items' => [], 'totalCount' => $totalCount];
					}

					$selection->select($query, $relationScopes, $collection);
					$this->queryArgs->applyOrderAndPagination($query, $collection, $args);

					$items = array_map(
						fn (array $row): object => $this->exportObject($selection, $row),
						$query->fetchAll(),
					);

					return ['items' => $items, 'totalCount' => $totalCount];
				},
				afterAuthorize: function (AuthorizedSelection $selection, array $readable) use ($collection, $args, $conn, $operation): void {
					$this->queryArgs->assertReadable($collection, $args, $readable, $operation->user);
					($this->assertCustomRelationsReadable($conn['customRelations'], $operation->user))($selection, $readable);
				},
			);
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
		$key = $this->mutationInput->parseKey($collection, $id);
		$tree = SelectionExtractor::extractTree($info, $collection);
		$fields = $tree['fields'] ?? ['*'];
		if ($permission !== null) {
			$this->assertNoSelfM2M($collection, $fields);
		}

		$operation = new OperationContext($collection, Action::Get, $user, $key, fields: $fields, permission: $permission);

		return $this->runWithErrorTranslation($collection, function () use ($collection, $key, $tree, $operation): ?object {
			return $this->reader->run(
				$operation,
				function (SelectQuery $query, AuthorizedSelection $selection, array $relationScopes) use ($collection, $key): ?object {
					$selection->select($query, $relationScopes, $collection);
					$row = $query->fetchOne($key);

					return is_array($row) ? $this->exportObject($selection, $row) : null;
				},
				afterAuthorize: $this->assertCustomRelationsReadable($tree['customRelations'], $operation->user),
			);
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
		$key = $this->mutationInput->parseKey($collection, $id);
		$operation = new OperationContext($collection, Action::Update, $user, $key, permission: $permission);

		return $this->runWithErrorTranslation($collection, function () use ($collection, $permission, $key, $operation, $context, $info): ?object {
			return $this->writer->run($operation, function () use ($collection, $permission, $key, $operation, $context, $info): ?object {
				if ($operation->data === []) {
					throw new LogicException("Behavior permission '{$permission->name}' must supply write data.");
				}
				foreach (array_keys($operation->data) as $name) {
					if (! $collection->hasField((string) $name)) {
						throw new InvalidArgumentException("Behavior permission '{$permission->name}' does not support nested relation writes.");
					}
				}

				$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $operation->user, $operation);
				$scopedRuntime = $this->runtime->withScopes($scopes);

				$session = $this->runtime->session();
				$rootRep = $scopedRuntime->query($collection)->to(stdClass::class)->writable($session)->fetchOne($key);
				if (! is_object($rootRep)) {
					return null;
				}
				foreach ($operation->data as $fieldName => $value) {
					$rootRep->{$fieldName} = $value;
				}

				$this->writer->flush($session, $operation, $scopes, validateDraft: true);
				$this->clearLoaderResults($context);

				return $this->reloadAuthorized($collection, $key, $operation->user, $info);
			});
		});
	}

	private function executeDelete(
		CollectionInterface $collection,
		Key $key,
		OperationContext $operation,
		mixed $context,
		?ResolveInfo $info,
	): ?object {
		return $this->runWithErrorTranslation($collection, function () use ($collection, $key, $operation, $context, $info): ?object {
			return $this->writer->run($operation, function () use ($collection, $key, $operation, $context, $info): ?object {
				$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $operation->user, $operation);
				$scopedRuntime = $this->runtime->withScopes($scopes);

				$session = $this->runtime->session();
				$rootRep = $scopedRuntime->query($collection)->to(stdClass::class)->writable($session)->fetchOne($key);
				if (! is_object($rootRep)) {
					return null;
				}
				$rootRecord = $this->requireRecord($session, $rootRep);
				$snapshot = $this->buildPreDeleteSnapshot($collection, $key, $rootRecord->getOriginalValues(), $operation->user, $info);

				$session->remove($rootRep);
				$this->writer->flush($session, $operation, $scopes, validateDraft: false);
				$this->clearLoaderResults($context);

				return $snapshot;
			});
		});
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

		$tree = SelectionExtractor::extractTree($info, $collection);
		$fields = $tree['fields'] ?? ['*'];
		$hasNested = array_filter($fields, static fn (mixed $v, int|string $k): bool => is_string($k), ARRAY_FILTER_USE_BOTH) !== [];
		if ($hasNested) {
			$loaded = $this->reloadAuthorized($collection, $key, $user, $info);
			if ($loaded !== null) {
				return $loaded;
			}
		}

		$getContext = new OperationContext($collection, Action::Get, $user, $key, fields: $fields);
		$this->authorization->authorize($getContext);
		$readable = $this->policies->readableFields($getContext);
		$selection = new AuthorizedSelection($getContext, $this->authorization, $this->policies);
		($this->assertCustomRelationsReadable($tree['customRelations'], $user))($selection, $readable);

		return $this->exportObject($selection, $originalRow);
	}

	private function reloadAuthorized(
		CollectionInterface $collection,
		Key $key,
		mixed $user,
		?ResolveInfo $info,
	): ?object {
		$tree = SelectionExtractor::extractTree($info, $collection);
		$reloaded = $this->reader->reload(
			$collection,
			$key,
			$user,
			fields: $tree['fields'] ?? ['*'],
			mapScalars: $this->wireMapper(...),
			asObject: true,
			onObject: $this->rememberNode(...),
			afterAuthorize: $this->assertCustomRelationsReadable($tree['customRelations'], $user),
		);

		return is_object($reloaded) ? $reloaded : null;
	}

	private function flushGraph(
		Session $session,
		OperationContext $operation,
		ScopeSet $scopes,
		WriteGraph $graph,
	): void {
		$pathsByHash = $graph->pathsByHash();

		$mapException = static function (ValidationFailedException $exception, ?string $stateHash) use ($pathsByHash): GraphQLUserError {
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

		$this->writer->flush(
			$session,
			$operation,
			$scopes,
			validateDraft: true,
			mapException: $mapException,
		);
	}

	/**
	 * @param Closure(AuthorizedSelection, list<string>): void $afterAuthorize
	 */
	private function resolveDetachedParentRelation(
		mixed $source,
		RelationInterface $relation,
		OperationContext $childContext,
		Closure $afterAuthorize,
	): mixed {
		$parent = $relation->getParent();
		if (! $parent instanceof CollectionInterface) {
			throw new LogicException("Relation '{$relation->getName()}' has no parent collection.");
		}
		$isSingle = $relation->getCardinality()->isSingle();
		$parentValues = $this->extractSourceFields($source, $parent->getPrimaryKey());
		if ($parentValues === null) {
			$this->authorization->authorize($childContext);

			return $isSingle ? null : [];
		}

		return $this->reader->run(
			$childContext,
			function (SelectQuery $targetQuery, AuthorizedSelection $selection) use ($parent, $parentValues, $relation, $childContext, $isSingle): mixed {
				$collections = [$parent, ...iterator_to_array($selection->collections(), false)];
				if ($relation instanceof MembershipCollectionsInterface) {
					array_push($collections, ...$relation->getMembershipCollections());
				}
				$scopes = $this->scopes->plan($this->runtime->getScopes(), $collections, $childContext->user);
				$parentQuery = $this->runtime->withScopes($scopes)->query($parent);
				$parentQuery->select(...array_map($parentQuery->field(...), $parent->getPrimaryKey()));
				$selection->select($parentQuery->relation($relation->getName()));
				$row = $parentQuery->fetchOne($parent->getKey($parentValues));
				$related = is_array($row) ? ($row[$relation->getName()] ?? null) : null;

				if ($isSingle) {
					return is_array($related) ? $this->exportObject($selection, $related) : null;
				}

				return is_array($related)
					? array_map(fn (array $item): object => $this->exportObject($selection, $item), $related)
					: [];
			},
			afterAuthorize: $afterAuthorize,
		);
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
	 * @param array<string, mixed> $row
	 */
	private function exportObject(AuthorizedSelection $selection, array $row): object
	{
		$exported = $selection->export($row, $this->wireMapper(...), asObject: true, onObject: $this->rememberNode(...));
		assert(is_object($exported));

		return $exported;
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

	private function rememberNode(object $node, OperationContext $context): void
	{
		$this->eagerNodes[$node] = $context;
	}

	/**
	 * @param list<string> $customRelations
	 * @return Closure(AuthorizedSelection, list<string>): void
	 */
	private function assertCustomRelationsReadable(array $customRelations, mixed $user): Closure
	{
		return static function (AuthorizedSelection $selection, array $readable) use ($customRelations, $user): void {
			foreach ($customRelations as $relationName) {
				if (! in_array($relationName, $readable, true)) {
					throw new AccessDeniedException($user);
				}
			}
		};
	}

	/**
	 * @param array<int|string, mixed> $fields
	 */
	private function assertNoSelfM2M(CollectionInterface $collection, array $fields): void
	{
		foreach ($fields as $key => $value) {
			if (! is_string($key)) {
				continue;
			}
			$relation = $collection->getRelation($key);
			if ($relation instanceof MembershipCollectionsInterface && $relation->getCollection() === $collection) {
				throw new GraphQLUserError(
					'Self-referencing many-to-many relations cannot be traversed from a custom-permission root.',
					'INVALID_OPERATION',
					$key,
				);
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
