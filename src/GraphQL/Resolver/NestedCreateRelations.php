<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\GraphQL\Error\GraphQLUserError;

/** Relation shapes supported for GraphQL nested creates through ON\Data Session persistence planners. */
final class NestedCreateRelations
{
	public static function supports(RelationInterface $relation): bool
	{
		if ($relation instanceof FirstOfManyRelation) {
			return false;
		}

		try {
			if ($relation->getPersistencePlanner() === null) {
				return false;
			}

			if ($relation->getCollection()->isHidden()) {
				return false;
			}

			// Validate primary and any junction key pairings without inspecting concrete relation storage classes.
			$relation->getKeyPairing();
			$relation->getForeignKeySpecs();

			return true;
		} catch (LogicException|InvalidArgumentException) {
			return false;
		}
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, RelationInterface>
	 */
	public static function resolve(CollectionInterface $collection, array $input): array
	{
		$relations = [];
		foreach (array_keys($input) as $name) {
			$relationName = (string) $name;
			$relation = $collection->getRelation($relationName);
			if ($relation === null || ! self::supports($relation)) {
				throw new GraphQLUserError('Nested create is not supported for this relation.', 'INVALID_INPUT', $relationName);
			}

			$relations[$relationName] = $relation;
		}

		return $relations;
	}
}
