<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;

interface GraphQLResolverInterface
{
	/**
	 * Resolve a collection query (findAll) with filtering, sorting, pagination.
	 * Returns ['items' => [...], 'totalCount' => int].
	 */
	public function resolveCollection(CollectionInterface $collection, array $args = []): array;

	/**
	 * Resolve a single item by ID.
	 */
	public function resolveById(CollectionInterface $collection, string $id): ?object;

	/**
	 * Create a new item and return it.
	 */
	public function resolveCreate(CollectionInterface $collection, array $input): ?object;

	/**
	 * Update an item by ID and return it.
	 */
	public function resolveUpdate(CollectionInterface $collection, string $id, array $input): ?object;

	/**
	 * Delete an item by ID. Returns the deleted object, or null if not found.
	 */
	public function resolveDelete(CollectionInterface $collection, string $id): ?object;

	/**
	 * Create a new item with nested relations and return it.
	 * The $nestedInput contains relation data keyed by relation name.
	 */
	public function resolveNestedCreate(CollectionInterface $collection, array $input, array $nestedInput): ?object;

	/**
	 * Resolve a relation from a source object.
	 * May return a Deferred for batching.
	 */
	public function resolveRelation(mixed $source, RelationInterface $relation): mixed;

	/**
	 * Clear any internal caches. Called after each request.
	 */
	public function clearCache(): void;
}
