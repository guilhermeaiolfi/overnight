<?php

declare(strict_types=1);

namespace ON\RestApi\Mutation;

use DateTimeInterface;
use InvalidArgumentException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Key;
use ON\Data\Mapper\Exception\MappingException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\QueryScopePlanner;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Session;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\Scope\ScopeContext;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\Mutation\Payload\DirectusPayloadParser;
use ON\RestApi\Mutation\Payload\RelationMutation;
use ON\RestApi\Mutation\Payload\ToManyExplicitMutation;
use ON\RestApi\Mutation\Payload\ToManyImplicitMutation;
use ON\RestApi\Mutation\Payload\ToOneMutation;
use ON\RestApi\Payload\MutationInputMerger;
use ON\RestApi\Support\MutationInput;
use ON\RestApi\Support\PrimaryKey;
use ON\Validation\ValidationFailedException;
use Throwable;
use UnitEnum;

/**
 * Coordinates Directus REST mutations over ON\Data's unified DataRuntime::forUser()
 * Session pipeline, preserving Directus relation edits, If-Match preconditions,
 * path-aware validation errors, and authorized post-commit reloads.
 *
 * Batch operations share one Session and one flush (one transaction when the
 * command executor is transactional).
 */
final class MutationCoordinator
{
	public function __construct(
		private readonly DirectusMutationBinder $binder,
		private readonly DirectusPayloadParser $parser,
		private readonly DataRuntime $runtime,
		private readonly PolicyGate $authorization,
		private readonly PolicyResolver $policies,
		private readonly ExecutedWriteValidator $validate,
	) {
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $files
	 * @param class-string $output
	 * @return array<string, mixed>|null
	 */
	public function create(
		CollectionInterface $collection,
		array $input,
		array $files = [],
		mixed $user = null,
		string $output = PhpRepresentation::class,
		string $inputRepresentation = PhpRepresentation::class,
	): ?array {
		return $this->write(
			Action::Create,
			$collection,
			[['input' => $input, 'files' => $files]],
			$user,
			$output,
			$inputRepresentation,
		)[0] ?? null;
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $files
	 * @param class-string $output
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 * @return array<string, mixed>|null
	 */
	public function update(
		CollectionInterface $collection,
		Key|string|int $identity,
		array $input,
		array $files = [],
		mixed $user = null,
		string $output = PhpRepresentation::class,
		string $inputRepresentation = PhpRepresentation::class,
		?callable $checkPrecondition = null,
	): ?array {
		return $this->write(
			Action::Update,
			$collection,
			[['identity' => $identity, 'input' => $input, 'files' => $files]],
			$user,
			$output,
			$inputRepresentation,
			$checkPrecondition,
		)[0] ?? null;
	}

	/**
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 */
	public function delete(
		CollectionInterface $collection,
		Key|string|int $identity,
		mixed $user = null,
		?callable $checkPrecondition = null,
	): bool {
		return $this->batchDelete($collection, [$identity], $user, $checkPrecondition);
	}

	/**
	 * @param list<array<string, mixed>> $inputs
	 * @param class-string $output
	 * @return list<array<string, mixed>|null>
	 */
	public function batchCreate(
		CollectionInterface $collection,
		array $inputs,
		mixed $user = null,
		string $output = PhpRepresentation::class,
		string $inputRepresentation = PhpRepresentation::class,
	): array {
		$items = array_map(static fn (array $input): array => ['input' => $input], $inputs);

		return $this->write(Action::Create, $collection, $items, $user, $output, $inputRepresentation);
	}

	/**
	 * @param list<array{identity: Key|string|int, input: array<string, mixed>}> $items
	 * @param class-string $output
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 * @return list<array<string, mixed>|null>
	 */
	public function batchUpdate(
		CollectionInterface $collection,
		array $items,
		mixed $user = null,
		string $output = PhpRepresentation::class,
		string $inputRepresentation = PhpRepresentation::class,
		?callable $checkPrecondition = null,
	): array {
		return $this->write(Action::Update, $collection, $items, $user, $output, $inputRepresentation, $checkPrecondition);
	}

	/**
	 * @param list<Key|string|int> $identities
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 */
	public function batchDelete(
		CollectionInterface $collection,
		array $identities,
		mixed $user = null,
		?callable $checkPrecondition = null,
	): bool {
		if ($identities === []) {
			return true;
		}

		$primaryKey = PrimaryKey::of($collection);
		$keys = [];
		foreach ($identities as $identity) {
			$key = $primaryKey->getValue($identity);
			$this->authorization->authorize(new OperationContext($collection, Action::Delete, $user, $key));
			$keys[] = $key;
		}

		$rootContext = new OperationContext(
			$collection,
			Action::Delete,
			$user,
			count($keys) === 1 ? $keys[0] : null,
		);
		$scopedLookup = $this->scopedLookupRuntime([$collection], $rootContext);

		$this->binder->resetLookupCache();
		$session = $this->runtime->forUser($user)->session();
		foreach ($keys as $key) {
			$this->binder->bindDelete($session, $collection, $key, $scopedLookup, $checkPrecondition);
		}

		$this->flushSession($session, $collection);

		return true;
	}

	/**
	 * Execute a behavior-translated write permission (Action::Update or Action::Delete)
	 * via Session::perform() without accepting caller-supplied write payloads.
	 *
	 * @param class-string $output
	 * @return array<string, mixed>|null
	 */
	public function perform(
		CollectionInterface $collection,
		UnitEnum $permission,
		Key|string|int $identity,
		mixed $user = null,
		string $output = PhpRepresentation::class,
	): ?array {
		$operation = $this->runtime->getBehaviors()->operationFor($collection, $permission)
			?? throw AccessDeniedException::forUser($user);
		if ($operation !== Action::Update && $operation !== Action::Delete) {
			throw new InvalidArgumentException("Permission '{$permission->name}' does not map to a write operation.");
		}

		$key = PrimaryKey::of($collection)->getValue($identity);
		$context = new OperationContext($collection, $operation, $user, $key, permission: $permission);
		$this->authorization->authorize($context);

		$scopedLookup = $this->scopedLookupRuntime([$collection], $context);
		$this->binder->resetLookupCache();
		$existing = $this->binder->findExistingRow($collection, $key, $scopedLookup)
			?? throw RestApiError::notFound();

		$requestRuntime = $this->runtime->forUser($user);
		if ($operation === Action::Update) {
			$requestRuntime = $requestRuntime->withValidator($this->validate, validateDraft: true);
		}

		$session = $requestRuntime->session();
		$session->perform($collection, $permission, $key);
		$session->getRecords()->get($key)?->mergeCleanValues($existing);

		$this->flushSession($session, $collection);

		if ($operation === Action::Delete) {
			return null;
		}

		return $this->reloadAuthorizedKey($collection, $key, $user, $output);
	}

	/**
	 * @param list<array{identity?: Key|string|int, input: array<string, mixed>, files?: array<string, mixed>}> $items
	 * @param class-string $output
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 * @return list<array<string, mixed>|null>
	 */
	private function write(
		Action $action,
		CollectionInterface $collection,
		array $items,
		mixed $user,
		string $output,
		string $inputRepresentation,
		?callable $checkPrecondition = null,
	): array {
		if ($items === []) {
			return [];
		}

		$primaryKey = PrimaryKey::of($collection);
		$prepared = [];
		foreach ($items as $item) {
			$identity = isset($item['identity']) ? $primaryKey->getValue($item['identity']) : null;
			$input = $item['input'];
			if (($item['files'] ?? []) !== []) {
				$input = (new MutationInputMerger())->mergeFiles($collection, $input, $item['files']);
			}
			if ($identity !== null) {
				$input = $primaryKey->withoutFields($input);
			}
			[$scalars, $relations] = MutationInput::splitNodeInput($collection, $input);

			try {
				$typedScalars = $this->binder->normalizeRootValues($collection, $scalars, $inputRepresentation);
			} catch (MappingException $exception) {
				throw RestApiError::validationFailed(['_root' => [$exception->getMessage()]]);
			}

			$itemContext = new OperationContext(
				$collection,
				$action,
				$user,
				$identity,
				data: $typedScalars + $relations,
			);
			$this->authorization->authorize($itemContext);

			$submittedDates = [];
			foreach ($scalars as $field => $rawValue) {
				if (is_string($rawValue) && ($typedScalars[$field] ?? null) instanceof DateTimeInterface) {
					$submittedDates[(string) $field] = ['raw' => $rawValue, 'php' => $typedScalars[$field]];
				}
			}

			$prepared[] = [
				'identity' => $identity,
				'context' => $itemContext,
				'authorized' => clone $itemContext,
				'submittedDates' => $submittedDates,
			];
		}

		$rootContext = count($prepared) === 1
			? $prepared[0]['context']
			: new OperationContext($collection, $action, $user);

		$this->binder->resetLookupCache();

		if ($action === Action::Update) {
			$rootScopedLookup = $this->scopedLookupRuntime([$collection], $rootContext);
			foreach ($prepared as $entry) {
				assert($entry['identity'] instanceof Key);
				$existing = $this->binder->findExistingRow($collection, $entry['identity'], $rootScopedLookup)
					?? throw RestApiError::notFound();
				if ($checkPrecondition !== null) {
					$checkPrecondition($collection, $entry['identity'], $existing);
				}
			}
		}

		$parsed = [];
		$touched = [$collection];
		foreach ($prepared as $entry) {
			$mutation = $this->parser->parse($collection, $entry['context']->data);
			$this->assertVisibleRelations($mutation->relations);
			$this->collectMutationCollections($mutation->relations, $touched);
			$parsed[] = $entry + ['mutation' => $mutation];
		}

		$scopedLookup = $this->scopedLookupRuntime($touched, $rootContext);

		/** @var array<string, BoundMutation> $boundByHash */
		$boundByHash = [];
		$validator = $this->validate->decorate(
			prepareValues: function (array $values, ?string $stateHash) use (&$boundByHash): array {
				$bound = $stateHash !== null ? ($boundByHash[$stateHash] ?? null) : null;

				return $bound === null ? $values : $this->restoreSubmittedDates($values, $bound->submittedValues);
			},
			mapException: function (ValidationFailedException $exception, ?string $stateHash) use (&$boundByHash): RestApiError {
				$bound = $stateHash !== null ? ($boundByHash[$stateHash] ?? null) : null;

				return $this->toValidationError($exception, $bound);
			},
		);

		$session = $this->runtime
			->forUser($user)
			->withValidator($validator, validateDraft: true)
			->session();

		$roots = [];
		foreach ($parsed as $entry) {
			$roots[] = $action === Action::Create
				? $this->binder->bindCreate(
					$session,
					$collection,
					$entry['mutation'],
					$scopedLookup,
					$entry['authorized'],
					$this->authorization,
					valuesArePhp: true,
					submittedValues: $entry['submittedDates'],
				)
				: $this->binder->bindUpdate(
					$session,
					$collection,
					$entry['mutation'],
					$entry['identity'],
					$scopedLookup,
					$entry['authorized'],
					$this->authorization,
					valuesArePhp: true,
					submittedValues: $entry['submittedDates'],
				);
		}

		foreach ($roots as $root) {
			$this->indexBoundNodes($root, $boundByHash);
		}

		$this->flushSession($session, $collection);

		$results = [];
		foreach ($roots as $bound) {
			$results[] = $this->reloadAuthorized($session, $bound, $user, $output);
		}

		return $results;
	}

	private function flushSession(Session $session, CollectionInterface $collection): FlushResult
	{
		try {
			return $session->flush();
		} catch (RestApiError|AccessDeniedException $exception) {
			throw $exception;
		} catch (UnexpectedAffectedRowsException) {
			throw RestApiError::notFound();
		} catch (ValidationFailedException $exception) {
			throw RestApiError::validationFailed($exception->getErrors());
		} catch (MappingException $exception) {
			throw RestApiError::validationFailed(['_root' => [$exception->getMessage()]]);
		} catch (Throwable $exception) {
			throw RestApiError::databaseConstraint($exception, $collection) ?? $exception;
		}
	}

	/**
	 * Build a lookup runtime that enforces planned policy and behavior scopes without
	 * triggering read middleware hooks or requiring Action::Get during write binding.
	 *
	 * @param list<CollectionInterface> $collections
	 */
	private function scopedLookupRuntime(array $collections, OperationContext $context): DataRuntime
	{
		$scopes = $this->planScopes($collections, $context);

		return $this->runtime
			->withoutAuthorization()
			->withoutBehaviors()
			->withScopeContext($scopes);
	}

	/**
	 * @param list<CollectionInterface> $collections
	 */
	private function planScopes(array $collections, OperationContext $context): ScopeContext
	{
		$planner = new QueryScopePlanner($this->runtime->getBehaviors(), $this->policies);

		return $planner->plan($this->runtime->getScopeContext(), $collections, $context->user, $context, includePolicies: true);
	}

	private function toValidationError(ValidationFailedException $exception, ?BoundMutation $bound): RestApiError
	{
		if ($bound === null || $bound->isRoot()) {
			return RestApiError::validationFailed($exception->getErrors());
		}

		$errors = [];
		foreach ($exception->getErrors() as $field => $messages) {
			$errors[$bound->path->append((string) $field)->toString()] = $messages;
		}

		return RestApiError::validationFailed($errors);
	}

	/**
	 * @param array<string, BoundMutation> $boundByHash
	 */
	private function indexBoundNodes(BoundMutation $bound, array &$boundByHash): void
	{
		$currentHash = $bound->rootRecord instanceof RecordState ? $bound->rootRecord->getStateHash() : null;
		if ($currentHash !== null) {
			$boundByHash[$currentHash] = $bound;
		}
		foreach ($bound->related as $child) {
			$this->indexBoundNodes($child, $boundByHash);
		}
	}

	/**
	 * @param list<RelationMutation> $relations
	 */
	private function assertVisibleRelations(array $relations): void
	{
		foreach ($relations as $relation) {
			if ($relation->relation()->getCollection()->isHidden()) {
				throw RestApiError::invalidField($relation->path()->toString());
			}

			foreach ($this->nestedRelationItems($relation) as $item) {
				$this->assertVisibleRelations($item->relations);
			}
		}
	}

	/**
	 * @param list<RelationMutation> $relations
	 * @param list<CollectionInterface> $collections
	 */
	private function collectMutationCollections(array $relations, array &$collections): void
	{
		foreach ($relations as $relationMutation) {
			$relation = $relationMutation->relation();
			$collections[] = $relation->getCollection();
			if ($relation instanceof MembershipCollectionsInterface) {
				foreach ($relation->getMembershipCollections() as $membership) {
					$collections[] = $membership;
				}
			}

			foreach ($this->nestedRelationItems($relationMutation) as $item) {
				$this->collectMutationCollections($item->relations, $collections);
			}
		}
	}

	/**
	 * @return list<Payload\RelatedItemInput>
	 */
	private function nestedRelationItems(RelationMutation $relation): array
	{
		return match (true) {
			$relation instanceof ToOneMutation => $relation->item === null ? [] : [$relation->item],
			$relation instanceof ToManyImplicitMutation => $relation->items,
			$relation instanceof ToManyExplicitMutation => [...$relation->create, ...$relation->update],
			default => [],
		};
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $submitted
	 * @return array<string, mixed>
	 */
	private function restoreSubmittedDates(array $values, array $submitted): array
	{
		foreach ($values as $field => $value) {
			$entry = $submitted[$field] ?? null;
			if ($value instanceof DateTimeInterface && is_array($entry) && $value == $entry['php']) {
				$values[$field] = $entry['raw'];
			}
		}

		return $values;
	}

	/**
	 * Reload the persisted root row through an authorized, scoped read.
	 * Returns null when the caller cannot read back the row (e.g. write-only policy).
	 *
	 * @param class-string $output
	 * @return array<string, mixed>|null
	 */
	private function reloadAuthorized(
		Session $session,
		BoundMutation $bound,
		mixed $user,
		string $output,
	): ?array {
		$key = $this->resolveKeyAfterFlush($session, $bound) ?? throw RestApiError::notFound();

		return $this->reloadAuthorizedKey($bound->collection, $key, $user, $output);
	}

	/**
	 * @param class-string $output
	 * @return array<string, mixed>|null
	 */
	private function reloadAuthorizedKey(
		CollectionInterface $collection,
		Key $key,
		mixed $user,
		string $output,
	): ?array {
		if (! $this->authorization->can(new OperationContext($collection, Action::Get, $user, $key))) {
			return null;
		}

		$row = $this->runtime->forUser($user)->query($collection)->fetchOne($key);
		if (! is_array($row)) {
			return null;
		}

		return map($row)
			->args($collection)
			->from(PhpRepresentation::class)
			->as($output)
			->to([]);
	}

	private function resolveKeyAfterFlush(Session $session, BoundMutation $bound): ?Key
	{
		if ($bound->rootRecord instanceof RecordState && $bound->rootRecord->hasKey()) {
			return $bound->rootRecord->getKey();
		}

		$repState = $session->getRepresentations()->get($bound->representation);
		if ($repState instanceof RepresentationState) {
			foreach ($repState->getRecordsForCollection($bound->collection) as $candidate) {
				if ($candidate->hasKey()) {
					return $candidate->getKey();
				}
			}
		}

		return $bound->identity;
	}
}
