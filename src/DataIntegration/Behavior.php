<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use ON\Auth\Action;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use UnitEnum;

/** Handlers are shared. Keep operation state on the stack. */
abstract class Behavior
{
	public function define(CollectionInterface $collection, array $options): void
	{
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		return null;
	}

	/** Translate a permission owned by this behavior into an ordinary CRUD operation. */
	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		return null;
	}

	public function handle(OperationContext $operation, Closure $next, array $options): mixed
	{
		return $next();
	}

	public function operationScope(OperationContext $operation, ScopeContext $scope, array $options): ?Scope
	{
		return $this->scope($operation->user, $scope, $options);
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $operation, array $options): void
	{
	}
}
