<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use DateTimeInterface;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Mapper\Exception\ConversionException;
use ON\DataIntegration\WriteInput;
use ON\GraphQL\Error\GraphQLUserError;

/**
 * Validates and normalizes GraphQL create/update mutation inputs into PHP-representation
 * arrays suitable for PolicyGate authorization and WriteGraph staging.
 */
final class GraphQLMutationInput
{
	/**
	 * Validate root scalar fields, reject unknown/hidden/PK fields and conflicting BelongsTo FKs,
	 * and coerce root wire scalars to PHP representation (preserving UploadedFileInterface values).
	 *
	 * @param array<string, mixed> $input
	 * @return array{
	 *     data: array<string, mixed>,
	 *     submittedDates: array<string, array{raw: string, php: DateTimeInterface}>
	 * }
	 */
	public function prepareRoot(
		CollectionInterface $collection,
		array $input,
		bool $allowPrimaryKey = false,
	): array {
		[$rawScalars, $nested] = $this->splitWriteInput($collection, $input, $allowPrimaryKey);
		if ($allowPrimaryKey) {
			$rawScalars = WriteInput::withoutPrimaryKey($collection, $rawScalars);
		}
		$this->assertNoConflictingBelongsToKeys($collection, $rawScalars, $nested);
		$coerced = $this->coerceScalars($collection, $rawScalars);

		return [
			'data' => $coerced['values'] + $nested,
			'submittedDates' => $coerced['submittedDates'],
		];
	}

	/**
	 * Validate and normalize nested create-only relation payloads after root PolicyGate
	 * and Behavior::handle() have run.
	 *
	 * @param array<string, mixed> $operationData
	 * @param array<string, array{raw: string, php: DateTimeInterface}> $rootSubmittedDates
	 * @return array{
	 *     data: array<string, mixed>,
	 *     submittedDates: array<string, array<string, array{raw: string, php: DateTimeInterface}>>
	 * }
	 */
	public function prepareNested(
		CollectionInterface $collection,
		array $operationData,
		array $rootSubmittedDates = [],
	): array {
		$scalars = [];
		$nested = [];
		foreach ($operationData as $key => $value) {
			$name = (string) $key;
			if ($collection->hasField($name)) {
				$scalars[$name] = $value;
			} elseif ($collection->hasRelation($name)) {
				$nested[$name] = $value;
			} else {
				throw new GraphQLUserError("Unknown field '{$name}'.", 'INVALID_INPUT', $name);
			}
		}

		$submittedDatesByPath = $rootSubmittedDates !== [] ? ['' => $rootSubmittedDates] : [];
		if ($nested === []) {
			return ['data' => $scalars, 'submittedDates' => $submittedDatesByPath];
		}

		try {
			$relations = NestedCreateRelations::resolve($collection, $nested);
		} catch (InvalidArgumentException $exception) {
			throw new GraphQLUserError($exception->getMessage(), 'INVALID_INPUT', previous: $exception);
		}

		$normalizedNested = [];
		foreach ($relations as $relationName => $relation) {
			$relationData = $nested[$relationName];
			$targetCollection = $relation->getCollection();
			$isMany = $relation->getCardinality()->isMany();

			if ($isMany && (! is_array($relationData) || ! array_is_list($relationData))) {
				throw new GraphQLUserError("Expected a list for relation '{$relationName}'.", 'INVALID_INPUT', $relationName);
			}
			if (! $isMany && ! is_array($relationData)) {
				throw new GraphQLUserError("Expected an object for relation '{$relationName}'.", 'INVALID_INPUT', $relationName);
			}

			$items = [];
			foreach ($isMany ? $relationData : [$relationData] as $index => $childInput) {
				if (! is_array($childInput)) {
					throw new GraphQLUserError("Expected an object for relation '{$relationName}'.", 'INVALID_INPUT', $relationName);
				}

				[$childScalars, $childNested] = $this->splitWriteInput($targetCollection, $childInput, allowPrimaryKey: false);
				if ($childNested !== []) {
					throw new GraphQLUserError('Multi-level nested input is not supported.', 'INVALID_INPUT', $relationName);
				}

				$coerced = $this->coerceScalars($targetCollection, $childScalars);
				$items[] = $coerced['values'];
				if ($coerced['submittedDates'] !== []) {
					$path = $isMany ? "{$relationName}.{$index}" : $relationName;
					$submittedDatesByPath[$path] = $coerced['submittedDates'];
				}
			}

			$normalizedNested[$relationName] = $isMany ? $items : $items[0];
		}

		return [
			'data' => $scalars + $normalizedNested,
			'submittedDates' => $submittedDatesByPath,
		];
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
	 * @return array{values: array<string, mixed>, submittedDates: array<string, array{raw: string, php: DateTimeInterface}>}
	 */
	private function coerceScalars(CollectionInterface $collection, array $scalars): array
	{
		try {
			return WriteInput::coerceScalars($collection, $scalars, allowDecimalFloats: true);
		} catch (ConversionException|InvalidArgumentException $exception) {
			throw GraphQLUserError::validationFailed(['_root' => [$exception->getMessage()]]);
		}
	}
}
