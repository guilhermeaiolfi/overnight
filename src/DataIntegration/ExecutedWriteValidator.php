<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\Operation\WriteValidatorInterface;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FieldGeneratorApplier;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\ValueRef;
use ON\Validation\CollectionValidator;
use ON\Validation\ValidationFailedException;
use Throwable;

/**
 * Validates collection field rules on transformed drafts (when early draft validation is enabled)
 * and on executed receipts inside beforeCommit after generated values and relation keys resolve.
 */
final readonly class ExecutedWriteValidator implements WriteValidatorInterface
{
	private FieldGeneratorApplier $fieldGenerators;

	public function __construct(private CollectionValidator $validator)
	{
		$this->fieldGenerators = new FieldGeneratorApplier();
	}

	public function __invoke(FlushResult $result): void
	{
		$this->validateFlushResult($result);
	}

	/**
	 * Create a per-request WriteValidatorInterface decorator that applies value preparation
	 * (such as restoring submitted date strings) and path-aware validation error mapping.
	 *
	 * @param (Closure(array<string, mixed>, ?string): array<string, mixed>)|null $prepareValues
	 * @param (Closure(ValidationFailedException, ?string): Throwable)|null $mapException
	 */
	public function decorate(
		?Closure $prepareValues = null,
		?Closure $mapException = null,
	): WriteValidatorInterface {
		if ($prepareValues === null && $mapException === null) {
			return $this;
		}

		$validator = $this;

		return new readonly class ($validator, $prepareValues, $mapException) implements WriteValidatorInterface {
			/**
			 * @param (Closure(array<string, mixed>, ?string): array<string, mixed>)|null $prepareValues
			 * @param (Closure(ValidationFailedException, ?string): Throwable)|null $mapException
			 */
			public function __construct(
				private ExecutedWriteValidator $validator,
				private ?Closure $prepareValues,
				private ?Closure $mapException,
			) {
			}

			public function validateDraft(FlushDraft $draft): void
			{
				$this->validator->validateDraft($draft, $this->prepareValues, $this->mapException);
			}

			public function validateFlushResult(FlushResult $result): void
			{
				$this->validator->validateFlushResult($result, $this->prepareValues, $this->mapException);
			}
		};
	}

	/**
	 * Validate available (non-ValueRef, non-pending-generated) fields in a flush draft
	 * before SQL executes so missing required fields report validation errors rather
	 * than low-level NOT NULL constraint failures.
	 *
	 * @param (Closure(array<string, mixed>, ?string): array<string, mixed>)|null $prepareValues
	 * @param (Closure(ValidationFailedException, ?string): Throwable)|null $mapException
	 */
	public function validateDraft(
		FlushDraft $draft,
		?Closure $prepareValues = null,
		?Closure $mapException = null,
	): void {
		foreach ($draft->getWrites() as $effect) {
			if ($effect->operation === RowEffectOperation::Delete) {
				continue;
			}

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

			$stateHash = $effect->record?->getStateHash();
			if ($prepareValues !== null) {
				$values = $prepareValues($values, $stateHash);
			}
			$values = $this->normalizeValues($effect->collection, $values);

			try {
				$this->validator->validateAvailable(
					$effect->collection,
					$values,
					$pendingFields,
					partial: $effect->operation === RowEffectOperation::Update,
				);
			} catch (ValidationFailedException $exception) {
				throw $mapException !== null ? $mapException($exception, $stateHash) : $exception;
			}
		}
	}

	/**
	 * Validate all applied non-delete writes in a FlushResult inside beforeCommit.
	 *
	 * @param (Closure(array<string, mixed>, ?string): array<string, mixed>)|null $prepareValues
	 * @param (Closure(ValidationFailedException, ?string): Throwable)|null $mapException
	 */
	public function validateFlushResult(
		FlushResult $result,
		?Closure $prepareValues = null,
		?Closure $mapException = null,
	): void {
		foreach ($result->getExecutedWrites() as $write) {
			if ($write->operation === RowEffectOperation::Delete || ! $write->wasApplied()) {
				continue;
			}

			$stateHash = $write->record?->getStateHash();
			$values = $prepareValues !== null
				? $prepareValues($write->values, $stateHash)
				: null;

			try {
				$this->validateWrite($write, $values);
			} catch (ValidationFailedException $exception) {
				throw $mapException !== null ? $mapException($exception, $stateHash) : $exception;
			}
		}
	}

	/**
	 * @param array<string, mixed>|null $values
	 */
	public function validateWrite(ExecutedWrite $write, ?array $values = null): void
	{
		if ($write->operation === RowEffectOperation::Delete || ! $write->wasApplied()) {
			return;
		}
		$this->validator->validate(
			$write->collection,
			$this->normalizeValues($write->collection, $values ?? $write->values),
			partial: $write->operation === RowEffectOperation::Update,
		);
	}

	/**
	 * Convert PHP object values (such as DateTimeImmutable) to wire scalars so string rules can validate them.
	 *
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public function normalizeValues(CollectionInterface $collection, array $values): array
	{
		$objects = [];
		foreach ($values as $field => $value) {
			if (is_object($value) && $collection->hasField((string) $field)) {
				$objects[(string) $field] = $value;
			}
		}
		if ($objects === []) {
			return $values;
		}

		$wire = map($objects)
			->args($collection)
			->from(PhpRepresentation::class)
			->as(WireRepresentation::class)
			->to([]);

		return array_replace($values, $wire);
	}
}
