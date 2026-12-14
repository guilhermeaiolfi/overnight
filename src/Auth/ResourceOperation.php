<?php

declare(strict_types=1);

namespace ON\Auth;

use InvalidArgumentException;
use ON\Auth\User\UserInterface;
use UnitEnum;

final readonly class ResourceOperation
{
	public function __construct(
		public string $resource,
		public string|UnitEnum $action,
		public ?UserInterface $user = null,
	) {
		if (trim($resource) === '' || (is_string($action) && trim($action) === '')) {
			throw new InvalidArgumentException('Resource and action names must be non-empty.');
		}
	}
}
