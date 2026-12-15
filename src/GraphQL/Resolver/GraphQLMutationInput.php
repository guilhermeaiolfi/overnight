<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Key;
use ON\Data\Mapper\Exception\ConversionException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\GraphQL\Error\GraphQLUserError;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

/**
 * Validates and normalizes GraphQL mutation inputs and primary-key IDs into PHP representation
 * suitable for PolicyGate authorization and WriteGraph staging.
 */
final class GraphQLMutationInput
{
	/**
	 * Validate root scalar fields, reject unknown/hidden/PK fields and conflicting BelongsTo FKs,
	 * and coerce root wire scalars to PHP representation (preserving UploadedFileInterface values).
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function prepareRoot(
		CollectionInterface $collection,
		array $input,
		bool $allowPrimaryKey = false,
	): array {
		[$rawScalars, $nested] = $this->splitWriteInput($collection, $input, $allowPrimaryKey);
		if ($allowPrimaryKey) {
			foreach ($collection->getPrimaryKey() as $pkField) {
				unset($rawScalars[$pkField]);
			}
		}
		$this->assertNoConflictingBelongsToKeys($collection, $rawScalars, $nested);

		return $this->coerceScalars($collection, $rawScalars) + $nested;
	}

	/**
	 * Validate and normalize nested create-only relation payloads after root PolicyGate
	 * and Behavior::handle() have run.
	 *
	 * @param array<string, mixed> $operationData
	 * @return array<string, mixed>
	 */
	public function prepareNested(CollectionInterface $collection, array $operationData): array
	{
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

		if ($nested === []) {
			return $scalars;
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
			foreach ($isMany ? $relationData : [$relationData] as $childInput) {
				if (! is_array($childInput)) {
					throw new GraphQLUserError("Expected an object for relation '{$relationName}'.", 'INVALID_INPUT', $relationName);
				}

				[$childScalars, $childNested] = $this->splitWriteInput($targetCollection, $childInput, allowPrimaryKey: false);
				if ($childNested !== []) {
					throw new GraphQLUserError('Multi-level nested input is not supported.', 'INVALID_INPUT', $relationName);
				}

				$items[] = $this->coerceScalars($targetCollection, $childScalars);
			}

			$normalizedNested[$relationName] = $isMany ? $items : $items[0];
		}

		return $scalars + $normalizedNested;
	}

	/**
	 * Parse a single or URL-safe base64 JSON composite GraphQL ID into a typed Key.
	 */
	public function parseKey(CollectionInterface $collection, string $id): Key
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
				// Keep raw value when conversion fails; Key/query handles validation.
			}

			return $collection->getKey([$pkField => $value]);
		}

		$decoded = base64_decode(strtr($id, '-_', '+/') . str_repeat('=', (4 - strlen($id) % 4) % 4), true);
		$data = $decoded === false ? null : json_decode($decoded, true);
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
	 * @return array<string, mixed>
	 */
	private function coerceScalars(CollectionInterface $collection, array $scalars): array
	{
		$convertible = [];
		foreach ($scalars as $field => $value) {
			if ($value instanceof UploadedFileInterface) {
				continue;
			}
			if (
				is_float($value)
				&& $collection->hasField((string) $field)
				&& $collection->getField((string) $field)->getType() === 'decimal'
			) {
				$value = (string) $value;
			}
			$convertible[$field] = $value;
		}

		if ($convertible === []) {
			return $scalars;
		}

		try {
			try {
				$mapped = map($convertible)
					->args($collection)
					->from(WireRepresentation::class)
					->as(PhpRepresentation::class)
					->to([]);
			} catch (ConversionException|InvalidArgumentException) {
				$mapped = map($convertible)
					->args($collection)
					->from(PhpRepresentation::class)
					->as(PhpRepresentation::class)
					->to([]);
			}
		} catch (ConversionException|InvalidArgumentException $exception) {
			throw GraphQLUserError::validationFailed(['_root' => [$exception->getMessage()]]);
		}

		return array_replace($scalars, $mapped);
	}
}
