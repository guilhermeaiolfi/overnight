<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use ON\Auth\Exception\AccessDeniedException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\OperationContext;

final class Blameable extends Behavior
{
	public function __construct(private readonly ActorId $actors)
	{
	}

	public function define(CollectionInterface $collection, array $options): void
	{
		$collection->field('created_by', $options['type'] ?? 'int')->nullable(true);
		$collection->field('updated_by', $options['type'] ?? 'int')->nullable(true);
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
		$effect = $draft->get($id);
		if ($effect->operation === RowEffectOperation::Delete) {
			return;
		}

		$actor = $this->actors->resolve($operation->user);
		$values = ['updated_by' => $actor];
		if ($effect->operation === RowEffectOperation::Insert) {
			$values['created_by'] = $actor;
		} elseif (array_key_exists('created_by', $effect->values)) {
			throw new AccessDeniedException($operation->user);
		}

		$draft->replace($id, $effect->withValues($values));
	}
}
