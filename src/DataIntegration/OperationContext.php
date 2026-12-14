<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Auth\Action;
use ON\Auth\User\UserInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;

final class OperationContext
{
	public function __construct(
		public readonly CollectionInterface $collection,
		public readonly Action $action,
		public readonly ?UserInterface $user = null,
		public readonly ?Key $key = null,
		public array $data = [],
		public readonly array $fields = [],
		public readonly ?self $parent = null,
		public readonly ?string $relation = null,
	) {
	}
}
