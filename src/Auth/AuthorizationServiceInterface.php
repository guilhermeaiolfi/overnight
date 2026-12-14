<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Auth\User\UserInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\DataIntegration\OperationContext;

interface AuthorizationServiceInterface
{
	public function allows(OperationContext $operation): bool;

	public function authorize(OperationContext $operation): void;

	/** @return list<string> */
	public function readableFields(OperationContext $operation): array;

	public function scope(CollectionInterface $collection, ?UserInterface $user, ScopeContext $scope): ?Scope;
}
