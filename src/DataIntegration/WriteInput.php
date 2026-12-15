<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use DateTimeInterface;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Mapper\Exception\ConversionException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

/**
 * Shared wire-to-PHP scalar input coercion, submitted date preservation,
 * and primary-key helpers for API write transports.
 */
final class WriteInput
{
	/**
	 * Coerce wire scalar values to PHP representation while preserving UploadedFileInterface
	 * values untouched and tracking original submitted date strings for format-sensitive rules.
	 *
	 * @param array<string, mixed> $scalars
	 * @return array{values: array<string, mixed>, submittedDates: array<string, array{raw: string, php: DateTimeInterface}>}
	 */
	public static function coerceScalars(
		CollectionInterface $collection,
		array $scalars,
		bool $allowDecimalFloats = false,
	): array {
		$convertible = [];
		foreach ($scalars as $field => $value) {
			if ($value instanceof UploadedFileInterface) {
				continue;
			}
			if (
				$allowDecimalFloats
				&& is_float($value)
				&& $collection->hasField((string) $field)
				&& $collection->getField((string) $field)->getType() === 'decimal'
			) {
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
				$mapped = map($convertible)
					->args($collection)
					->from(PhpRepresentation::class)
					->as(PhpRepresentation::class)
					->to([]);
			}
			$typed = array_replace($typed, $mapped);
		}

		$submittedDates = [];
		foreach ($scalars as $field => $rawValue) {
			if (is_string($rawValue) && ($typed[$field] ?? null) instanceof DateTimeInterface) {
				$submittedDates[(string) $field] = ['raw' => $rawValue, 'php' => $typed[$field]];
			}
		}

		return ['values' => $typed, 'submittedDates' => $submittedDates];
	}

	/**
	 * Restore original submitted date strings for unchanged DateTimeInterface values so
	 * format-sensitive rules (e.g. `date:Y-m-d`) validate the exact submitted string.
	 *
	 * @param array<string, mixed> $values
	 * @param array<string, array{raw: string, php: DateTimeInterface}> $submittedDates
	 * @return array<string, mixed>
	 */
	public static function restoreSubmittedDates(array $values, array $submittedDates): array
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

	/**
	 * Parse a single or URL-safe base64 JSON composite string ID into a typed Key.
	 */
	public static function parseKey(CollectionInterface $collection, string $id): Key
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
		if ($decoded === false) {
			throw new InvalidArgumentException('Invalid composite primary key encoding.');
		}
		$data = json_decode($decoded, true);
		if (! is_array($data)) {
			throw new InvalidArgumentException('Invalid composite primary key payload.');
		}

		try {
			$typed = map($data)
				->args($collection)
				->from(WireRepresentation::class)
				->as(PhpRepresentation::class)
				->to([]);

			return $collection->getKey($typed);
		} catch (Throwable $exception) {
			throw new InvalidArgumentException('Invalid primary key.', 0, $exception);
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public static function withoutPrimaryKey(CollectionInterface $collection, array $values): array
	{
		foreach ($collection->getPrimaryKey() as $pkField) {
			unset($values[$pkField]);
		}

		return $values;
	}
}
