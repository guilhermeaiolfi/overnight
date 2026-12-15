<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Query\Scope\ScopeSet;

/** @internal */
final readonly class FlushHooks implements FlushPlanTransformerInterface
{
	public function __construct(
		private BehaviorResolver $behaviors,
		private OperationContext $operation,
		private ScopeSet $scopes,
	) {
	}

	public function transform(FlushDraft $draft): void
	{
		// An earlier handler may have replaced or removed another entry.
		foreach (array_keys($draft->getWrites()) as $id) {
			if (! $draft->has($id)) {
				continue;
			}
			$effect = $draft->get($id);
			if ($effect->operation !== RowEffectOperation::Insert) {
				foreach ($this->scopes->forCollection($effect->collection) as $scope) {
					$effect = $effect->where($scope->condition($effect->getFieldSource()));
					$draft->replace($id, $effect);
				}
			}
			foreach ($this->behaviors->forCollection($effect->collection) as [$handler, $options]) {
				if (! $draft->has($id)) {
					break;
				}
				$handler->transform($draft, $id, $this->operation, $options);
			}
		}
	}

	public function afterCommit(FlushResult $result): void
	{
		foreach ($result->getExecutedWrites() as $write) {
			if (! $write->wasApplied()) {
				continue;
			}
			foreach ($this->behaviors->forCollection($write->collection) as [$handler, $options]) {
				$handler->afterCommit($write, $this->operation, $options);
			}
		}
	}
}
