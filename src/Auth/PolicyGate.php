<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Auth\Exception\AccessDeniedException;
use ON\DataIntegration\OperationContext;

/** Evaluates the registered policy for a collection operation. */
final readonly class PolicyGate
{
	public function __construct(private PolicyResolver $policies)
	{
	}

	public function authorize(OperationContext $operation): void
	{
		if (! $this->can($operation)) {
			throw new AccessDeniedException($operation->user);
		}
	}

	public function can(OperationContext $operation): bool
	{
		$policy = $this->policies->forCollection($operation->collection);
		if ($policy === null) {
			return false;
		}

		$permission = $operation->permission;
		$allowed = $policy->before($operation);
		if ($allowed === null && $permission instanceof Action) {
			$allowed = $this->isCoveredByParent($operation) || $policy->{$permission->value}($operation);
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

	private function isCoveredByParent(OperationContext $operation): bool
	{
		$parent = $operation->parent;
		if ($parent === null || $operation->relation === null || $parent->user !== $operation->user) {
			return false;
		}
		$relation = $parent->collection->getRelation($operation->relation);
		if ($relation === null || $relation->getCollection() !== $operation->collection) {
			return false;
		}

		$action = match ($parent->operation) {
			Action::Get, Action::List => $relation->getCardinality()->isMany() ? Action::List : Action::Get,
			Action::Create, Action::Update => Action::Create,
			default => null,
		};
		$relations = $this->policies->forCollection($parent->collection)?->covers($parent) ?? [];

		return $operation->permission === $action && in_array($operation->relation, $relations, true)
			&& $this->can($parent);
	}
}
