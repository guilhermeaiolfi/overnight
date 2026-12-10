<?php

declare(strict_types=1);

namespace ON\RestApi\Repository;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use ON\Data\Mapper\Exception\ConversionException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\TransactionalCommandExecutorInterface;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\Mutation\DirectusMutationBinder;
use ON\RestApi\Mutation\Payload\DirectusPayloadParser;
use ON\RestApi\Mutation\SessionFactory;
use ON\RestApi\Support\PrimaryKey;
use Throwable;

class ItemRepository implements ItemRepositoryInterface
{
	public function __construct(
		private Registry $registry,
		private DataRuntime $runtime,
	) {
	}

	public function select(CollectionInterface|string $collection, array $fieldNames = []): SelectQuery
	{
		$collection = is_string($collection) ? $this->registry->getCollection($collection) : $collection;
		$query = $this->runtime->query($collection);
		if ($fieldNames !== []) {
			$query->select(...array_map(
				static fn (string $fieldName) => $query->field($fieldName),
				$fieldNames,
			));
		}

		return $query;
	}

	public function fetchAll(SelectQuery $query): array
	{
		return $query->fetchAll();
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		$row = $query->fetchOne();

		return is_array($row) ? $row : null;
	}

	public function findByIdentity(
		CollectionInterface $collection,
		Key|string $identity,
		string $output = PhpRepresentation::class,
	): ?array {
		$row = $this->loadByIdentity($collection, $identity);

		if ($row === null) {
			return null;
		}

		try {
			return map($row)
				->args($collection)
				->from(PhpRepresentation::class)
				->as($output)
				->to([]);
		} catch (ConversionException $e) {
			throw RestApiError::validationFailed([
				'_root' => [$e->getMessage()],
			]);
		}
	}

	public function create(CollectionInterface $collection, array $input): ?array
	{
		try {
			$sessions = new SessionFactory($this->runtime);
			$session = $sessions->create();
			$binder = new DirectusMutationBinder($this, $this->runtime, $sessions);
			$mutation = (new DirectusPayloadParser())->parse($collection, $input);
			$bound = $binder->bindCreate($session, $collection, $mutation);
			$session->sync($bound->representation);
			$session->flush();

			$representationState = $session->getRepresentations()->get($bound->representation);
			$key = null;
			if ($representationState instanceof RepresentationState) {
				$record = $representationState->getSingleRecord();
				if ($record instanceof RecordState && $record->hasKey()) {
					$key = $record->getKey();
				}
			}
			if ($key === null && $bound->identity !== null) {
				$key = $bound->identity;
			}
			if ($key === null) {
				return [];
			}

			$row = $this->loadByIdentity($collection, $key);

			return $row === null ? [] : $row;
		} catch (RestApiError $e) {
			throw $e;
		} catch (Throwable $e) {
			throw $this->convertDatabaseError($e, $collection);
		}
	}

	public function update(CollectionInterface $collection, array $criteria, array $input): ?array
	{
		try {
			if ($input === []) {
				return $this->firstByCriteria($collection, $criteria);
			}

			$fields = $collection->getFields();
			foreach ($input as $fieldName => $value) {
				$fieldName = (string) $fieldName;
				if (! $fields->has($fieldName)) {
					throw RestApiError::invalidField($fieldName);
				}
			}

			if (! $collection->hasPrimaryKey()) {
				throw RestApiError::validationFailed([
					'_root' => [sprintf("Collection '%s' has no primary key.", $collection->getName())],
				]);
			}

			$pkFields = $collection->getPrimaryKey();
			$pkQuery = $this->select($collection, $pkFields);
			$this->applyReadCriteria($pkQuery, $criteria);
			$rows = $this->fetchAll($pkQuery);
			if ($rows === []) {
				return null;
			}

			$executor = $this->runtime->getCommandExecutor();
			$apply = static function () use ($rows, $pkFields, $input, $collection, $executor): void {
				foreach ($rows as $row) {
					$identity = [];
					$changes = $input;
					foreach ($pkFields as $pkField) {
						$identity[$pkField] = $row[$pkField];
						if (array_key_exists($pkField, $changes)) {
							if ($changes[$pkField] != $identity[$pkField]) {
								throw RestApiError::identityMutationNotAllowed($pkField);
							}
							unset($changes[$pkField]);
						}
					}

					if ($changes === []) {
						continue;
					}

					$executor->execute(new UpdateCommand($collection, $identity, $changes));
				}
			};

			if ($executor instanceof TransactionalCommandExecutorInterface && $executor->isInTransaction() !== true) {
				$executor->transaction($apply);
			} else {
				$apply();
			}

			return $this->firstByCriteria($collection, $criteria);
		} catch (RestApiError $e) {
			throw $e;
		} catch (ConversionException $e) {
			throw RestApiError::validationFailed([
				'_root' => [$e->getMessage()],
			]);
		} catch (Throwable $e) {
			throw $this->convertDatabaseError($e, $collection);
		}
	}

	public function delete(CollectionInterface $collection, array $criteria): bool
	{
		try {
			if (! $collection->hasPrimaryKey()) {
				throw RestApiError::validationFailed([
					'_root' => [sprintf("Collection '%s' has no primary key.", $collection->getName())],
				]);
			}

			$pkFields = $collection->getPrimaryKey();
			$pkQuery = $this->select($collection, $pkFields);
			$this->applyReadCriteria($pkQuery, $criteria);
			$rows = $this->fetchAll($pkQuery);
			if ($rows === []) {
				return false;
			}

			$executor = $this->runtime->getCommandExecutor();
			$apply = static function () use ($rows, $pkFields, $collection, $executor): int {
				$affected = 0;
				foreach ($rows as $row) {
					$identity = [];
					foreach ($pkFields as $pkField) {
						$identity[$pkField] = $row[$pkField];
					}
					$affected += $executor->execute(new DeleteCommand($collection, $identity))->getAffectedRows();
				}

				return $affected;
			};

			$affected = $executor instanceof TransactionalCommandExecutorInterface && $executor->isInTransaction() !== true
				? $executor->transaction($apply)
				: $apply();

			return $affected > 0;
		} catch (RestApiError $e) {
			throw $e;
		} catch (Throwable $e) {
			throw $this->convertDatabaseError($e, $collection);
		}
	}

	protected function loadByIdentity(CollectionInterface $collection, Key|string $identity): ?array
	{
		$key = PrimaryKey::of($collection)->getValue($identity);
		$query = $this->select($collection, $collection->getVisibleFields());
		$this->applyReadCriteria($query, $key->getValues());
		$query->limit(1);

		return $this->fetchOne($query);
	}

	protected function firstByCriteria(CollectionInterface $collection, array $criteria): ?array
	{
		$query = $this->select($collection);
		$this->applyReadCriteria($query, $criteria);
		$query->limit(1);

		return $this->fetchOne($query);
	}

	private function applyReadCriteria(SelectQuery $query, array $criteria): void
	{
		foreach ($criteria as $fieldName => $value) {
			$field = $query->field((string) $fieldName);
			$query->where(is_array($value) ? x()->in($field, $value) : x()->eq($field, $value));
		}
	}

	protected function convertDatabaseError(Throwable $e, CollectionInterface $collection): RestApiError
	{
		return RestApiError::databaseConstraint($e, $collection)
			?? new RestApiError('Database operation failed.', 'DATABASE_ERROR', null, 500, $e);
	}
}
