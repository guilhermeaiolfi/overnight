<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use UnitEnum;

/** The user is the application's authentication identity. Null denotes a guest. */
final class OperationContext
{
	public function __construct(
		public readonly CollectionInterface $collection,
		public readonly UnitEnum $action,
		public readonly mixed $user = null,
		public readonly ?Key $key = null,
		public array $data = [],
		public readonly array $fields = [],
		public readonly ?self $parent = null,
		public readonly ?string $relation = null,
		public readonly ?BehaviorAction $intent = null,
	) {
	}
}
