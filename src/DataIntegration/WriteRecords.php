<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use InvalidArgumentException;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Key;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Session;
use ON\Data\Query\Relation\RelationKeyQuery;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationSchema;
use stdClass;

/**
 * Shared ON\Data Session record helpers: schema projection, scoped writable loading,
 * RecordState lookup, post-flush key recovery, and occupied HasOne baseline checks.
 */
final class WriteRecords
{
	/**
	 * @param list<string> $fieldNames
	 */
	public static function project(
		DataRuntime $runtime,
		CollectionInterface $collection,
		array $fieldNames,
	): RepresentationSchema {
		$names = array_values(array_unique(array_filter(
			[...$collection->getPrimaryKey(), ...$fieldNames],
			static fn (string $name): bool => $collection->hasField($name),
		)));

		if ($names === []) {
			return RepresentationSchema::forPrimaryKey($collection);
		}

		$query = $runtime->query($collection);

		return $query->select(...array_map($query->field(...), $names))->projection();
	}

	/**
	 * Load an existing row into the Session via a scoped writable SelectQuery,
	 * preserving clean original values (needed by RevisionAddon deltas and snapshots).
	 *
	 * @param list<string>|null $fieldNames null = PKs + visible fields + relation inner keys
	 */
	public static function loadWritable(
		Session $session,
		CollectionInterface $collection,
		Key $key,
		DataRuntime $scopedRuntime,
		?array $fieldNames = null,
	): ?object {
		if ($fieldNames === null) {
			$innerKeys = [];
			foreach ($collection->getRelations() as $relation) {
				try {
					foreach ($relation->getInnerKeys() as $innerKey) {
						if ($collection->hasField($innerKey)) {
							$innerKeys[] = $innerKey;
						}
					}
				} catch (LogicException) {
					continue;
				}
			}
			$selected = array_values(array_unique([
				...$collection->getPrimaryKey(),
				...$collection->getVisibleFields(),
				...$innerKeys,
			]));
		} else {
			$selected = array_values(array_unique([
				...$collection->getPrimaryKey(),
				...$fieldNames,
			]));
		}

		$query = $scopedRuntime->query($collection);
		$query->select(...array_map($query->field(...), $selected));
		foreach ($key->getValues() as $fieldName => $value) {
			$query->where(x()->eq($query->field((string) $fieldName), $value));
		}
		$query->limit(1);

		$object = $query->to(stdClass::class)->writable($session)->fetchOne();

		return is_object($object) ? $object : null;
	}

	public static function requireRecord(Session $session, object $representation): RecordState
	{
		$record = $session->getRepresentations()->get($representation)?->getSingleRecord();
		if (! $record instanceof RecordState) {
			throw new LogicException('Unable to resolve Session record for staged representation.');
		}

		return $record;
	}

	public static function resolveKeyAfterFlush(
		Session $session,
		CollectionInterface $collection,
		object $representation,
		?RecordState $record = null,
		?Key $fallback = null,
	): ?Key {
		if ($record instanceof RecordState && $record->hasKey()) {
			return $record->getKey();
		}

		$repState = $session->getRepresentations()->get($representation);
		if ($repState instanceof RepresentationState) {
			foreach ($repState->getRecordsForCollection($collection) as $candidate) {
				if ($candidate->hasKey()) {
					return $candidate->getKey();
				}
			}
		}

		return $fallback;
	}

	/**
	 * Verify an existing owner's HasOne relation is empty under create-only nested semantics
	 * and seed the known empty baseline required by HasOnePersistencePlanner.
	 */
	public static function assertHasOneUnoccupiedAndSeedBaseline(
		Session $session,
		RecordState $ownerRecord,
		HasOneRelation $relation,
		DataRuntime $scopedRuntime,
	): void {
		$pairing = $relation->getKeyPairing();
		$ownerValues = $ownerRecord->getOriginalValues() + $ownerRecord->getValues();
		$reference = [];
		foreach ($pairing->getLeftFields() as $leftField) {
			if (! isset($ownerValues[$leftField])) {
				$session->getRelations()->getOrCreateOne($ownerRecord, $relation->getName())->mergeBaseline(null, true);

				return;
			}
			$reference[$leftField] = $ownerValues[$leftField];
		}

		$target = $relation->getCollection();
		$query = $scopedRuntime->query($target);
		$query->select(...array_map($query->field(...), $target->getPrimaryKey()));
		$condition = RelationKeyQuery::referencesCondition($pairing, $query, [$reference]);
		if ($condition !== null) {
			$query->where($condition)->limit(1);
			if ($query->fetchOne() !== null) {
				throw new InvalidArgumentException("Relation '{$relation->getName()}' already has a related record.");
			}
		}

		$session->getRelations()->getOrCreateOne($ownerRecord, $relation->getName())->mergeBaseline(null, true);
	}
}
