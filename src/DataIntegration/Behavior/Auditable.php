<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use InvalidArgumentException;
use ON\Auth\Action;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\ValueRef;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\Container\DataRuntimeProvider;
use ON\DataIntegration\OperationContext;
use Throwable;

final class Auditable extends Behavior
{
	private const LOG = 'audit_logs';

	public function __construct(
		private readonly DataRuntimeProvider $runtime,
		private readonly ActorId $actors,
		private readonly Clock $clock,
	) {
	}

	public function define(CollectionInterface $collection, array $options): void
	{
		if (! is_bool($options['failSilently'] ?? true)) {
			throw new InvalidArgumentException('Auditable failSilently must be a boolean.');
		}
		if ($collection->getName() === self::LOG) {
			throw new InvalidArgumentException('The audit log cannot audit itself.');
		}
		$registry = $collection->getRegistry();
		if (! $registry->hasCollection(self::LOG)) {
			$registry->collection(self::LOG)->hidden(true)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('collection', 'string')->end()
				->field('record_id', 'text')->nullable(true)->end()
				->field('action', 'string')->end()
				->field('actor_id', 'string')->nullable(true)->end()
				->field('created_at', 'datetime')->end();
		}
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
		if ($options['failSilently'] ?? true) {
			return;
		}

		$effect = $draft->get($id);
		$collection = $effect->collection;
		$identity = $effect->record?->getKey()?->getValues() ?? $effect->uniqueIdentity;
		if ($effect->record !== null && $effect->operation === RowEffectOperation::Insert && $collection->hasPrimaryKey()) {
			foreach ($collection->getPrimaryKey() as $field) {
				$identity[$field] = $effect->values[$field] ?? $effect->record->getValueRef($field);
			}
		}
		$draft->append(RowEffect::insert(
			$collection->getRegistry()->getCollection(self::LOG),
			$this->entry($effect, $identity, $operation),
			after: [$id],
		));
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $operation, array $options): void
	{
		if (! ($options['failSilently'] ?? true)) {
			return;
		}

		try {
			$this->runtime->get()->getCommandExecutor()->execute(new InsertCommand(
				$write->collection->getRegistry()->getCollection(self::LOG),
				$this->entry($write, $write->identity ?: $write->uniqueIdentity, $operation),
			));
		} catch (Throwable) {
			// The application write has committed. A failed optional log must not invite a retry.
		}
	}

	private function entry(RowEffect|ExecutedWrite $write, array $identity, OperationContext $operation): array
	{
		$action = $write->removesRecord ? 'delete' : $write->operation->value;
		if ($write->collection === $operation->collection && ! $operation->action instanceof Action) {
			$action = $operation->action->name;
		}

		return [
			'collection' => $write->collection->getName(),
			'record_id' => $this->recordId($identity),
			'action' => $action,
			'actor_id' => $this->actors->resolve($operation->user),
			'created_at' => $this->clock->now(),
		];
	}

	private function recordId(array $identity): mixed
	{
		if (count($identity) <= 1) {
			// A scalar ValueRef is resolved by the ORM after the source insert.
			return array_values($identity)[0] ?? null;
		}
		foreach ($identity as $field => $value) {
			if ($value instanceof ValueRef) {
				if (! $value->isResolved()) {
					throw new InvalidArgumentException('Strict auditing requires composite keys to be known before execution.');
				}
				$identity[$field] = $value->resolve();
			}
		}

		return json_encode($identity, JSON_THROW_ON_ERROR);
	}
}
