<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use function ON\Data\Mapper\map;
use ON\Data\Mapper\MapBuilder;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\MappingRuntime;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Resolution\BranchNodeResolution;
use ON\Data\Mapper\Resolver\NodeResolverInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;

/** @internal Resolves selected relations by their response names during result mapping. */
final class QueryResultMapper implements NodeResolverInterface
{
	public static function forQuery(array $result, SelectQuery $query, string $output): MapBuilder
	{
		$mapper = map($result)->from(PhpRepresentation::class)->as($output);
		if ($query->hasSelectedRelations()) {
			return $mapper->args($query->getCollection(), $query)->resolver(self::class);
		}

		return $mapper->args($query->getCollection());
	}

	public function resolve(MappingNode $node, MappingRuntime $runtime): ?BranchNodeResolution
	{
		$source = $node->getArguments()[1] ?? null;
		$name = $node->getName();
		if (
			(! $source instanceof SelectQuery && ! $source instanceof RelationRef)
			|| ! is_string($name)
			|| ! is_array($node->getValue())
		) {
			return null;
		}

		foreach ($source->getRelationRefs() as $relation) {
			if ($relation->getName() === $name && $relation->isVisible() && $relation->hasSelectedSubtree()) {
				return BranchNodeResolution::named(
					name: $name,
					target: [],
					arguments: [$relation->getCollection(), $relation],
					collection: $relation->getDefinition()->getCardinality()->isMany(),
				);
			}
		}

		return null;
	}
}
