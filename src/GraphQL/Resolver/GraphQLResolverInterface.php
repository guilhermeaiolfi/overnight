<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use GraphQL\Type\Definition\ResolveInfo;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use UnitEnum;

interface GraphQLResolverInterface
{
	/**
	 * Resolve a collection query (findAll) with filtering, sorting, pagination.
	 * Returns ['items' => [...], 'totalCount' => int].
	 *
	 * @param array<string, mixed> $args
	 * @return array{items: list<object>, totalCount: int}
	 */
	public function resolveCollection(
		CollectionInterface $collection,
		array $args = [],
		mixed $context = null,
		?ResolveInfo $info = null,
	): array;

	/**
	 * Resolve a single item by ID.
	 */
	public function resolveById(
		CollectionInterface $collection,
		string $id,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object;

	/**
	 * Create a new item (optionally with nested relation creates) and return it.
	 *
	 * @param array<string, mixed> $input
	 */
	public function resolveCreate(
		CollectionInterface $collection,
		array $input,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object;

	/**
	 * Update an item by ID (optionally with nested relation creates) and return it.
	 *
	 * @param array<string, mixed> $input
	 */
	public function resolveUpdate(
		CollectionInterface $collection,
		string $id,
		array $input,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object;

	/**
	 * Delete an item by ID. Returns the pre-delete authorized object, or null if not found or unreadable.
	 */
	public function resolveDelete(
		CollectionInterface $collection,
		string $id,
		mixed $context = null,
		?ResolveInfo $info = null,
	): ?object;

	/**
	 * Execute a behavior-translated permission operation (list, get, update, or delete).
	 * Write permissions never accept caller-supplied payloads.
	 *
	 * @param array<string, mixed> $args
	 */
	public function resolvePerform(
		CollectionInterface $collection,
		UnitEnum $permission,
		array $args = [],
		mixed $context = null,
		?ResolveInfo $info = null,
	): mixed;

	/**
	 * Resolve a relation from a source object.
	 * May return a Deferred for batching.
	 */
	public function resolveRelation(
		mixed $source,
		RelationInterface $relation,
		mixed $context = null,
		?ResolveInfo $info = null,
	): mixed;

	/**
	 * Clear any internal caches. Called after each request.
	 */
	public function clearCache(): void;
}
