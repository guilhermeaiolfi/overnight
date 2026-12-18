<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL\Support;

use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\RelationCardinality;

/**
 * Custom keyless many-relation for GraphQL resolver-only test cases.
 */
final class KeylessCustomManyRelation extends AbstractRelation
{
	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}
}
