<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use InvalidArgumentException;
use ON\Auth\Action;
use ON\Auth\PolicyGate;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Session;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;

/**
 * Stages root and create-only nested records onto a Session, tracking child->parent
 * RecordState hashes (for RevisionAddon / afterFlushCommit) and dotted validation error paths.
 *
 * @internal Nested input declares new records. Existing identities are never inferred from input fields.
 */
final class WriteGraph
{
	/** @var list<array{child: object, parent: object}> */
	private array $parentEdges = [];

	/** @var list<array{representation: object, path: string}> */
	private array $nodePaths = [];

	public function __construct(
		private readonly Session $session,
		private readonly PolicyGate $authorization,
		private readonly bool $authorize = true,
	) {
	}

	/**
	 * Collect all collections participating in a root + nested write (including M2M membership tables).
	 *
	 * @param array<string, mixed> $data
	 * @return list<CollectionInterface>
	 */
	public static function touchedCollections(CollectionInterface $root, array $data): array
	{
		$touched = [$root];
		foreach ($data as $name => $value) {
			if (! is_array($value) || ! $root->hasRelation((string) $name)) {
				continue;
			}
			$relation = $root->getRelation((string) $name);
			$target = $relation->getCollection();
			$touched[] = $target;
			if ($relation instanceof MembershipCollectionsInterface) {
				array_push($touched, ...$relation->getMembershipCollections());
			}
			$items = $relation->getCardinality()->isMany() && array_is_list($value) ? $value : [$value];
			foreach ($items as $item) {
				if (is_array($item)) {
					array_push($touched, ...self::touchedCollections($target, $item));
				}
			}
		}

		return $touched;
	}

	public function stage(
		OperationContext $context,
		?OperationContext $parent = null,
		string $pathPrefix = '',
	): object {
		$collection = $context->collection;
		[$values, $relations] = $this->splitData($collection, $context->data);

		$row = (object) $values;
		$schema = $this->schemaForFields($collection, array_keys($values));
		if ($context->operation === Action::Create) {
			$this->session->create($row, $schema);
		} else {
			$this->session->update($row, $schema)->identity($context->key);
		}

		if ($pathPrefix !== '') {
			$this->nodePaths[] = ['representation' => $row, 'path' => $pathPrefix];
		}

		$this->stageRelations($row, null, $collection, $relations, $context, $parent, $pathPrefix);

		return $row;
	}

	/**
	 * Apply scalar updates and create-only nested relations onto an existing writable representation.
	 * Any touched HasOne relation must already be loaded on $rootRep via SelectQuery::relation()->writable().
	 */
	public function stageIntoExisting(
		object $rootRep,
		RecordState $rootRecord,
		OperationContext $context,
		?OperationContext $authorizedParent = null,
	): void {
		$collection = $context->collection;
		[$values, $relations] = $this->splitData($collection, $context->data);

		foreach ($values as $fieldName => $value) {
			$rootRep->{$fieldName} = $value;
		}

		$this->stageRelations($rootRep, $rootRecord, $collection, $relations, $context, $authorizedParent, '');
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

	/**
	 * @return array<string, string> RecordState hash => dotted validation error path prefix
	 */
	public function pathsByHash(): array
	{
		$representations = $this->session->getRepresentations();
		$result = [];
		foreach ($this->nodePaths as $entry) {
			$hash = $representations->get($entry['representation'])?->getSingleRecord()?->getStateHash();
			if ($hash !== null) {
				$result[$hash] = $entry['path'];
			}
		}

		return $result;
	}

	/**
	 * @param list<string> $fieldNames
	 */
	private function schemaForFields(CollectionInterface $collection, array $fieldNames): RepresentationSchema
	{
		$schema = new RepresentationSchema($collection);
		$names = array_values(array_unique(array_filter(
			[...$collection->getPrimaryKey(), ...$fieldNames],
			static fn (string $name): bool => $collection->hasField($name),
		)));
		foreach ($names as $name) {
			$schema->addField(new RepresentationFieldSchema($name, $collection, $name));
		}

		return $schema;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array{0: array<string, mixed>, 1: array<string, array<mixed>>}
	 */
	private function splitData(CollectionInterface $collection, array $data): array
	{
		$values = [];
		$relations = [];
		foreach ($data as $name => $value) {
			if ($collection->hasField($name)) {
				$values[$name] = $value;
			} elseif ($collection->hasRelation($name) && is_array($value)) {
				$relations[$name] = $value;
			} else {
				throw new InvalidArgumentException("Invalid field or relation '$name'.");
			}
		}

		return [$values, $relations];
	}

	/**
	 * @param array<string, array<mixed>> $relations
	 */
	private function stageRelations(
		object $ownerRep,
		?RecordState $ownerRecord,
		CollectionInterface $collection,
		array $relations,
		OperationContext $context,
		?OperationContext $authorizedParent,
		string $pathPrefix,
	): void {
		foreach ($relations as $name => $value) {
			$relation = $collection->getRelation($name);
			$many = $relation->getCardinality()->isMany();
			if ($many && ! array_is_list($value)) {
				throw new InvalidArgumentException("Expected a list for relation '$name'.");
			}
			if ($ownerRecord !== null && $relation instanceof HasOneRelation) {
				if (($ownerRep->{$name} ?? null) !== null) {
					throw new InvalidArgumentException("Relation '{$name}' already has a related record.");
				}
				$state = $this->session->getRelations()->getOrCreateOne($ownerRecord, $name);
				if (! $state->isBaselineKnown()) {
					$state->mergeBaseline(null, true);
				}
			}

			$editor = $this->session->relation($ownerRep, $name);
			foreach ($many ? $value : [$value] as $index => $input) {
				if (! is_array($input)) {
					throw new InvalidArgumentException("Expected a record for relation '$name'.");
				}
				$child = new OperationContext(
					$relation->getCollection(),
					Action::Create,
					$context->user,
					data: $input,
					parent: $authorizedParent ?? $context,
					relation: $name,
				);
				if ($this->authorize) {
					$this->authorization->authorize($child);
				}

				$segment = $many ? "{$name}.{$index}" : $name;
				$childPath = $pathPrefix === '' ? $segment : "{$pathPrefix}.{$segment}";
				$target = $this->stage($child, pathPrefix: $childPath);
				$this->parentEdges[] = ['child' => $target, 'parent' => $ownerRep];
				if ($many) {
					$editor->attach($target);
				} else {
					$editor->set($target);
				}
			}
		}
	}
}
