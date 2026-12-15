<?php

declare(strict_types=1);

namespace ON\RestApi\Query;

use ON\Data\Definition\Collection\CollectionInterface;

/**
 * Authorized collections and readable scalar fields produced by DirectusQueryParser::authorize().
 */
final readonly class AuthorizedQueryPlan
{
	/**
	 * @param list<CollectionInterface> $collections
	 * @param array<string, list<string>> $readableScalarsByScope
	 * @param array<string, list<string>> $relationResponseNamesByScope
	 */
	public function __construct(
		public array $collections,
		private array $readableScalarsByScope,
		private array $relationResponseNamesByScope = [],
	) {
	}

	/**
	 * @return list<string>
	 */
	public function readableScalars(string $scope = ''): array
	{
		return $this->readableScalarsByScope[$scope] ?? [];
	}

	/**
	 * Strip any scalar keys that were selected only for internal relation hydration
	 * when a collection has zero readable scalar fields.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public function stripUnreadableKeys(array $row, string $scope = ''): array
	{
		if (! array_key_exists($scope, $this->readableScalarsByScope)) {
			return $row;
		}

		$allowedScalars = $this->readableScalarsByScope[$scope];
		$allowedRelations = $this->relationResponseNamesByScope[$scope] ?? [];
		$allowed = array_flip([...$allowedScalars, ...$allowedRelations]);
		$filtered = [];

		foreach ($row as $key => $value) {
			$name = (string) $key;
			if (! isset($allowed[$name])) {
				continue;
			}
			if (is_array($value) && in_array($name, $allowedRelations, true)) {
				$childScope = $scope === '' ? $name : $scope . '.' . $name;
				$filtered[$name] = array_is_list($value)
					? array_map(fn (mixed $item): mixed => is_array($item) ? $this->stripUnreadableKeys($item, $childScope) : $item, $value)
					: $this->stripUnreadableKeys($value, $childScope);

				continue;
			}
			$filtered[$name] = $value;
		}

		return $filtered;
	}
}
