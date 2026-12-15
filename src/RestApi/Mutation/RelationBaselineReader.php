<?php

declare(strict_types=1);

namespace ON\RestApi\Mutation;

use ON\Data\DataRuntime;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Session;
use function ON\Data\Query\x;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\RestApi\Support\PrimaryKey;

/**
 * Loads current represented relation membership through scoped ON\Data queries and seeds Session relation state.
 */
final class RelationBaselineReader
{
	public function __construct(
		private readonly DataRuntime $runtime,
	) {
	}

	public function loadToMany(
		Session $session,
		RecordState $ownerRecord,
		RelationInterface $relation,
		?DataRuntime $runtime = null,
	): RelationBaseline {
		return $this->toBaseline($session, $relation, $this->loadRelatedKeys($ownerRecord, $relation, $runtime));
	}

	public function seed(
		Session $session,
		RecordState $ownerRecord,
		RelationInterface $relation,
		?DataRuntime $runtime = null,
	): RelationBaseline {
		if ($ownerRecord->isNew()) {
			return RelationBaseline::empty();
		}

		$baseline = $this->loadToMany($session, $ownerRecord, $relation, $runtime);
		$relations = $session->getRelations();

		if ($relation->getCardinality()->isMany()) {
			$relations->getOrCreateMany($ownerRecord, $relation->getName())
				->mergeBaseline($baseline->records(), RelationLoadKnowledge::Full);
		} else {
			$relations->getOrCreateOne($ownerRecord, $relation->getName())
				->mergeBaseline($baseline->records()[0] ?? null, true);
		}

		return $baseline;
	}

	/**
	 * @param list<Key> $keys
	 */
	private function toBaseline(Session $session, RelationInterface $relation, array $keys): RelationBaseline
	{
		$target = $relation->getCollection();
		$keysByHash = $itemsByKey = $recordsByHash = [];

		foreach ($keys as $key) {
			$hash = $key->getHash();
			if (isset($keysByHash[$hash])) {
				continue;
			}
			$keysByHash[$hash] = $key;
			$record = $session->getRecords()->get($key);
			if ($record?->isRemoved()) {
				$item = $record;
			} else {
				$item = $session->identify($target, $key);
				$record = $session->getRecords()->get($key);
				assert($record instanceof RecordState);
			}
			$itemsByKey[$hash] = $item;
			$recordsByHash[$hash] = $record;
		}

		return new RelationBaseline($keysByHash, $itemsByKey, $recordsByHash);
	}

	/**
	 * @return list<Key>
	 */
	private function loadRelatedKeys(
		RecordState $ownerRecord,
		RelationInterface $relation,
		?DataRuntime $runtime = null,
	): array {
		if (! $ownerRecord->hasKey()) {
			return [];
		}

		$ownerCollection = $ownerRecord->getCollection();
		$targetCollection = $relation->getCollection();
		$query = ($runtime ?? $this->runtime)->query($ownerCollection);
		$query->select(...array_map(
			static fn (string $fieldName) => $query->field($fieldName),
			$ownerCollection->getPrimaryKey(),
		));
		foreach ($ownerRecord->getKey()->getValues() as $fieldName => $value) {
			$query->where(x()->eq($query->field((string) $fieldName), $value));
		}
		$query->relation($relation->getName())->select(...$targetCollection->getPrimaryKey());

		$owner = $query->fetchOne();
		$related = is_array($owner) ? ($owner[$relation->getName()] ?? null) : null;
		$items = is_array($related) ? ($relation->getCardinality()->isMany() ? $related : [$related]) : [];

		$pk = PrimaryKey::of($targetCollection);
		$keys = $seen = [];
		foreach ($items as $item) {
			$key = is_array($item) ? $pk->extractFromInput($item) : null;
			if ($key === null || isset($seen[$hash = $key->getHash()])) {
				continue;
			}
			$seen[$hash] = true;
			$keys[] = $key;
		}

		return $keys;
	}
}
