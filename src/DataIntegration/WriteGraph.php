<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use InvalidArgumentException;
use ON\Auth\Action;
use ON\Auth\PolicyGate;
use ON\Data\DataRuntime;
use ON\Data\ORM\Session;

/** @internal Nested input declares new records. Existing identities are never inferred from input fields. */
final class WriteGraph
{
	/** @var list<array{child: object, parent: object}> */
	private array $parentEdges = [];

	public function __construct(
		private readonly Session $session,
		private readonly DataRuntime $runtime,
		private readonly PolicyGate $authorization,
		private readonly bool $authorize = true,
	) {
	}

	public function stage(OperationContext $context, ?OperationContext $parent = null): object
	{
		$collection = $context->collection;
		$values = [];
		$relations = [];
		foreach ($context->data as $name => $value) {
			if ($collection->hasField($name)) {
				$values[$name] = $value;
			} elseif ($collection->hasRelation($name) && is_array($value)) {
				$relations[$name] = $value;
			} else {
				throw new InvalidArgumentException("Invalid field or relation '$name'.");
			}
		}

		$row = (object) $values;
		$query = $this->runtime->query($collection);
		$fields = array_unique([...$collection->getPrimaryKey(), ...array_keys($values)]);
		$schema = $query->select(...array_map($query->field(...), $fields))->projection();
		if ($context->operation === Action::Create) {
			$this->session->create($row, $schema);
		} else {
			$this->session->update($row, $schema)->identity($context->key);
		}

		foreach ($relations as $name => $value) {
			$relation = $collection->getRelation($name);
			$many = $relation->getCardinality()->isMany();
			$editor = $this->session->relation($row, $name);
			if ($many && ! array_is_list($value)) {
				throw new InvalidArgumentException("Expected a list for relation '$name'.");
			}
			foreach ($many ? $value : [$value] as $input) {
				if (! is_array($input)) {
					throw new InvalidArgumentException("Expected a record for relation '$name'.");
				}
				$child = new OperationContext(
					$relation->getCollection(),
					Action::Create,
					$context->user,
					data: $input,
					parent: $parent ?? $context,
					relation: $name,
				);
				if ($this->authorize) {
					$this->authorization->authorize($child);
				}
				$target = $this->stage($child);
				$this->parentEdges[] = ['child' => $target, 'parent' => $row];
				if ($many) {
					$editor->attach($target);
				} else {
					$editor->set($target);
				}
			}
		}

		return $row;
	}

	/** Populate child => parent RecordState hashes on the root OperationContext after Session::sync(). */
	public function populateRecordParents(OperationContext $rootContext): void
	{
		$representations = $this->session->getRepresentations();
		foreach ($this->parentEdges as $edge) {
			$childHash = $representations->get($edge['child'])?->getSingleRecord()?->getStateHash();
			$parentHash = $representations->get($edge['parent'])?->getSingleRecord()?->getStateHash();
			if ($childHash !== null && $parentHash !== null && $childHash !== $parentHash) {
				$rootContext->recordParents[$childHash] ??= $parentHash;
			}
		}
	}
}
