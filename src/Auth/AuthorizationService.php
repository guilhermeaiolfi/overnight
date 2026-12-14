<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\User\UserInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\DataIntegration\OperationContext;
use Psr\Container\ContainerInterface;

final readonly class AuthorizationService implements AuthorizationServiceInterface
{
	public function __construct(private ContainerInterface $container)
	{
	}

	public function allows(OperationContext $operation): bool
	{
		$policy = $this->policy($operation->collection);
		if ($policy === null) {
			return false;
		}

		$allowed = $policy->before($operation)
			?? ($this->delegated($operation) || $policy->{$operation->action->value}($operation));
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

	public function authorize(OperationContext $operation): void
	{
		if (! $this->allows($operation)) {
			throw new AccessDeniedException($operation->user);
		}
	}

	public function readableFields(OperationContext $operation): array
	{
		$allowed = $this->policy($operation->collection)?->readableFields($operation) ?? [];
		$visible = $operation->collection->getVisibleFields();
		foreach ($operation->collection->getRelations() as $relation) {
			$visible[] = $relation->getName();
		}

		return in_array('*', $allowed, true) ? $visible : array_values(array_intersect($visible, $allowed));
	}

	public function scope(CollectionInterface $collection, ?UserInterface $user, ScopeContext $scope): ?Scope
	{
		return $this->policy($collection)?->scope($user, $scope);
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
		$relations = $this->policy($parent->collection)?->delegatesRelations($parent) ?? [];

		return $operation->action === $action && in_array($operation->relation, $relations, true)
			&& $this->allows($parent);
	}

	private function policy(CollectionInterface $collection): ?CollectionPolicyInterface
	{
		$class = $collection->metadata('overnight.policy');

		return $class === null ? null : $this->container->get($class);
	}
}
