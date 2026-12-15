<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Data\Definition\Collection\CollectionInterface;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Validation\CollectionValidator;

/** Check collection field rules after generated values and relation keys resolve, while rollback is possible. */
final readonly class ExecutedWriteValidator
{
	public function __construct(private CollectionValidator $validator)
	{
	}

	public function __invoke(FlushResult $result): void
	{
		foreach ($result->getExecutedWrites() as $write) {
			$this->validateWrite($write);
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
	private function normalizeValues(CollectionInterface $collection, array $values): array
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
