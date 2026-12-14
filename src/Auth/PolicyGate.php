<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Auth\Exception\AccessDeniedException;
use ON\DataIntegration\OperationContext;

/** Optional policy checks shared by repositories, pages and behaviors. */
final readonly class PolicyGate implements AuthorizationServiceInterface
{
	public function __construct(private PolicyResolver $policies)
	{
	}

	public function can(OperationContext|ResourceOperation $operation): bool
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
			$allowed = $this->delegated($operation) || $policy->{$action->value}($operation);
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
			$readable = $this->readableFields($operation);
			foreach ($operation->fields as $key => $value) {
				$name = is_int($key) ? $value : $key;
				if ($name !== '*' && ! in_array($name, $readable, true)) {
					return false;
				}
			}
		}

		return true;
	}

	public function authorize(OperationContext|ResourceOperation $operation): void
	{
		if (! $this->can($operation)) {
			throw new AccessDeniedException($operation->user);
		}
	}

	/** @return list<string> */
	public function readableFields(OperationContext $operation): array
	{
		$allowed = $this->policies->forCollection($operation->collection)?->readableFields($operation) ?? [];
		$visible = $operation->collection->getVisibleFields();
		foreach ($operation->collection->getRelations() as $relation) {
			$visible[] = $relation->getName();
		}

		return in_array('*', $allowed, true) ? $visible : array_values(array_intersect($visible, $allowed));
	}

	private function delegated(OperationContext $operation): bool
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
			&& $this->can($parent);
	}
}
