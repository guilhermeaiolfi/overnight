<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Auth\Exception\AccessDeniedException;
use ON\DataIntegration\OperationContext;

/** Default policy-backed service. Applications can translate their own permission names. */
class PolicyAuthorizationService extends AuthorizationService implements PermissionAuthorizationInterface
{
	public function __construct(
		private readonly PolicyGate $policies,
		private readonly ?AuthenticationServiceInterface $authentication = null,
	) {
	}

	public function can(mixed $permission): bool
	{
		if ($permission instanceof OperationContext || $permission instanceof ResourceOperation) {
			return $this->policies->check($permission, $this);
		}
		$operation = $this->resolve($permission);

		return $operation !== null && $this->can($operation);
	}

	public function authorize(mixed $permission): void
	{
		if ($this->can($permission)) {
			return;
		}

		$user = $permission instanceof OperationContext || $permission instanceof ResourceOperation
			? $permission->user
			: $this->authentication?->getIdentity();

		throw new AccessDeniedException($user);
	}

	/** Translate an application permission. Unknown permissions are denied. */
	protected function resolve(mixed $permission): OperationContext|ResourceOperation|null
	{
		return null;
	}
}
