<?php

declare(strict_types=1);

namespace ON\RestApi\Addon;

use Cycle\Database\DatabaseManager as CycleDatabaseManager;
use Cycle\Database\Injection\Parameter;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use ON\DB\DatabaseManager;
use ON\RestApi\Event\AuthState;
use ON\RestApi\Event\ItemCreated;
use ON\RestApi\Event\ItemDeleted;
use ON\RestApi\Event\ItemUpdated;
use ON\RestApi\Event\ItemUpdating;
use ON\RestApi\Hook\RestHooks;
use ON\RestApi\Mutation\JunctionChange;
use ON\RestApi\Mutation\MutationStateInterface;
use ON\RestApi\Repository\ItemRepositoryInterface;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\PrimaryKey;
use PDO;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Tracks create/update/delete operations in a Directus-style revisions table.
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
class RevisionAddon implements RestApiAddonInterface
{
	private const PREVIOUS_ROW = self::class . '.previousRow';
	private const CHILD_REVISION_IDS = self::class . '.childRevisionIds';

	protected string $table = 'revisions';
	protected ?array $collections = null;
	protected ?string $parentColumn = 'parent';

	public function __construct(
		protected Registry $registry,
		protected DatabaseManager $databaseManager,
		protected ItemRepositoryInterface $items,
		protected ?LoggerInterface $logger = null,
		protected ?RestApiConfig $config = null,
	) {
	}

	public function register(array $options = []): void
	{
		$table = $options['table'] ?? 'revisions';
		if (! is_string($table) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table) !== 1) {
			throw new InvalidArgumentException('Revision table must be a single SQL identifier.');
		}

		if (array_key_exists('parentColumn', $options)) {
			$parentColumn = $options['parentColumn'];
			if ($parentColumn !== null && (! is_string($parentColumn) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $parentColumn) !== 1)) {
				throw new InvalidArgumentException('Revision parent column must be a single SQL identifier.');
			}
			$this->parentColumn = $parentColumn;
		} else {
			$this->parentColumn = 'parent';
		}

		$this->table = $table;
		$this->collections = $options['collections'] ?? null;

		foreach ($this->registry->getCollections() as $collection) {
			if ($this->shouldTrack($collection->getName())) {
				$this->registerCollectionHooks($collection);
			}
		}
	}

	public function onItemCreate(ItemCreated $event): void
	{
		$collection = $event->getCollection();
		$state = $event->getState();
		$current = $this->publicFields($collection, $state->getRow() ?? $state->getData());
		$childIds = $this->collectChildRevisionIds($state);
		$revisionId = $this->record($collection, $state->getKey(), 'create', $current, $current);
		$this->finalizeRevision($event, $revisionId, $childIds);
	}

	public function capturePreviousRow(ItemUpdating $event): void
	{
		if ($event->getAuthState() !== AuthState::Allowed || $event->isDefaultPrevented()) {
			return;
		}

		$state = $event->getState();
		$row = $state->getRow() ?? $this->items->findByIdentity($event->getCollection(), $event->getKey());
		$state->setMetadata(self::PREVIOUS_ROW, $this->publicFields($event->getCollection(), $row));
	}

	public function onItemUpdate(ItemUpdated $event): void
	{
		$collection = $event->getCollection();
		$state = $event->getState();
		$previous = $state->getMetadata(self::PREVIOUS_ROW);
		$current = $this->publicFields($collection, $state->getRow() ?? $state->getData());
		$delta = array_filter(
			$current ?? [],
			fn (mixed $value, string $field): bool => ! array_key_exists($field, $previous ?? [])
				|| ! $this->sameRevisionValue($value, $previous[$field]),
			ARRAY_FILTER_USE_BOTH,
		);
		$childIds = $this->collectChildRevisionIds($state);
		if ($delta === [] && $childIds === []) {
			return;
		}

		$revisionId = $this->record($collection, $state->getKey(), 'update', $current, $delta);
		$this->finalizeRevision($event, $revisionId, $childIds);
	}

	public function onItemDelete(ItemDeleted $event): void
	{
		if (! $event->getResult()) {
			return;
		}

		$collection = $event->getCollection();
		$state = $event->getState();
		$snapshot = $this->publicFields($collection, $event->getRow());
		$childIds = $this->collectChildRevisionIds($state);
		$revisionId = $this->record($collection, $event->getKey(), 'delete', $snapshot, null);
		$this->finalizeRevision($event, $revisionId, $childIds);
	}

	/**
	 * @return list<int|string>
	 */
	private function collectChildRevisionIds(MutationStateInterface $state): array
	{
		$childIds = $state->getMetadata(self::CHILD_REVISION_IDS, []);
		$junctions = $state->getMetadata(JunctionChange::METADATA_KEY, []);

		foreach ($junctions as $change) {
			if (! $change instanceof JunctionChange || $change->collection->getName() === $this->table) {
				continue;
			}

			$public = $this->publicFields($change->collection, $change->values);
			$delta = $change->operation === 'create' ? $public : null;
			$revisionId = $this->writeRevision(
				$change->collection->getName(),
				PrimaryKey::of($change->collection)->toUrlId($change->key),
				$change->operation,
				$public,
				$delta,
			);
			if ($revisionId !== null) {
				$childIds[] = $revisionId;
			}
		}

		return $childIds;
	}

	/**
	 * @param list<int|string> $childIds
	 */
	private function finalizeRevision(
		ItemCreated|ItemDeleted $event,
		int|string|null $revisionId,
		array $childIds,
	): void {
		if ($revisionId === null) {
			return;
		}

		if ($childIds !== []) {
			$this->linkChildRevisions($childIds, $revisionId);
		}

		if (! $event->isRoot()) {
			$parentState = $event->getParentState() ?? $event->getRootState();
			$existing = $parentState->getMetadata(self::CHILD_REVISION_IDS, []);
			$existing[] = $revisionId;
			$parentState->setMetadata(self::CHILD_REVISION_IDS, $existing);
		}
	}

	private function sameRevisionValue(mixed $current, mixed $previous): bool
	{
		if (is_object($current) && is_object($previous)) {
			return $current == $previous;
		}

		return $current === $previous;
	}

	protected function registerCollectionHooks(CollectionInterface $collection): void
	{
		RestHooks::for($collection)
			->on('create.after', [$this, 'onItemCreate'])
			->on('update.before', [$this, 'capturePreviousRow'], PHP_INT_MIN)
			->on('update.after', [$this, 'onItemUpdate'])
			->on('delete.after', [$this, 'onItemDelete']);
	}

	private function record(
		CollectionInterface $collection,
		?Key $key,
		string $action,
		?array $data,
		?array $delta,
	): int|string|null {
		if ($key === null || ! $this->shouldTrack($collection->getName())) {
			return null;
		}

		return $this->writeRevision(
			$collection->getName(),
			PrimaryKey::of($collection)->toUrlId($key),
			$action,
			$this->publicFields($collection, $data),
			$this->publicFields($collection, $delta),
		);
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

	protected function writeRevision(
		string $collectionName,
		string $itemId,
		string $action,
		?array $data,
		?array $delta
	): int|string|null {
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
			if ($this->parentColumn !== null) {
				$values[$this->parentColumn] = null;
			}

			if (class_exists(CycleDatabaseManager::class) && $connection instanceof CycleDatabaseManager) {
				$id = $connection->database($this->config?->get('cycleDatabase', 'default'))
					->insert($this->table)
					->values($values)
					->run();

				return $this->normalizeInsertId($id);
			}

			/** @var PDO $connection */

			$table = $this->quoteIdentifier($connection, $this->table);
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
	 */
	private function linkChildRevisions(array $childIds, int|string $parentId): void
	{
		if ($this->parentColumn === null || $childIds === []) {
			return;
		}

		try {
			$connection = $this->revisionConnection();
			if (class_exists(CycleDatabaseManager::class) && $connection instanceof CycleDatabaseManager) {
				$connection->database($this->config?->get('cycleDatabase', 'default'))
					->update($this->table, [$this->parentColumn => $parentId])
					->where('id', 'in', new Parameter($childIds))
					->run();

				return;
			}

			/** @var PDO $connection */

			$table = $this->quoteIdentifier($connection, $this->table);
			$parentColumn = $this->quoteIdentifier($connection, $this->parentColumn);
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
