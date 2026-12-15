<?php

declare(strict_types=1);

namespace ON\RestApi\Mutation;

use DateTimeInterface;
use InvalidArgumentException;
use LogicException;
use ON\Auth\Action;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Key;
use ON\Data\Mapper\Exception\ConversionException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\ORM\Persistence\FieldGeneratorApplier;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Session;
use ON\Data\Query\Scope\ScopeSet;
use ON\DataIntegration\BehaviorResolver;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DataIntegration\FlushHooks;
use ON\DataIntegration\OperationContext;
use ON\DataIntegration\QueryScopePlanner;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\Mutation\Payload\DirectusPayloadParser;
use ON\RestApi\Mutation\Payload\RelationMutation;
use ON\RestApi\Mutation\Payload\ToManyExplicitMutation;
use ON\RestApi\Mutation\Payload\ToManyImplicitMutation;
use ON\RestApi\Mutation\Payload\ToOneMutation;
use ON\RestApi\Payload\MutationInputMerger;
use ON\RestApi\Support\MutationInput;
use ON\RestApi\Support\PrimaryKey;
use ON\Validation\CollectionValidator;
use ON\Validation\ValidationFailedException;
use Throwable;
use UnitEnum;

/**
 * Directus payload → PolicyGate → Behavior::handle → DirectusMutationBinder → FlushHooks
 * → Session::flush(beforeCommit: ExecutedWriteValidator) → Behavior::afterCommit → authorized reload.
 *
 * Batch operations share one Session and one flush (one transaction when the
 * command executor is transactional).
 */
final class MutationCoordinator
{
	private readonly MutationSchemaFactory $schemas;
	private readonly FieldGeneratorApplier $fieldGenerators;

	public function __construct(
		private readonly SessionFactory $sessions,
		private readonly DirectusMutationBinder $binder,
		private readonly DirectusPayloadParser $parser,
		private readonly DataRuntime $runtime,
		private readonly PolicyGate $authorization,
		private readonly PolicyResolver $policies,
		private readonly BehaviorResolver $behaviors,
		private readonly QueryScopePlanner $scopes,
		private readonly ExecutedWriteValidator $validate,
		private readonly CollectionValidator $validator,
	) {
		$this->schemas = new MutationSchemaFactory($runtime);
		$this->fieldGenerators = new FieldGeneratorApplier();
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $files
	 * @param class-string $output
	 * @param (callable(array<string, mixed>): array<string, mixed>)|null $prepare
	 * @return array<string, mixed>|null
	 */
	public function create(
		CollectionInterface $collection,
		array $input,
		array $files = [],
		mixed $user = null,
		string $output = PhpRepresentation::class,
		?callable $prepare = null,
		string $inputRepresentation = PhpRepresentation::class,
	): ?array {
		return $this->write(
			Action::Create,
			$collection,
			[['input' => $input, 'files' => $files]],
			$user,
			$output,
			$prepare,
			$inputRepresentation,
		)[0] ?? null;
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $files
	 * @param class-string $output
	 * @param (callable(array<string, mixed>): array<string, mixed>)|null $prepare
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
		?callable $prepare = null,
		string $inputRepresentation = PhpRepresentation::class,
		?callable $checkPrecondition = null,
	): ?array {
		return $this->write(
			Action::Update,
			$collection,
			[['identity' => $identity, 'input' => $input, 'files' => $files]],
			$user,
			$output,
			$prepare,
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
	 * @param (callable(array<string, mixed>): array<string, mixed>)|null $prepare
	 * @return list<array<string, mixed>|null>
	 */
	public function batchCreate(
		CollectionInterface $collection,
		array $inputs,
		mixed $user = null,
		string $output = PhpRepresentation::class,
		?callable $prepare = null,
		string $inputRepresentation = PhpRepresentation::class,
	): array {
		$items = array_map(static fn (array $input): array => ['input' => $input], $inputs);

		return $this->write(Action::Create, $collection, $items, $user, $output, $prepare, $inputRepresentation);
	}

	/**
	 * @param list<array{identity: Key|string|int, input: array<string, mixed>}> $items
	 * @param class-string $output
	 * @param (callable(array<string, mixed>): array<string, mixed>)|null $prepare
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 * @return list<array<string, mixed>|null>
	 */
	public function batchUpdate(
		CollectionInterface $collection,
		array $items,
		mixed $user = null,
		string $output = PhpRepresentation::class,
		?callable $prepare = null,
		string $inputRepresentation = PhpRepresentation::class,
		?callable $checkPrecondition = null,
	): array {
		return $this->write(Action::Update, $collection, $items, $user, $output, $prepare, $inputRepresentation, $checkPrecondition);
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

		$this->run($rootContext, function () use ($collection, $keys, $rootContext, $checkPrecondition): void {
			$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $rootContext->user, $rootContext);
			$scopedRuntime = $this->runtime->withScopes($scopes);

			$session = $this->sessions->create();
			$this->binder->resetLookupCache();
			$roots = [];
			foreach ($keys as $key) {
				$roots[] = $this->binder->bindDelete($session, $collection, $key, $scopedRuntime, $checkPrecondition);
			}

			$this->flush($session, $roots, $rootContext, $scopes);
		});

		return true;
	}

	/**
	 * Execute a behavior-translated write permission (Action::Update or Action::Delete)
	 * without accepting caller-supplied write payloads.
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
		$operation = $this->behaviors->operationFor($collection, $permission) ?? throw new AccessDeniedException($user);
		if ($operation !== Action::Update && $operation !== Action::Delete) {
			throw new InvalidArgumentException("Permission '{$permission->name}' does not map to a write operation.");
		}

		$key = PrimaryKey::of($collection)->getValue($identity);
		$context = new OperationContext($collection, $operation, $user, $key, permission: $permission);
		$this->authorization->authorize($context);
		$authorized = clone $context;

		return $this->run($context, function () use ($collection, $operation, $permission, $key, $context, $authorized, $output): ?array {
			$touched = [$collection];
			$mutation = null;
			if ($operation === Action::Update) {
				if ($context->data === []) {
					throw new LogicException("Behavior permission '{$permission->name}' must supply write data.");
				}
				$mutation = $this->parser->parse($collection, $context->data);
				$this->assertVisibleRelations($mutation->relations);
				$this->collectMutationCollections($mutation->relations, $touched);
			}

			$scopes = $this->scopes->plan($this->runtime->getScopes(), $touched, $context->user, $context);
			$scopedRuntime = $this->runtime->withScopes($scopes);

			$session = $this->sessions->create();
			$this->binder->resetLookupCache();
			if ($operation === Action::Delete) {
				$bound = $this->binder->bindDelete($session, $collection, $key, $scopedRuntime);
			} else {
				$bound = $this->binder->bindUpdate(
					$session,
					$collection,
					$mutation,
					$key,
					$scopedRuntime,
					$authorized,
					$this->authorization,
					valuesArePhp: true,
				);
			}

			$this->flush($session, [$bound], $context, $scopes);

			if ($operation === Action::Delete) {
				return null;
			}

			// Reload through a fresh normal Action::Get scope (e.g., restored row is now live).
			return $this->reloadAuthorized($session, $bound, $context->user, $output);
		});
	}

	/**
	 * @param list<array{identity?: Key|string|int, input: array<string, mixed>, files?: array<string, mixed>}> $items
	 * @param class-string $output
	 * @param (callable(array<string, mixed>): array<string, mixed>)|null $prepare
	 * @param (callable(CollectionInterface, Key, array<string, mixed>): void)|null $checkPrecondition
	 * @return list<array<string, mixed>|null>
	 */
	private function write(
		Action $action,
		CollectionInterface $collection,
		array $items,
		mixed $user,
		string $output,
		?callable $prepare,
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
			} catch (ConversionException $exception) {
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

		$single = count($prepared) === 1;
		$rootContext = $single
			? $prepared[0]['context']
			: new OperationContext($collection, $action, $user);
		$contexts = array_map(static fn (array $entry): OperationContext => $entry['context'], $prepared);

		return $this->runAll($contexts, function () use (
			$action,
			$collection,
			$prepared,
			$rootContext,
			$output,
			$prepare,
			$checkPrecondition,
		): array {
			$this->binder->resetLookupCache();

			if ($action === Action::Update) {
				$rootScopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $rootContext->user, $rootContext);
				$rootScopedRuntime = $this->runtime->withScopes($rootScopes);
				foreach ($prepared as $entry) {
					assert($entry['identity'] instanceof Key);
					$existing = $this->binder->findExistingRow($collection, $entry['identity'], $rootScopedRuntime)
						?? throw RestApiError::notFound();
					if ($checkPrecondition !== null) {
						$checkPrecondition($collection, $entry['identity'], $existing);
					}
				}
			}

			$parsed = [];
			$touched = [$collection];
			foreach ($prepared as $entry) {
				$data = $entry['context']->data;
				if ($prepare !== null) {
					$data = $prepare($data);
				}
				$mutation = $this->parser->parse($collection, $data);
				$this->assertVisibleRelations($mutation->relations);
				$this->collectMutationCollections($mutation->relations, $touched);
				$parsed[] = $entry + ['mutation' => $mutation];
			}

			$scopes = $this->scopes->plan($this->runtime->getScopes(), $touched, $rootContext->user, $rootContext);
			$scopedRuntime = $this->runtime->withScopes($scopes);

			$session = $this->sessions->create();
			$roots = [];
			foreach ($parsed as $entry) {
				$roots[] = $action === Action::Create
					? $this->binder->bindCreate(
						$session,
						$collection,
						$entry['mutation'],
						$scopedRuntime,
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
						$scopedRuntime,
						$entry['authorized'],
						$this->authorization,
						valuesArePhp: true,
						submittedValues: $entry['submittedDates'],
					);
			}

			$this->flush($session, $roots, $rootContext, $scopes);

			$results = [];
			foreach ($roots as $bound) {
				$results[] = $this->reloadAuthorized($session, $bound, $rootContext->user, $output);
			}

			return $results;
		});
	}

	/**
	 * @template T
	 * @param list<OperationContext> $contexts
	 * @param callable(): T $next
	 * @return T
	 */
	private function runAll(array $contexts, callable $next): mixed
	{
		$runner = static fn (): mixed => $next();
		foreach (array_reverse($contexts) as $context) {
			$runner = fn (): mixed => $this->run($context, $runner);
		}

		return $runner();
	}

	/**
	 * @template T
	 * @param callable(): T $next
	 * @return T
	 */
	private function run(OperationContext $context, callable $next): mixed
	{
		$runner = static fn (): mixed => $next();
		foreach (array_reverse($this->behaviors->forCollection($context->collection)) as [$handler, $options]) {
			$runner = static fn (): mixed => $handler->handle($context, $runner, $options);
		}

		return $runner();
	}

	/**
	 * @param list<BoundMutation> $roots
	 */
	private function flush(
		Session $session,
		array $roots,
		OperationContext $rootContext,
		ScopeSet $scopes,
	): FlushResult {
		$boundByHash = [];
		$recordParents = [];
		foreach ($roots as $root) {
			$this->indexBoundNodes($root, $boundByHash, $recordParents);
		}
		$rootContext->recordParents = $recordParents;

		$flushHooks = new FlushHooks($this->behaviors, $rootContext, $scopes);
		$transformer = $this->createValidatingTransformer($flushHooks, $boundByHash);

		try {
			$result = $session->flush(
				transformer: $transformer,
				beforeCommit: function (FlushResult $flushResult) use ($boundByHash): void {
					foreach ($flushResult->getExecutedWrites() as $write) {
						if ($write->operation === RowEffectOperation::Delete || ! $write->wasApplied()) {
							continue;
						}
						$bound = $write->record !== null ? ($boundByHash[$write->record->getStateHash()] ?? null) : null;
						$values = $this->restoreSubmittedValues($write->values, $bound);

						try {
							$this->validate->validateWrite($write, $values);
						} catch (ValidationFailedException $exception) {
							throw $this->toValidationError($exception, $bound);
						}
					}
				},
			);
		} catch (RestApiError|AccessDeniedException $exception) {
			throw $exception;
		} catch (ValidationFailedException $exception) {
			throw RestApiError::validationFailed($exception->getErrors());
		} catch (Throwable $exception) {
			throw RestApiError::databaseConstraint($exception, $rootContext->collection) ?? $exception;
		}

		$flushHooks->afterCommit($result);

		return $result;
	}

	/**
	 * Run FlushHooks::transform() and then validate available (non-ValueRef) fields
	 * so missing NOT NULL fields report VALIDATION_ERROR before SQL execution,
	 * while still seeing all behavior-populated values.
	 *
	 * @param array<string, BoundMutation> $boundByHash
	 */
	private function createValidatingTransformer(
		FlushHooks $flushHooks,
		array $boundByHash,
	): FlushPlanTransformerInterface {
		$validator = $this->validator;
		$fieldGenerators = $this->fieldGenerators;
		$restoreSubmitted = $this->restoreSubmittedValues(...);
		$toWire = $this->validate->normalizeValues(...);
		$toError = $this->toValidationError(...);

		return new readonly class ($flushHooks, $boundByHash, $validator, $fieldGenerators, $restoreSubmitted, $toWire, $toError) implements FlushPlanTransformerInterface {
			/**
			 * @param array<string, BoundMutation> $boundByHash
			 * @param callable(array<string, mixed>, ?BoundMutation): array<string, mixed> $restoreSubmitted
			 * @param callable(CollectionInterface, array<string, mixed>): array<string, mixed> $toWire
			 * @param callable(ValidationFailedException, ?BoundMutation): RestApiError $toError
			 */
			public function __construct(
				private FlushHooks $flushHooks,
				private array $boundByHash,
				private CollectionValidator $validator,
				private FieldGeneratorApplier $fieldGenerators,
				private mixed $restoreSubmitted,
				private mixed $toWire,
				private mixed $toError,
			) {
			}

			public function transform(FlushDraft $draft): void
			{
				$this->flushHooks->transform($draft);

				foreach ($draft->getWrites() as $effect) {
					if ($effect->operation === RowEffectOperation::Delete) {
						continue;
					}

					$bound = $effect->record !== null ? ($this->boundByHash[$effect->record->getStateHash()] ?? null) : null;
					$values = $effect->values;
					$pendingFields = [];

					foreach ($values as $field => $value) {
						if ($value instanceof ValueRef) {
							$pendingFields[] = (string) $field;
							unset($values[$field]);
						}
					}

					$when = $effect->operation === RowEffectOperation::Insert ? When::INSERT : When::UPDATE;
					$pendingFields = array_values(array_unique([
						...$pendingFields,
						...$this->fieldGenerators->pendingFieldNames($effect->collection, $values, $when),
					]));

					$values = ($this->restoreSubmitted)($values, $bound);
					$values = ($this->toWire)($effect->collection, $values);

					try {
						$this->validator->validateAvailable(
							$effect->collection,
							$values,
							$pendingFields,
							partial: $effect->operation === RowEffectOperation::Update,
						);
					} catch (ValidationFailedException $exception) {
						throw ($this->toError)($exception, $bound);
					}
				}
			}
		};
	}

	/**
	 * Restore original submitted wire date strings for unchanged DateTimeInterface values
	 * so format-sensitive rules (e.g. `date:Y-m-d`) validate the exact submitted string,
	 * while keeping canonical coerced/behavior values authoritative for all other fields.
	 *
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private function restoreSubmittedValues(array $values, ?BoundMutation $bound): array
	{
		if ($bound === null || $bound->submittedValues === []) {
			return $values;
		}

		foreach ($values as $field => $value) {
			$name = (string) $field;
			$submitted = $bound->submittedValues[$name] ?? null;
			if (
				$value instanceof DateTimeInterface
				&& is_array($submitted)
				&& isset($submitted['raw'], $submitted['php'])
				&& is_string($submitted['raw'])
				&& $submitted['php'] instanceof DateTimeInterface
				&& $value == $submitted['php']
			) {
				$values[$name] = $submitted['raw'];
			}
		}

		return $values;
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
	 * @param array<string, string> $recordParents
	 */
	private function indexBoundNodes(
		BoundMutation $bound,
		array &$boundByHash,
		array &$recordParents,
		?string $parentHash = null,
	): void {
		$currentHash = $bound->rootRecord instanceof RecordState ? $bound->rootRecord->getStateHash() : null;
		if ($currentHash !== null) {
			$boundByHash[$currentHash] = $bound;
			if ($parentHash !== null && $parentHash !== $currentHash) {
				$recordParents[$currentHash] ??= $parentHash;
			}
		}
		foreach ($bound->related as $child) {
			$this->indexBoundNodes($child, $boundByHash, $recordParents, $currentHash ?? $parentHash);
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
		$key = $this->resolveKeyAfterFlush($session, $bound);
		$getContext = new OperationContext($bound->collection, Action::Get, $user, $key);
		if (! $this->authorization->can($getContext)) {
			return null;
		}

		$readableScalars = array_values(array_intersect(
			$bound->collection->getVisibleFields(),
			$this->policies->readableFields($getContext),
		));
		$readScopes = $this->scopes->plan($this->runtime->getScopes(), [$bound->collection], $user, $getContext);
		$row = $this->schemas->findByIdentity(
			$bound->collection,
			$key,
			$this->runtime->withScopes($readScopes),
			$readableScalars,
		);
		if ($row === null) {
			return null;
		}

		return map($row)
			->args($bound->collection)
			->from(PhpRepresentation::class)
			->as($output)
			->to([]);
	}

	private function resolveKeyAfterFlush(Session $session, BoundMutation $bound): Key
	{
		if ($bound->rootRecord instanceof RecordState && $bound->rootRecord->hasKey()) {
			return $bound->rootRecord->getKey();
		}

		$representationState = $session->getRepresentations()->get($bound->representation);
		if ($representationState instanceof RepresentationState) {
			foreach ($representationState->getRecordsForCollection($bound->collection) as $record) {
				if ($record->hasKey()) {
					return $record->getKey();
				}
			}
		}

		if ($bound->identity instanceof Key) {
			return $bound->identity;
		}

		throw RestApiError::notFound();
	}
}
