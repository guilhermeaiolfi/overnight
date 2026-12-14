<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use InvalidArgumentException;
use ON\Auth\Action;
use ON\Auth\PermissionAuthorizationInterface;
use ON\Auth\PolicyResolver;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;

/**
 * Maps requested fields and nested relations to an authorized query selection.
 * Export omits any keys selected only to let the ORM load relations.
 *
 * @internal
 */
final readonly class AuthorizedSelection
{
	private array $fields;

	/** @var array<string, self> */
	private array $children;

	public function __construct(
		private OperationContext $operation,
		PermissionAuthorizationInterface $authorization,
		PolicyResolver $policies,
	) {
		$collection = $operation->collection;
		$children = [];
		$fields = [];
		foreach ($operation->fields as $key => $value) {
			$name = is_int($key) ? $value : $key;
			if ($name === '*' && is_int($key)) {
				$fields = array_merge($fields, array_intersect($collection->getVisibleFields(), $policies->readableFields($operation)));

				continue;
			}
			if (is_int($key) && $collection->hasField($name)) {
				$fields[] = $name;

				continue;
			}
			$relation = $collection->getRelation($name);
			if ($relation === null || (! is_int($key) && ! is_array($value))) {
				throw new InvalidArgumentException("Invalid relation selection '$name'.");
			}
			$child = new OperationContext(
				$relation->getCollection(),
				$relation->getCardinality()->isMany() ? Action::List : Action::Get,
				$operation->user,
				fields: is_int($key) ? ['*'] : $value,
				parent: $operation,
				relation: $name,
			);
			$authorization->authorize($child);
			$children[$name] = new self($child, $authorization, $policies);
		}
		$this->fields = array_unique($fields);
		$this->children = $children;
	}

	/** @return iterable<CollectionInterface> */
	public function collections(): iterable
	{
		yield $this->operation->collection;
		foreach ($this->children as $name => $child) {
			$relation = $this->operation->collection->getRelation($name);
			if ($relation instanceof MembershipCollectionsInterface) {
				yield from $relation->getMembershipCollections();
			}
			yield from $child->collections();
		}
	}

	public function select(SelectQuery|RelationRef $source): void
	{
		// A relation-only selection would otherwise retain the ORM's default star.
		$fields = $this->fields ?: $this->operation->collection->getPrimaryKey();
		$source->select(...array_map($source->field(...), $fields));
		foreach ($this->children as $name => $child) {
			$child->select($source->relation($name));
		}
	}

	public function export(array $row): array
	{
		$result = array_intersect_key($row, array_flip($this->fields));
		foreach ($this->children as $name => $child) {
			$related = $row[$name] ?? null;
			$result[$name] = match (true) {
				$related === null => null,
				$child->operation->action === Action::List => array_map($child->export(...), $related),
				default => $child->export($related),
			};
		}

		return $result;
	}
}
