<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use ON\Auth\User\UserInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;

/** Handlers are shared. Keep operation state on the stack. */
abstract class Behavior
{
	public function define(CollectionInterface $collection, array $options): void
	{
	}

	public function scope(?UserInterface $user, ScopeContext $scope, array $options): ?Scope
	{
		return null;
	}

	public function handle(OperationContext $operation, Closure $next, array $options): mixed
	{
		return $next();
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
	}
}
