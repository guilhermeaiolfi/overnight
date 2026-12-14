<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Auth\AuthorizationServiceInterface;
use ON\Auth\User\UserInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;

final readonly class QueryScopePlanner
{
	public function __construct(
		private BehaviorResolver $behaviors,
		private AuthorizationServiceInterface $authorization,
	) {
	}

	/** @param iterable<CollectionInterface> $collections */
	public function plan(ScopeSet $base, iterable $collections, ?UserInterface $user): ScopeSet
	{
		$scopes = $base;
		$seen = [];
		foreach ($collections as $collection) {
			$id = spl_object_id($collection);
			if (isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;
			foreach ($this->behaviors->forCollection($collection) as [$handler, $options]) {
				$scope = $handler->scope($user, new ScopeContext($scopes), $options);
				if ($scope !== null) {
					$scopes = $scopes->with($collection, $this->tag('scope', $scope));
				}
			}
			$scope = $this->authorization->scope($collection, $user, new ScopeContext($scopes));
			if ($scope !== null) {
				$scopes = $scopes->with($collection, $this->tag('policy', $scope));
			}
		}

		return $scopes;
	}

	private function tag(string $prefix, Scope $scope): Scope
	{
		return new Scope(
			str_starts_with($scope->name, $prefix . '.') ? $scope->name : $prefix . '.' . $scope->name,
			$scope->condition(...),
			$prefix === 'policy' || $scope->required,
			$scope->restrictsMembership,
		);
	}
}
