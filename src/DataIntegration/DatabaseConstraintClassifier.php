<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Cycle\Database\Exception\StatementException;
use ON\Data\Definition\Collection\CollectionInterface;
use PDOException;
use Throwable;

/**
 * Classifies low-level SQL constraint exceptions into transport-neutral codes
 * while disclosing only visible collection field names.
 */
final class DatabaseConstraintClassifier
{
	public const DUPLICATE = 'DUPLICATE';
	public const REQUIRED_FIELD = 'REQUIRED_FIELD';
	public const FOREIGN_KEY_VIOLATION = 'FOREIGN_KEY_VIOLATION';

	/**
	 * @return array{code: string, field: ?string, message: string}|null
	 */
	public static function classify(Throwable $exception, CollectionInterface $collection): ?array
	{
		$hasCycleStatementException = class_exists(StatementException::class);

		for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
			$isPdo = $cause instanceof PDOException;
			$isCycle = $hasCycleStatementException && $cause instanceof StatementException;
			if (! $isPdo && ! $isCycle) {
				continue;
			}

			$message = $cause->getMessage();
			$sqlState = $isPdo ? (string) ($cause->errorInfo[0] ?? $cause->getCode()) : '';

			if ($sqlState === '23505' || preg_match('/unique constraint|duplicate (?:entry|key)/i', $message)) {
				$column = preg_match('/UNIQUE constraint failed:\s*(\w+)\.(\w+)$/i', $message, $matches)
					&& $matches[1] === $collection->getTable() ? $matches[2] : null;
				$field = self::visibleConstraintField($collection, $column);

				return [
					'code' => self::DUPLICATE,
					'field' => $field,
					'message' => $field === null
						? 'A record with these values already exists.'
						: "A record with this {$field} already exists.",
				];
			}

			if ($sqlState === '23502' || preg_match("/not null constraint|cannot be null|doesn't have a default value/i", $message)) {
				$column = null;
				if (preg_match('/NOT NULL constraint failed:\s*(\w+)\.(\w+)$/i', $message, $matches)) {
					$column = $matches[1] === $collection->getTable() ? $matches[2] : null;
				} elseif (preg_match("/(?:field|column)\s+['\"](\w+)/i", $message, $matches)) {
					$column = $matches[1];
				}
				$field = self::visibleConstraintField($collection, $column);

				return [
					'code' => self::REQUIRED_FIELD,
					'field' => $field,
					'message' => $field === null
						? 'A required field is missing.'
						: "The field {$field} is required.",
				];
			}

			if ($sqlState === '23503' || stripos($message, 'foreign key constraint') !== false) {
				return [
					'code' => self::FOREIGN_KEY_VIOLATION,
					'field' => null,
					'message' => 'Referenced record does not exist.',
				];
			}
		}

		return null;
	}

	private static function visibleConstraintField(CollectionInterface $collection, ?string $column): ?string
	{
		if ($column === null) {
			return null;
		}

		$field = $collection->getField($collection->getFieldNameByColumn($column));

		return $field !== null && ! $field->isHidden() ? $field->getName() : null;
	}
}
