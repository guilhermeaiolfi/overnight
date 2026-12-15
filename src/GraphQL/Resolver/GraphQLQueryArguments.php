<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use ON\Auth\Exception\AccessDeniedException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\Exception\ConversionException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\GraphQL\Error\GraphQLUserError;

/**
 * Validates and applies GraphQL list query arguments (filters, sort, pagination) onto a SelectQuery.
 */
final readonly class GraphQLQueryArguments
{
	public function __construct(
		private int $defaultLimit = 100,
		private int $maxLimit = 1000,
	) {
	}

	/**
	 * @param array<string, mixed> $args
	 * @param list<string> $readable
	 */
	public function assertReadable(
		CollectionInterface $collection,
		array $args,
		array $readable,
		mixed $user,
	): void {
		foreach ($collection->getFields() as $name => $field) {
			if ($field->isPrimaryKey() || $field->isHidden() || ! $field->isFilterable()) {
				continue;
			}
			if (array_key_exists($name, $args) && ! in_array($name, $readable, true)) {
				throw GraphQLUserError::fromAccessDenied(new AccessDeniedException($user));
			}
		}

		$sort = $args['sort'] ?? null;
		if (is_string($sort) && $sort !== '' && $collection->hasField($sort)) {
			$field = $collection->getField($sort);
			if ($field->isHidden() || ! in_array($sort, $readable, true)) {
				throw GraphQLUserError::fromAccessDenied(new AccessDeniedException($user));
			}
		}
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function applyFilters(SelectQuery $query, CollectionInterface $collection, array $args): void
	{
		foreach ($collection->getFields() as $name => $field) {
			if ($field->isPrimaryKey() || $field->isHidden() || ! $field->isFilterable()) {
				continue;
			}
			if (! array_key_exists($name, $args)) {
				continue;
			}

			$value = $args[$name];
			if (is_string($value) && str_contains($value, '%')) {
				$query->where(x()->like($query->field($name), $value));

				continue;
			}

			if ($value !== null) {
				try {
					$converted = map([$name => $value])
						->args($collection)
						->from(WireRepresentation::class)
						->as(PhpRepresentation::class)
						->to([]);
					$value = $converted[$name] ?? $value;
				} catch (ConversionException) {
					// Keep original filter value when already in PHP form.
				}
			}

			$query->where(x()->eq($query->field($name), $value));
		}
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function applyOrderAndPagination(SelectQuery $query, CollectionInterface $collection, array $args): void
	{
		$sort = $args['sort'] ?? null;
		if (is_string($sort) && $sort !== '' && $collection->hasField($sort) && ! $collection->getField($sort)->isHidden()) {
			$order = $args['order'] ?? 'ASC';
			$desc = is_string($order) && strtoupper($order) === 'DESC';
			$query->orderBy($desc ? x()->desc($query->field($sort)) : x()->asc($query->field($sort)));
		}

		$limit = null;
		if (isset($args['limit'])) {
			$limit = max(0, (int) $args['limit']);
			if ($this->maxLimit > 0) {
				$limit = min($limit, $this->maxLimit);
			}
		} elseif ($this->defaultLimit > 0) {
			$limit = $this->maxLimit > 0
				? min($this->defaultLimit, $this->maxLimit)
				: $this->defaultLimit;
		} elseif ($this->maxLimit > 0) {
			$limit = $this->maxLimit;
		}

		$offset = isset($args['offset']) ? max(0, (int) $args['offset']) : null;
		if ($offset !== null && $limit === null) {
			$limit = PHP_INT_MAX;
		}

		if ($limit !== null) {
			$query->limit($limit);
		}
		if ($offset !== null) {
			$query->offset($offset);
		}
	}
}
