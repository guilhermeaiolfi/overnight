<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use Closure;
use ON\Auth\Action;
use ON\Auth\Exception\AccessDeniedException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\OperationContext;
use ON\DataIntegration\RepositoryManager;
use UnitEnum;

final class SoftDeletes extends Behavior
{
	public function __construct(private readonly Clock $clock)
	{
	}

	public static function trashed(RepositoryManager $repositories, string $collection, array $fields = ['*'], mixed $user = null): array
	{
		return $repositories->perform($collection, SoftDeletePermission::ViewTrashed, $user, fields: $fields);
	}

	public static function restore(RepositoryManager $repositories, string $collection, Key|array|int|string $key, mixed $user = null): FlushResult
	{
		return $repositories->perform($collection, SoftDeletePermission::Restore, $user, key: $key);
	}

	public static function forceDelete(RepositoryManager $repositories, string $collection, Key|array|int|string $key, mixed $user = null): FlushResult
	{
		return $repositories->perform($collection, SoftDeletePermission::ForceDelete, $user, key: $key);
	}

	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		return match ($permission) {
			SoftDeletePermission::ViewTrashed => Action::List,
			SoftDeletePermission::Restore => Action::Update,
			SoftDeletePermission::ForceDelete => Action::Delete,
			default => null,
		};
	}

	public function define(CollectionInterface $collection, array $options): void
	{
		$collection->field('deleted_at', 'datetime')->nullable(true);
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('live', static fn (FieldSourceInterface $row) => x()->isNull($row->field('deleted_at')));
	}

	public function operationScope(OperationContext $operation, ScopeContext $scope, array $options): Scope
	{
		if ($operation->permission instanceof SoftDeletePermission) {
			return new Scope('trashed', static fn (FieldSourceInterface $row) => x()->isNotNull($row->field('deleted_at')));
		}

		return $this->scope($operation->user, $scope, $options);
	}

	public function handle(OperationContext $operation, Closure $next, array $options): mixed
	{
		if ($operation->permission === SoftDeletePermission::Restore) {
			$operation->data = ['deleted_at' => null];
		}

		return $next();
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
		$effect = $draft->get($id);
		$permission = $effect->collection === $operation->collection ? $operation->permission : null;
		if ($effect->operation === RowEffectOperation::Delete) {
			if ($permission !== SoftDeletePermission::ForceDelete) {
				$draft->replace($id, $effect->toUpdate(['deleted_at' => $this->clock->now()], removesRecord: true));
			}
		} elseif (array_key_exists('deleted_at', $effect->values) && $permission !== SoftDeletePermission::Restore) {
			throw new AccessDeniedException($operation->user);
		}
	}
}
