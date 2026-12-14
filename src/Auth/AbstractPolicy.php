<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Auth\User\UserInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\DataIntegration\OperationContext;

abstract class AbstractPolicy implements CollectionPolicyInterface
{
	public function before(OperationContext $operation): ?bool
	{
		return null;
	}

	public function list(OperationContext $operation): bool
	{
		return false;
	}

	public function get(OperationContext $operation): bool
	{
		return false;
	}

	public function create(OperationContext $operation): bool
	{
		return false;
	}

	public function update(OperationContext $operation): bool
	{
		return false;
	}

	public function delete(OperationContext $operation): bool
	{
		return false;
	}

	public function restore(OperationContext $operation): bool
	{
		return false;
	}

	public function forceDelete(OperationContext $operation): bool
	{
		return false;
	}

	public function viewTrashed(OperationContext $operation): bool
	{
		return false;
	}

	/** @return list<string> */
	public function delegatesRelations(OperationContext $operation): array
	{
		return [];
	}

	/** @return list<string> */
	public function readableFields(OperationContext $operation): array
	{
		return ['*'];
	}

	/** @return list<string> */
	public function writableFields(OperationContext $operation): array
	{
		return ['*'];
	}

	public function scope(?UserInterface $user, ScopeContext $scope): ?Scope
	{
		return null;
	}
}
