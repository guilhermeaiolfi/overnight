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
use Throwable;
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

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		return $next();
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
	{
		return $this->scope($context->user, $scope, $options);
	}

	/**
	 * Runs once per participating behavior right before Session::flush(), after staged changes are synced.
	 *
	 * @param array<string, array<string, mixed>> $registrations
	 */
	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
	}

	/**
	 * Runs once per participating behavior immediately after a flush commits, receiving all executed writes
	 * and each participating collection's behavior options (keyed by collection name).
	 *
	 * @param array<string, array<string, mixed>> $registrations
	 */
	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
	}

	/**
	 * Runs once per participating behavior in reverse order when a flush fails or rolls back.
	 *
	 * @param array<string, array<string, mixed>> $registrations
	 */
	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
	{
	}
}
