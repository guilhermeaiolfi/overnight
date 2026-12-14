<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Validation\CollectionValidator;

final readonly class ExecutedWriteValidator
{
	public function __construct(private CollectionValidator $validator)
	{
	}

	public function __invoke(FlushResult $result): void
	{
		foreach ($result->getExecutedWrites() as $write) {
			if ($write->operation === RowEffectOperation::Delete || ! $write->wasApplied()) {
				continue;
			}
			$this->validator->validate(
				$write->collection,
				$write->values,
				partial: $write->operation === RowEffectOperation::Update,
			);
		}
	}
}
