<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\TenantResolverInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\BehaviorResolver;
use ON\DataIntegration\Container\DataRuntimeProvider;
use ON\DataIntegration\OperationContext;

final class TenantScoped extends Behavior
{
	public function __construct(
		private readonly TenantResolverInterface $tenants,
		private readonly DataRuntimeProvider $runtime,
	) {
	}

	public function define(CollectionInterface $collection, array $options): void
	{
		$collection->field('tenant_id', $options['type'] ?? 'int')->indexed(true);
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		$tenant = $this->tenant($user);

		return new Scope('tenant', static fn (FieldSourceInterface $row) =>
			x()->eq($row->field('tenant_id'), $tenant), required: true);
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
		$effect = $draft->get($id);
		$tenant = $this->tenant($operation->user);
		if (array_key_exists('tenant_id', $effect->values) && $effect->values['tenant_id'] !== $tenant) {
			throw new AccessDeniedException($operation->user);
		}

		if ($effect->operation === RowEffectOperation::Insert) {
			$draft->replace($id, $effect->withValue('tenant_id', $tenant));
		}
		$this->checkReferences($effect, $tenant, $operation->user);
	}

	private function checkReferences(RowEffect $effect, int|string $tenant, mixed $user): void
	{
		foreach ($effect->collection->getRelations() as $relation) {
			if (! $relation instanceof BelongsToRelation) {
				continue;
			}
			$target = $relation->getCollection();
			$keys = $relation->getInnerKeys();
			if (! BehaviorResolver::has($target, self::class) || ! array_intersect($keys, array_keys($effect->values))) {
				continue;
			}

			$query = $this->runtime->get()->query($target);
			$field = $query->field('tenant_id');
			$query->select($field)->where(x()->eq($field, $tenant));
			$values = $effect->values + ['tenant_id' => $tenant];
			foreach ($keys as $index => $key) {
				if (! array_key_exists($key, $values)) {
					throw new AccessDeniedException($user);
				}
				$value = $values[$key];
				// Graph references are stamped by their own insert or guarded by the owner check.
				if ($value === null || $value instanceof ValueRef) {
					continue 2;
				}
				$query->where(x()->eq($query->field($relation->getOuterKeys()[$index]), $value));
			}
			if ($query->fetchOne() === null) {
				throw new AccessDeniedException($user);
			}
		}
	}

	private function tenant(mixed $user): int|string
	{
		$tenant = $this->tenants->resolve($user);
		if ($tenant === null || $tenant === '') {
			throw new AccessDeniedException($user);
		}

		return $tenant;
	}
}
