<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Auth\Action;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use UnitEnum;

/** The user is the application's authentication identity. Null denotes a guest. */
final class OperationContext
{
	/** Execution only. Policies authorize $action, including when a behavior supplies the CRUD operation. */
	public readonly ?Action $crudAction;

	public function __construct(
		public readonly CollectionInterface $collection,
		public readonly UnitEnum $action,
		public readonly mixed $user = null,
		public readonly ?Key $key = null,
		public array $data = [],
		public readonly array $fields = [],
		public readonly ?self $parent = null,
		public readonly ?string $relation = null,
		?Action $crudAction = null,
	) {
		$this->crudAction = $action instanceof Action ? $action : $crudAction;
	}
}
