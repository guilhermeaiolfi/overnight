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
	/** The CRUD operation, or null for a standalone permission check. */
	public readonly ?Action $operation;

	public readonly UnitEnum $permission;

	/** @deprecated Use $permission. Existing policies must still see the permission they authorize. */
	public readonly UnitEnum $action;

	public function __construct(
		public readonly CollectionInterface $collection,
		UnitEnum $action,
		public readonly mixed $user = null,
		public readonly ?Key $key = null,
		public array $data = [],
		public readonly array $fields = [],
		public readonly ?self $parent = null,
		public readonly ?string $relation = null,
		?UnitEnum $permission = null,
	) {
		$this->operation = $action instanceof Action ? $action : null;
		$this->permission = $permission ?? $action;
		$this->action = $this->permission;
	}
}
