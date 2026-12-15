<?php

declare(strict_types=1);

namespace ON\RestApi\Addon;

use ArrayObject;
use Closure;
use Cycle\Database\DatabaseManager as CycleDatabaseManager;
use Cycle\Database\Injection\Parameter;
use InvalidArgumentException;
use ON\Auth\Action;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Key;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\RowEffectOperation;
use function ON\Data\Query\x;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\OperationContext;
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
 * through the standard collection Behavior pipeline (handle + afterCommit).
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

	/** @var WeakMap<OperationContext, ArrayObject<int, array{write: ExecutedWrite, options: array<string, mixed>}>> */
	private WeakMap $frames;

	public function __construct(
		protected Registry $registry,
		protected DatabaseManager $databaseManager,
		protected DataRuntime $runtime,
		protected ?LoggerInterface $logger = null,
		protected ?RestApiConfig $config = null,
	) {
		$this->frames = new WeakMap();
	}

	public function define(CollectionInterface $collection, array $options): void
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

		foreach ($this->registry->getCollections() as $collection) {
			if ($this->shouldTrack($collection->getName())) {
				$this->attachBehavior($collection, $behaviorOptions);
			}
		}
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if ($context->operation === Action::List || $context->operation === Action::Get) {
			return $next();
		}

		if (isset($this->frames[$context])) {
			return $next();
		}

		$frame = new ArrayObject();
		$this->frames[$context] = $frame;

		try {
			$result = $next();
		} finally {
			unset($this->frames[$context]);
		}

		if ($frame->count() > 0) {
			$this->flushFrame($frame->getArrayCopy(), $context, $options);
		}

		return $result;
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		if (! $write->wasApplied()) {
			return;
		}

		$table = $this->tableFrom($options);
		if ($write->collection->getName() === $table) {
			return;
		}

		if (isset($this->frames[$context])) {
			$this->frames[$context]->append(['write' => $write, 'options' => $options]);

			return;
		}

		$node = $this->buildWriteNode($write, $options);
		if ($node === null) {
			return;
		}
		if ($node['action'] === 'update' && $node['delta'] === []) {
			return;
		}

		$this->writeRevision(
			$node['collection']->getName(),
			PrimaryKey::of($node['collection'])->toUrlId($node['key']),
			$node['action'],
			$node['data'],
			$node['delta'],
			$node['options'],
		);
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
	 * @param array<string, mixed> $behaviorOptions
	 */
	private function attachBehavior(CollectionInterface $collection, array $behaviorOptions): void
	{
		$behaviors = $collection->metadata('overnight.behaviors') ?? [];
		$behaviors[static::class] = $behaviorOptions;
		$collection->metadata('overnight.behaviors', $behaviors);
	}

	/**
	 * @param list<array{write: ExecutedWrite, options: array<string, mixed>}> $entries
	 * @param array<string, mixed> $rootOptions
	 */
	private function flushFrame(array $entries, OperationContext $context, array $rootOptions): void
	{
		$nodes = [];
		foreach ($entries as $entry) {
			$node = $this->buildWriteNode($entry['write'], $entry['options']);
			if ($node !== null) {
				$nodes[] = $node;
			}
		}

		if ($nodes === []) {
			return;
		}

		$rootIndices = [];
		if ($context->key !== null) {
			$rootId = PrimaryKey::of($context->collection)->toUrlId($context->key);
			foreach ($nodes as $idx => $node) {
				if ($node['collection'] === $context->collection && PrimaryKey::of($context->collection)->toUrlId($node['key']) === $rootId) {
					$nodes[$idx]['isRoot'] = true;
					$rootIndices[] = $idx;
				}
			}

			if ($rootIndices === []) {
				$row = $this->loadCurrentRow($context->collection, $context->key);
				$syntheticIdx = count($nodes);
				$nodes[$syntheticIdx] = [
					'collection' => $context->collection,
					'key' => $context->key,
					'action' => $context->operation === Action::Delete ? 'delete' : 'update',
					'data' => $this->publicFields($context->collection, $row),
					'delta' => $context->operation === Action::Delete ? null : [],
					'currentRow' => $row ?? $context->key->getValues(),
					'previousRow' => $row ?? $context->key->getValues(),
					'options' => $rootOptions,
					'isRoot' => true,
					'synthetic' => true,
					'children' => [],
				];
				$rootIndices[] = $syntheticIdx;
			}
		} else {
			foreach ($nodes as $idx => $node) {
				if ($node['collection'] === $context->collection) {
					$nodes[$idx]['isRoot'] = true;
					$rootIndices[] = $idx;
				}
			}
		}

		$orphans = [];
		$parents = [];
		foreach ($nodes as $idx => $node) {
			if ($node['isRoot']) {
				continue;
			}

			$parentIdx = $this->findParentIndex($idx, $nodes, $parents);
			if ($parentIdx !== null) {
				$parents[$idx] = $parentIdx;
				$nodes[$parentIdx]['children'][] = $idx;
			} else {
				$orphans[] = $idx;
			}
		}

		foreach ($orphans as $idx) {
			$this->emitNode($idx, $nodes);
		}
		foreach ($rootIndices as $idx) {
			$this->emitNode($idx, $nodes);
		}
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array{
	 *     collection: CollectionInterface,
	 *     key: Key,
	 *     action: string,
	 *     data: ?array<string, mixed>,
	 *     delta: ?array<string, mixed>,
	 *     currentRow: array<string, mixed>,
	 *     previousRow: array<string, mixed>,
	 *     options: array<string, mixed>,
	 *     isRoot: bool,
	 *     synthetic: bool,
	 *     children: list<int>
	 * }|null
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
			$currentRow = array_replace($write->uniqueIdentity, $write->identity, $write->values);
			$public = $this->publicFields($collection, $currentRow);

			return [
				'collection' => $collection,
				'key' => $key,
				'action' => 'create',
				'data' => $public,
				'delta' => $public,
				'currentRow' => $currentRow,
				'previousRow' => [],
				'options' => $options,
				'isRoot' => false,
				'synthetic' => false,
				'children' => [],
			];
		}

		if ($write->removesRecord) {
			$previousRow = $write->record?->getOriginalValues() ?? ($write->identity ?: $write->uniqueIdentity);
			$snapshot = $this->publicFields($collection, $previousRow);

			return [
				'collection' => $collection,
				'key' => $key,
				'action' => 'delete',
				'data' => $snapshot,
				'delta' => null,
				'currentRow' => $previousRow,
				'previousRow' => $previousRow,
				'options' => $options,
				'isRoot' => false,
				'synthetic' => false,
				'children' => [],
			];
		}

		$previousRow = $write->record?->getOriginalValues() ?? [];
		$currentRow = array_replace($previousRow, $write->identity, $write->values);
		$publicPrev = $this->publicFields($collection, $previousRow) ?? [];
		$publicCurr = $this->publicFields($collection, $currentRow) ?? [];
		$delta = array_filter(
			$publicCurr,
			fn (mixed $value, string $field): bool => ! array_key_exists($field, $publicPrev)
				|| ! $this->sameRevisionValue($value, $publicPrev[$field]),
			ARRAY_FILTER_USE_BOTH,
		);

		return [
			'collection' => $collection,
			'key' => $key,
			'action' => 'update',
			'data' => $publicCurr,
			'delta' => $delta,
			'currentRow' => $currentRow,
			'previousRow' => $previousRow,
			'options' => $options,
			'isRoot' => false,
			'synthetic' => false,
			'children' => [],
		];
	}

	/**
	 * @param array<int, array<string, mixed>> $nodes
	 * @param array<int, int> $parents
	 */
	private function findParentIndex(int $childIdx, array $nodes, array $parents): ?int
	{
		$child = $nodes[$childIdx];
		$rootCandidate = null;

		foreach ($nodes as $parentIdx => $parent) {
			if ($parentIdx === $childIdx || $this->wouldCreateCycle($childIdx, $parentIdx, $parents)) {
				continue;
			}
			if (! $this->isParentOf($parent, $child)) {
				continue;
			}
			// Prefer immediate non-root parent (e.g. comment -> post -> user).
			if (! $parent['isRoot']) {
				return $parentIdx;
			}
			$rootCandidate ??= $parentIdx;
		}

		return $rootCandidate;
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
	 * @param array<string, mixed> $parent
	 * @param array<string, mixed> $child
	 */
	private function isParentOf(array $parent, array $child): bool
	{
		/** @var CollectionInterface $parentCollection */
		$parentCollection = $parent['collection'];
		/** @var CollectionInterface $childCollection */
		$childCollection = $child['collection'];

		foreach ($parentCollection->getRelations() as $relation) {
			if ($relation instanceof M2MRelation && $relation->getThrough()->getCollection() === $childCollection) {
				if ($this->keysMatch($parent, $relation->getInnerKeys(), $child, $relation->getThrough()->getInnerKeys())) {
					return true;
				}
			}

			if (($relation instanceof HasManyRelation || $relation instanceof HasOneRelation) && $relation->getCollection() === $childCollection) {
				if ($this->keysMatch($parent, $relation->getInnerKeys(), $child, $relation->getOuterKeys())) {
					return true;
				}
			}

			if ($relation instanceof BelongsToRelation && $relation->getCollection() === $childCollection) {
				if ($this->keysMatch($parent, $relation->getInnerKeys(), $child, $relation->getOuterKeys())) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $leftNode
	 * @param list<string> $leftFields
	 * @param array<string, mixed> $rightNode
	 * @param list<string> $rightFields
	 */
	private function keysMatch(array $leftNode, array $leftFields, array $rightNode, array $rightFields): bool
	{
		if ($leftFields === [] || count($leftFields) !== count($rightFields)) {
			return false;
		}

		$leftSources = array_filter([$leftNode['currentRow'], $leftNode['previousRow']], static fn (array $r): bool => $r !== []);
		$rightSources = array_filter([$rightNode['currentRow'], $rightNode['previousRow']], static fn (array $r): bool => $r !== []);

		foreach ($leftSources as $leftRow) {
			foreach ($rightSources as $rightRow) {
				$matched = true;
				foreach ($leftFields as $index => $leftField) {
					$rightField = $rightFields[$index];
					if (
						! array_key_exists($leftField, $leftRow)
						|| ! array_key_exists($rightField, $rightRow)
						|| $leftRow[$leftField] === null
						|| $rightRow[$rightField] === null
						|| (string) $leftRow[$leftField] !== (string) $rightRow[$rightField]
					) {
						$matched = false;

						break;
					}
				}
				if ($matched) {
					return true;
				}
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

		if ($node['synthetic'] && $childIds === []) {
			return null;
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
		$query = $this->runtime->query($collection);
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
