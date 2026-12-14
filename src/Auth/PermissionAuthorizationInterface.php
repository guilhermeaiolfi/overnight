<?php

declare(strict_types=1);

namespace ON\Auth;

/** Applications choose their permission vocabulary and decision mechanism. */
interface PermissionAuthorizationInterface extends AuthorizationServiceInterface
{
	public function can(mixed $permission): bool;

	public function authorize(mixed $permission): void;
}
