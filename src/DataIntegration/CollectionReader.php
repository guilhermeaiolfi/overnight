<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use ON\Auth\Action;
use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\SelectQuery;

/**
 * Shared read lifecycle runner: PolicyGate -> AuthorizedSelection -> BehaviorResolver::run()
 * -> source-aware QueryScopePlanner -> scoped SelectQuery.
 */
final readonly class CollectionReader
{
	public function __construct(
		private DataRuntime $runtime,
		private PolicyGate $authorization,
		private PolicyResolver $policies,
		private BehaviorResolver $behaviors,
		private QueryScopePlanner $scopes,
	) {
	}

	/**
	 * Execute an authorized read operation with a recursive AuthorizedSelection and
	 * source-aware scoped SelectQuery.
	 *
	 * @template T
	 * @param Closure(SelectQuery, AuthorizedSelection, list<Scope>): T $execute
	 * @param (Closure(AuthorizedSelection, list<string>): void)|null $afterAuthorize
	 * @return T
	 */
	public function run(
		OperationContext $context,
		Closure $execute,
		bool $authorize = true,
		?Closure $afterAuthorize = null,
	): mixed {
		if ($authorize) {
			$this->authorization->authorize($context);
		}

		$selection = new AuthorizedSelection($context, $this->authorization, $this->policies, $authorize);
		if ($afterAuthorize !== null) {
			$readable = $authorize
				? $this->policies->readableFields($context)
				: $context->collection->getVisibleFields();
			$afterAuthorize($selection, $readable);
		}

		return $this->behaviors->run($context, function () use ($context, $selection, $authorize, $execute): mixed {
			$planned = $this->scopes->planForRead(
				$this->runtime->getScopes(),
				$selection->collections(),
				$context->user,
				$context,
				$authorize,
				$selection->rootReappearsInRelations(),
			);

			$query = $this->runtime->withScopes($planned['scopes'])->query($context->collection);
			foreach ($planned['rootScopes'] as $rootScope) {
				$query->where($rootScope->condition($query));
			}

			return $execute($query, $selection, $planned['relationScopes']);
		});
	}

	/**
	 * Reload a single record through a fresh ordinary Action::Get scope after a write.
	 * Returns null when the caller lacks Action::Get permission or the record is out of scope.
	 * Explicit unreadable fields still throw AccessDeniedException when Action::Get is granted.
	 *
	 * @param array<int|string, mixed> $fields
	 * @param (Closure(CollectionInterface, array<string, mixed>): array<string, mixed>)|null $mapScalars
	 * @param (Closure(object, OperationContext): void)|null $onObject
	 * @param (Closure(AuthorizedSelection, list<string>): void)|null $afterAuthorize
	 * @return array<string, mixed>|object|null
	 */
	public function reload(
		CollectionInterface $collection,
		Key $key,
		mixed $user,
		array $fields = ['*'],
		bool $authorize = true,
		?Closure $mapScalars = null,
		bool $asObject = false,
		?Closure $onObject = null,
		?Closure $afterAuthorize = null,
	): array|object|null {
		if ($authorize && ! $this->authorization->can(new OperationContext($collection, Action::Get, $user, $key))) {
			return null;
		}

		$getContext = new OperationContext($collection, Action::Get, $user, $key, fields: $fields);

		return $this->run(
			$getContext,
			static function (SelectQuery $query, AuthorizedSelection $selection, array $relationScopes) use ($collection, $key, $mapScalars, $asObject, $onObject): array|object|null {
				$selection->select($query, $relationScopes, $collection);
				$row = $query->fetchOne($key);

				return is_array($row) ? $selection->export($row, $mapScalars, $asObject, $onObject) : null;
			},
			$authorize,
			$afterAuthorize,
		);
	}
}
