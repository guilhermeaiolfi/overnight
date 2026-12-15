<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\DataIntegration\OperationContext;

interface CollectionPolicyInterface
{
	/** Return null to use the standard action rules. Unrecognized actions default to denial. */
	public function before(OperationContext $operation): ?bool;

	public function list(OperationContext $operation): bool;

	public function get(OperationContext $operation): bool;

	public function create(OperationContext $operation): bool;

	public function update(OperationContext $operation): bool;

	public function delete(OperationContext $operation): bool;

	/**
	 * List the relations whose nested action checks this authorized operation can satisfy.
	 *
	 * @return list<string>
	 */
	public function covers(OperationContext $operation): array;

	/** @return list<string> */
	public function readableFields(OperationContext $operation): array;

	/** @return list<string> */
	public function writableFields(OperationContext $operation): array;

	public function scope(mixed $user, ScopeContext $scope): ?Scope;
}
