<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use ON\Auth\Action;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Session;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\DataIntegration\Definition\Registry;
use Throwable;
use UnitEnum;

/** Handlers are shared. Keep operation state on the stack. */
abstract class RegistryBehavior
{
	public function define(Registry $registry, array $options): void
	{
	}

	public function afterDefine(Registry $registry, array $options): void
	{
	}

	public function scope(CollectionInterface $collection, mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		return null;
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
	{
		return $this->scope($context->collection, $context->user, $scope, $options);
	}

	/** Translate a permission owned by this behavior into an ordinary CRUD operation. */
	public function operationFor(CollectionInterface $collection, UnitEnum $permission, array $options): ?Action
	{
		return null;
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		return $next();
	}

	public function beforeFlush(Session $session, OperationContext $context, array $options): void
	{
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $options): void
	{
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $options): void
	{
	}
}
