<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use ON\Auth\Exception\AccessDeniedException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\OperationContext;

final class Timestamps extends Behavior
{
	public function __construct(private readonly Clock $clock)
	{
	}

	public function define(CollectionInterface $collection, array $options): void
	{
		$collection->field('created_at', 'datetime');
		$collection->field('updated_at', 'datetime');
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
		$effect = $draft->get($id);
		if ($effect->operation === RowEffectOperation::Delete) {
			return;
		}

		$now = $this->clock->now();
		$values = ['updated_at' => $now];
		if ($effect->operation === RowEffectOperation::Insert) {
			$values['created_at'] = $now;
		} elseif (array_key_exists('created_at', $effect->values)) {
			throw new AccessDeniedException($operation->user);
		}

		$draft->replace($id, $effect->withValues($values));
	}
}
