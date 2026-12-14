<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\DataIntegration\OperationContext;

/** Evaluates typed operations on behalf of an authorization service. */
final readonly class PolicyGate
{
	public function __construct(private PolicyResolver $policies)
	{
	}

	public function check(OperationContext|ResourceOperation $operation, PermissionAuthorizationInterface $authorization): bool
	{
		if ($operation instanceof ResourceOperation) {
			return $this->policies->resourcePolicy()?->can($operation) ?? false;
		}

		$policy = $this->policies->forCollection($operation->collection);
		if ($policy === null) {
			return false;
		}

		$action = $operation->action;
		$allowed = $policy->before($operation);
		if ($allowed === null && $action instanceof Action) {
			$allowed = $this->delegated($operation, $authorization) || $policy->{$action->value}($operation);
		}
		if (! $allowed) {
			return false;
		}

		if ($operation->data !== []) {
			$writable = $policy->writableFields($operation);
			if (! in_array('*', $writable, true) && array_diff(array_keys($operation->data), $writable)) {
				return false;
			}
		}

		if ($operation->fields !== []) {
			$readable = $this->policies->readableFields($operation);
			foreach ($operation->fields as $key => $value) {
				$name = is_int($key) ? $value : $key;
				if ($name !== '*' && ! in_array($name, $readable, true)) {
					return false;
				}
			}
		}

		return true;
	}

	private function delegated(OperationContext $operation, PermissionAuthorizationInterface $authorization): bool
	{
		$parent = $operation->parent;
		if ($parent === null || $operation->relation === null || $parent->user !== $operation->user) {
			return false;
		}
		$relation = $parent->collection->getRelation($operation->relation);
		if ($relation === null || $relation->getCollection() !== $operation->collection) {
			return false;
		}

		$action = match ($parent->action) {
			Action::Get, Action::List => $relation->getCardinality()->isMany() ? Action::List : Action::Get,
			Action::Create, Action::Update => Action::Create,
			default => null,
		};
		$relations = $this->policies->forCollection($parent->collection)?->delegatesRelations($parent) ?? [];

		return $operation->action === $action && in_array($operation->relation, $relations, true)
			&& $authorization->can($parent);
	}
}
