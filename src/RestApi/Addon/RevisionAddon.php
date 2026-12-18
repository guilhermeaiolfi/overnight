<?php

declare(strict_types=1);

namespace ON\RestApi\Addon;

use Cycle\Database\DatabaseManager as CycleDatabaseManager;
use Cycle\Database\Injection\Parameter;
use InvalidArgumentException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\ChangeSet;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Session;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\DB\DatabaseManager;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\PrimaryKey;
use PDO;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Tracks create/update/delete operations in a Directus-style revisions table
 * through the standard collection Behavior pipeline (afterFlushCommit).
 *
 * Options:
 *   'table'        => 'revisions'  (default)
 *   'collections'  => null         (null = track all)
 *   'parentColumn' => 'parent'     (nullable column linking nested/junction revisions; null to disable)
 *
 * Required table schema:
 *   CREATE TABLE revisions (
 *       id INTEGER PRIMARY KEY AUTOINCREMENT,
 *       collection VARCHAR(255) NOT NULL,
 *       item_id VARCHAR(255) NOT NULL,
 *       action VARCHAR(20) NOT NULL,
 *       data TEXT,
 *       delta TEXT,
 *       parent INTEGER NULL,
 *       created_at DATETIME NOT NULL
 *   );
 */
class RevisionAddon extends Behavior implements RestApiAddonInterface
{
	protected string $table = 'revisions';
	protected ?array $collections = null;
	protected ?string $parentColumn = 'parent';

	/** @var array<string, array<string, mixed>> */
	private array $registeredOptions = [];

	/**
	 * @var WeakMap<OperationContext, array{
	 *   parents: array<string, string>,
	 *   owners: array<string, array{collection: CollectionInterface, key: Key, values: array<string, mixed>}>
	 * }>
	 */
	private WeakMap $flushGraphs;

	public function __construct(
		protected Registry $registry,
		protected DatabaseManager $databaseManager,
		protected DataRuntime $runtime,
		protected ?LoggerInterface $logger = null,
		protected ?RestApiConfig $config = null,
		protected ?BehaviorResolver $behaviors = null,
	) {
		$this->flushGraphs = new WeakMap();
	}

	public function define(Collection $collection, array $options): void
	{
		$this->validateOptions($options);
	}

	public function register(array $options = []): void
	{
		[$table, $parentColumn] = $this->validateOptions($options);

		$this->table = $table;
		$this->parentColumn = $parentColumn;
		$this->collections = $options['collections'] ?? null;

		$behaviorOptions = [
			'table' => $table,
			'parentColumn' => $parentColumn,
		];

		$behaviors = $this->behaviors ?? $this->runtime->getBehaviors();
		$this->registeredOptions = [];
		foreach ($this->registry->getCollections() as $collection) {
			if ($this->shouldTrack($collection->getName())) {
				$behaviors->registerForCollection($collection, static::class, $behaviorOptions);
				$this->registeredOptions[$collection->getName()] = $behaviorOptions;
			}
		}
	}

	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
		if ($context->operation === Action::List || $context->operation === Action::Get) {
			return;
		}

		$parents = [];
		$owners = [];
		foreach ($session->getRelations()->getAll() as $state) {
			$owner = $state->getOwner();
			$ownerHash = $owner->getStateHash();
			$targets = match (true) {
				$state instanceof ToManyRelationState => [
					...$state->getItems(),
					...$state->getBaselineItems(),
					...$state->getAdded(),
					...$state->getRemoved(),
				],
				$state instanceof ToOneRelationState => array_filter([
					$state->getTarget(),
					$state->getBaselineTarget(),
				]),
				default => [],
			};
			foreach ($targets as $target) {
				if ($target->getStateHash() !== $ownerHash) {
					$parents[$target->getStateHash()] ??= $ownerHash;
					if (! isset($owners[$ownerHash]) && $owner->hasKey()) {
						$key = $owner->getKey();
						if ($key instanceof Key) {
							$owners[$ownerHash] = [
								'collection' => $owner->getCollection(),
								'key' => $key,
								'values' => $owner->getValues(),
							];
						}
					}
				}
			}
		}

		$this->flushGraphs[$context] = [
			'parents' => $parents,
			'owners' => $owners,
		];
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
	{
		unset($this->flushGraphs[$context]);
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
		$graph = $this->flushGraphs[$context] ?? ['parents' => [], 'owners' => []];
		unset($this->flushGraphs[$context]);

		if ($context->operation === Action::List || $context->operation === Action::Get) {
			return;
		}

		$entries = [];
		foreach ($result->getExecutedWrites() as $write) {
			if (! $write->wasApplied()) {
				continue;
			}
			$name = $write->collection->getName();
			if (! isset($registrations[$name])) {
				continue;
			}
			$options = $registrations[$name];
			if ($name === $this->tableFrom($options)) {
				continue;
			}
			$entries[] = ['write' => $write, 'options' => $options];
		}

		if ($entries === []) {
			return;
		}

		$this->flushFrame($entries, $result->getChangeSet(), $context, $registrations, $graph);
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array{0: string, 1: ?string}
	 */
	private function validateOptions(array $options): array
	{
		$table = $options['table'] ?? $this->table;
		if (! is_string($table) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table) !== 1) {
			throw new InvalidArgumentException('Revision table must be a single SQL identifier.');
		}

		if (array_key_exists('parentColumn', $options)) {
			$parentColumn = $options['parentColumn'];
			if ($parentColumn !== null && (! is_string($parentColumn) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $parentColumn) !== 1)) {
				throw new InvalidArgumentException('Revision parent column must be a single SQL identifier.');
			}
		} else {
			$parentColumn = $this->parentColumn;
		}

		return [$table, $parentColumn];
	}

	/**
	 * @param list<array{write: ExecutedWrite, options: array<string, mixed>}> $entries
	 * @param array<string, array<string, mixed>> $registrations
	 * @param array{
	 *   parents: array<string, string>,
	 *   owners: array<string, array{collection: CollectionInterface, key: Key, values: array<string, mixed>}>
	 * } $graph
	 */
	private function flushFrame(
		array $entries,
		ChangeSet $changeSet,
		OperationContext $context,
		array $registrations,
		array $graph,
	): void {
		$nodes = [];
		/** @var array<string, int> $indexByHash */
		$indexByHash = [];

		foreach ($entries as $entry) {
			$node = $this->buildWriteNode($entry['write'], $entry['options']);
			if ($node === null) {
				continue;
			}
			$idx = count($nodes);
			$nodes[$idx] = $node;
			if ($node['stateHash'] !== null) {
				$indexByHash[$node['stateHash']] = $idx;
			}
		}

		if ($nodes === []) {
			return;
		}

		$parentHashByChild = $this->collectParentHashes($changeSet, $context, $graph['parents']);

		/** @var array<int, int> $parents */
		$parents = [];
		$attach = function (int $childIdx, string $parentHash) use ($changeSet, $registrations, $graph, &$nodes, &$indexByHash, &$parents): ?int {
			$wasExisting = isset($indexByHash[$parentHash]);
			$parentIdx = $indexByHash[$parentHash] ?? $this->ensureSyntheticNode($parentHash, $changeSet, $registrations, $graph['owners'], $nodes, $indexByHash);
			if ($parentIdx === null || $parentIdx === $childIdx || $this->wouldCreateCycle($childIdx, $parentIdx, $parents)) {
				return null;
			}
			$parents[$childIdx] = $parentIdx;
			$nodes[$parentIdx]['children'][] = $childIdx;

			return $wasExisting ? null : $parentIdx;
		};

		foreach ($indexByHash as $childHash => $childIdx) {
			$cursor = $childHash;
			$visited = [$childHash => true];
			while (! isset($parents[$childIdx]) && isset($parentHashByChild[$cursor])) {
				$parentHash = $parentHashByChild[$cursor];
				if (isset($visited[$parentHash])) {
					break;
				}
				$visited[$parentHash] = true;
				$synthesizedIdx = $attach($childIdx, $parentHash);
				if (isset($parents[$childIdx])) {
					if ($synthesizedIdx === null) {
						break;
					}
					$childIdx = $synthesizedIdx;
				}
				$cursor = $parentHash;
			}
		}

		foreach ($nodes as $idx => $node) {
			if ($node['stateHash'] === null && ($ownerHash = $this->findJunctionOwnerHash($node, $changeSet, $nodes, $indexByHash)) !== null) {
				$attach($idx, $ownerHash);
			}
		}

		foreach (array_keys($nodes) as $idx) {
			if (! isset($parents[$idx])) {
				$this->emitNode($idx, $nodes);
			}
		}
	}

	/**
	 * @param array<string, string> $sessionParents
	 * @return array<string, string>
	 */
	private function collectParentHashes(ChangeSet $changeSet, OperationContext $context, array $sessionParents): array
	{
		$parentHashByChild = $context->recordParents + $sessionParents;
		foreach ($changeSet->getRelationChanges() as $change) {
			$ownerHash = $change->getOwner()->getStateHash();
			$targets = match (true) {
				$change instanceof ToOneRelationChange => array_filter([$change->getTarget(), $change->getBaselineTarget()]),
				$change instanceof ToManyRelationChange => [...$change->getAdded(), ...$change->getRemoved()],
				default => [],
			};
			foreach ($targets as $target) {
				if ($target->getStateHash() !== $ownerHash) {
					$parentHashByChild[$target->getStateHash()] ??= $ownerHash;
				}
			}
		}

		return $parentHashByChild;
	}

	/**
	 * @param array<string, array<string, mixed>> $registrations
	 * @param array<string, array{collection: CollectionInterface, key: Key, values: array<string, mixed>}> $sessionOwners
	 * @param array<int, array<string, mixed>> $nodes
	 * @param array<string, int> $indexByHash
	 */
	private function ensureSyntheticNode(
		string $stateHash,
		ChangeSet $changeSet,
		array $registrations,
		array $sessionOwners,
		array &$nodes,
		array &$indexByHash,
	): ?int {
		$snapshot = $changeSet->getRecord($stateHash);
		if ($snapshot !== null && $snapshot->hasKey()) {
			$collection = $snapshot->getCollection();
			$key = $snapshot->getKey();
			assert($key instanceof Key);
			$values = $snapshot->getValues();
		} elseif (isset($sessionOwners[$stateHash])) {
			$collection = $sessionOwners[$stateHash]['collection'];
			$key = $sessionOwners[$stateHash]['key'];
			$values = $sessionOwners[$stateHash]['values'];
		} else {
			return null;
		}

		$name = $collection->getName();
		$options = $this->optionsForCollection($collection, $registrations);
		if ($options === null || $name === $this->tableFrom($options)) {
			return null;
		}

		$row = count($values) > count($collection->getPrimaryKey())
			? $values
			: ($this->loadCurrentRow($collection, $key) ?? ($values !== [] ? $values : null));

		$idx = count($nodes);
		$nodes[$idx] = [
			'collection' => $collection,
			'key' => $key,
			'stateHash' => $stateHash,
			'action' => 'update',
			'data' => $this->publicFields($collection, $row),
			'delta' => [],
			'row' => $row ?? $key->getValues(),
			'options' => $options,
			'children' => [],
		];

		return $indexByHash[$stateHash] = $idx;
	}

	/**
	 * @param array<string, array<string, mixed>> $registrations
	 * @return array<string, mixed>|null
	 */
	private function optionsForCollection(CollectionInterface $collection, array $registrations): ?array
	{
		$name = $collection->getName();
		if (isset($registrations[$name])) {
			return $registrations[$name];
		}

		if (isset($this->registeredOptions[$name])) {
			return $this->registeredOptions[$name];
		}

		$compiled = $collection->getMetadata(DefinitionMetadata::BEHAVIORS);
		if (is_array($compiled) && isset($compiled[static::class]) && is_array($compiled[static::class])) {
			return $compiled[static::class];
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $junctionNode
	 * @param array<int, array<string, mixed>> $nodes
	 * @param array<string, int> $indexByHash
	 */
	private function findJunctionOwnerHash(
		array $junctionNode,
		ChangeSet $changeSet,
		array $nodes,
		array $indexByHash,
	): ?string {
		$through = $junctionNode['collection'];
		$jRow = $junctionNode['row'];
		$matches = static function (array $left, array $leftCols, array $right, array $rightCols): bool {
			if ($leftCols === [] || count($leftCols) !== count($rightCols)) {
				return false;
			}
			foreach ($leftCols as $i => $col) {
				$rCol = $rightCols[$i];
				if (! isset($left[$col], $right[$rCol]) || (string) $left[$col] !== (string) $right[$rCol]) {
					return false;
				}
			}

			return true;
		};
		$rowOf = static fn (RecordSnapshot $s): array => isset($indexByHash[$s->getStateHash()])
			? $nodes[$indexByHash[$s->getStateHash()]]['row']
			: $s->getValues();

		foreach ($changeSet->getRelationChanges() as $change) {
			if (! $change instanceof ToManyRelationChange) {
				continue;
			}
			$owner = $change->getOwner();
			$relation = $owner->getCollection()->getRelation($change->getRelationName());
			if (! $relation instanceof M2MRelation || $relation->getThrough()->getCollection() !== $through) {
				continue;
			}
			if (! $matches($rowOf($owner), $relation->getInnerKeys(), $jRow, $relation->getThrough()->getInnerKeys())) {
				continue;
			}
			$targets = $junctionNode['action'] === 'delete' ? $change->getRemoved() : $change->getAdded();
			foreach ($targets as $target) {
				if ($matches($rowOf($target), $relation->getOuterKeys(), $jRow, $relation->getThrough()->getOuterKeys())) {
					return $owner->getStateHash();
				}
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>|null
	 */
	private function buildWriteNode(ExecutedWrite $write, array $options): ?array
	{
		$collection = $write->collection;
		$key = $write->getKey();
		if ($key === null && $write->uniqueIdentity !== [] && $collection->hasPrimaryKey()) {
			$key = PrimaryKey::of($collection)->extractFromInput($write->uniqueIdentity);
		}
		if ($key === null) {
			return null;
		}

		if ($write->operation === RowEffectOperation::Insert) {
			$action = 'create';
			$row = array_replace($write->uniqueIdentity, $write->identity, $write->values);
			$data = $delta = $this->publicFields($collection, $row);
		} elseif ($write->removesRecord) {
			$action = 'delete';
			$row = $write->record?->getOriginalValues() ?? ($write->identity ?: $write->uniqueIdentity);
			$data = $this->publicFields($collection, $row);
			$delta = null;
		} else {
			$action = 'update';
			$prev = $write->record?->getOriginalValues() ?? [];
			$row = array_replace($prev, $write->identity, $write->values);
			$publicPrev = $this->publicFields($collection, $prev) ?? [];
			$data = $this->publicFields($collection, $row) ?? [];
			$delta = array_filter(
				$data,
				fn (mixed $value, string $field): bool => ! array_key_exists($field, $publicPrev)
					|| ! $this->sameRevisionValue($value, $publicPrev[$field]),
				ARRAY_FILTER_USE_BOTH,
			);
		}

		return [
			'collection' => $collection,
			'key' => $key,
			'stateHash' => $write->record?->getStateHash(),
			'action' => $action,
			'data' => $data,
			'delta' => $delta,
			'row' => $row,
			'options' => $options,
			'children' => [],
		];
	}

	/**
	 * @param array<int, int> $parents
	 */
	private function wouldCreateCycle(int $childIdx, int $candidateParentIdx, array $parents): bool
	{
		$cursor = $candidateParentIdx;
		while (isset($parents[$cursor])) {
			$cursor = $parents[$cursor];
			if ($cursor === $childIdx) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int, array<string, mixed>> $nodes
	 */
	private function emitNode(int $idx, array $nodes): int|string|null
	{
		$node = $nodes[$idx];
		$childIds = [];
		foreach ($node['children'] as $childIdx) {
			$childId = $this->emitNode($childIdx, $nodes);
			if ($childId !== null) {
				$childIds[] = $childId;
			}
		}

		if ($node['action'] === 'update' && $node['delta'] === [] && $childIds === []) {
			return null;
		}

		$revisionId = $this->writeRevision(
			$node['collection']->getName(),
			PrimaryKey::of($node['collection'])->toUrlId($node['key']),
			$node['action'],
			$node['data'],
			$node['delta'],
			$node['options'],
		);

		if ($revisionId !== null && $childIds !== []) {
			$this->linkChildRevisions($childIds, $revisionId, $node['options']);
		}

		return $revisionId;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function loadCurrentRow(CollectionInterface $collection, Key $key): ?array
	{
		$query = $this->runtime
			->withoutAuthorization()
			->withoutBehaviors()
			->withScopes(ScopeSet::empty())
			->query($collection);
		$visible = $collection->getVisibleFields();
		if ($visible !== []) {
			$query->select(...array_map(
				static fn (string $fieldName) => $query->field($fieldName),
				$visible,
			));
		}
		foreach ($key->getValues() as $fieldName => $value) {
			$query->where(x()->eq($query->field((string) $fieldName), $value));
		}
		$query->limit(1);

		$row = $query->fetchOne();

		return is_array($row) ? $row : null;
	}

	private function sameRevisionValue(mixed $current, mixed $previous): bool
	{
		if (is_object($current) && is_object($previous)) {
			return $current == $previous;
		}

		return $current === $previous;
	}

	private function publicFields(CollectionInterface $collection, ?array $row): ?array
	{
		if ($row === null) {
			return null;
		}

		$result = [];
		foreach ($collection->getFields() as $name => $field) {
			if (! $field->isHidden() && array_key_exists($name, $row)) {
				$result[$name] = $row[$name];
			}
		}

		return $result;
	}

	protected function shouldTrack(string $collectionName): bool
	{
		if ($collectionName === $this->table) {
			return false;
		}

		if ($this->collections === null) {
			return true;
		}

		return in_array($collectionName, $this->collections, true);
	}

	/**
	 * @param array<string, mixed> $options
	 */
	private function tableFrom(array $options): string
	{
		return isset($options['table']) && is_string($options['table']) ? $options['table'] : $this->table;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	private function parentColumnFrom(array $options): ?string
	{
		return array_key_exists('parentColumn', $options) ? $options['parentColumn'] : $this->parentColumn;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	protected function writeRevision(
		string $collectionName,
		string $itemId,
		string $action,
		?array $data,
		?array $delta,
		array $options = [],
	): int|string|null {
		$tableName = $this->tableFrom($options);
		$parentCol = $this->parentColumnFrom($options);

		try {
			$connection = $this->revisionConnection();
			$values = [
				'collection' => $collectionName,
				'item_id' => $itemId,
				'action' => $action,
				'data' => $data !== null ? json_encode($data, JSON_THROW_ON_ERROR) : null,
				'delta' => $delta !== null ? json_encode($delta, JSON_THROW_ON_ERROR) : null,
				'created_at' => date('Y-m-d H:i:s'),
			];
			if ($parentCol !== null) {
				$values[$parentCol] = null;
			}

			if (class_exists(CycleDatabaseManager::class) && $connection instanceof CycleDatabaseManager) {
				$id = $connection->database($this->config?->get('cycleDatabase', 'default'))
					->insert($tableName)
					->values($values)
					->run();

				return $this->normalizeInsertId($id);
			}

			/** @var PDO $connection */

			$table = $this->quoteIdentifier($connection, $tableName);
			$columns = implode(', ', array_map(fn (string $column): string => $this->quoteIdentifier($connection, $column), array_keys($values)));
			$placeholders = implode(', ', array_fill(0, count($values), '?'));
			$connection->prepare("INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})")->execute(array_values($values));

			return $this->normalizeInsertId($connection->lastInsertId());
		} catch (Throwable $error) {
			$this->logger?->error('Unable to write REST API revision.', [
				'collection' => $collectionName,
				'action' => $action,
				'exception' => $error,
			]);

			return null;
		}
	}

	/**
	 * @param list<int|string> $childIds
	 * @param array<string, mixed> $options
	 */
	private function linkChildRevisions(array $childIds, int|string $parentId, array $options = []): void
	{
		$tableName = $this->tableFrom($options);
		$parentCol = $this->parentColumnFrom($options);
		if ($parentCol === null || $childIds === []) {
			return;
		}

		try {
			$connection = $this->revisionConnection();
			if (class_exists(CycleDatabaseManager::class) && $connection instanceof CycleDatabaseManager) {
				$connection->database($this->config?->get('cycleDatabase', 'default'))
					->update($tableName, [$parentCol => $parentId])
					->where('id', 'in', new Parameter($childIds))
					->run();

				return;
			}

			/** @var PDO $connection */

			$table = $this->quoteIdentifier($connection, $tableName);
			$parentColumn = $this->quoteIdentifier($connection, $parentCol);
			$idColumn = $this->quoteIdentifier($connection, 'id');
			$placeholders = implode(', ', array_fill(0, count($childIds), '?'));
			$connection->prepare("UPDATE {$table} SET {$parentColumn} = ? WHERE {$idColumn} IN ({$placeholders})")->execute([$parentId, ...$childIds]);
		} catch (Throwable $error) {
			$this->logger?->error('Unable to link child REST API revisions.', [
				'parent' => $parentId,
				'children' => $childIds,
				'exception' => $error,
			]);
		}
	}

	/**
	 * @return CycleDatabaseManager|PDO
	 */
	private function revisionConnection(): object
	{
		$databaseName = $this->config?->get('database');
		if (! is_string($databaseName) || $databaseName === '') {
			$databaseName = null;
		}

		$connection = $this->databaseManager->getDatabaseConnection($databaseName);
		$isCycle = class_exists(CycleDatabaseManager::class) && $connection instanceof CycleDatabaseManager;
		if (! $isCycle && ! $connection instanceof PDO) {
			throw new RuntimeException('The revision database has no supported connection.');
		}

		return $connection;
	}

	private function quoteIdentifier(PDO $connection, string $identifier): string
	{
		$quote = $connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`' : '"';

		return $quote . $identifier . $quote;
	}

	private function normalizeInsertId(mixed $id): int|string|null
	{
		if (is_int($id)) {
			return $id > 0 ? $id : null;
		}

		if (is_string($id) && $id !== '' && $id !== '0') {
			return ctype_digit($id) ? (int) $id : $id;
		}

		return null;
	}
}
