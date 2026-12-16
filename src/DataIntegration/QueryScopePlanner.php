<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Auth\PolicyResolver;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;

final readonly class QueryScopePlanner
{
	public function __construct(
		private BehaviorResolver $behaviors,
		private PolicyResolver $policies,
	) {
	}

	/** @param iterable<CollectionInterface> $collections */
	public function plan(
		ScopeSet $base,
		iterable $collections,
		mixed $user,
		?OperationContext $context = null,
		bool $includePolicies = true,
	): ScopeSet {
		$scopes = $base;
		$seen = [];
		foreach ($collections as $collection) {
			$id = spl_object_id($collection);
			if (isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;
			foreach ($this->behaviors->forRegistry($collection->getRegistry()) as [$handler, $options]) {
				$scopeContext = new ScopeContext($scopes);
				$scope = $context?->collection === $collection
					? $handler->operationScope($context, $scopeContext, $options)
					: $handler->scope($collection, $user, $scopeContext, $options);
				if ($scope !== null) {
					$scopes = $scopes->with($collection, $this->tag('scope', $scope));
				}
			}
			foreach ($this->behaviors->forCollection($collection) as [$handler, $options]) {
				$scopeContext = new ScopeContext($scopes);
				$scope = $context?->collection === $collection
					? $handler->operationScope($context, $scopeContext, $options)
					: $handler->scope($user, $scopeContext, $options);
				if ($scope !== null) {
					$scopes = $scopes->with($collection, $this->tag('scope', $scope));
				}
			}
			if (! $includePolicies) {
				continue;
			}
			$scope = $this->policies->forCollection($collection)?->scope($user, new ScopeContext($scopes));
			if ($scope !== null) {
				$scopes = $scopes->with($collection, $this->tag('policy', $scope));
			}
		}

		return $scopes;
	}

	/**
	 * Plan read scopes, splitting conflicting root vs nested-relation behavior scopes
	 * when a custom-permission root collection also appears as a nested relation target.
	 *
	 * @param iterable<CollectionInterface> $collections
	 * @return array{scopes: ScopeSet, rootScopes: list<Scope>, relationScopes: list<Scope>}
	 */
	public function planForRead(
		ScopeSet $base,
		iterable $collections,
		mixed $user,
		OperationContext $context,
		bool $includePolicies = true,
		bool $rootReappearsInRelations = false,
	): array {
		if (! $rootReappearsInRelations || $context->permission === $context->operation) {
			return [
				'scopes' => $this->plan($base, $collections, $user, $context, $includePolicies),
				'rootScopes' => [],
				'relationScopes' => [],
			];
		}

		$scopes = $base;
		$rootScopes = [];
		$relationScopes = [];
		$seen = [];

		foreach ($collections as $collection) {
			$id = spl_object_id($collection);
			if (isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;

			foreach ($this->behaviors->forRegistry($collection->getRegistry()) as [$handler, $options]) {
				$scopeContext = new ScopeContext($scopes);
				if ($collection !== $context->collection) {
					$scope = $handler->scope($collection, $user, $scopeContext, $options);
					if ($scope !== null) {
						$scopes = $scopes->with($collection, $this->tag('scope', $scope));
					}

					continue;
				}

				$scopes = $this->applySplitScopes(
					$scopes,
					$collection,
					$handler->operationScope($context, $scopeContext, $options),
					$handler->scope($collection, $user, $scopeContext, $options),
					$rootScopes,
					$relationScopes,
				);
			}

			foreach ($this->behaviors->forCollection($collection) as [$handler, $options]) {
				$scopeContext = new ScopeContext($scopes);
				if ($collection !== $context->collection) {
					$scope = $handler->scope($user, $scopeContext, $options);
					if ($scope !== null) {
						$scopes = $scopes->with($collection, $this->tag('scope', $scope));
					}

					continue;
				}

				$scopes = $this->applySplitScopes(
					$scopes,
					$collection,
					$handler->operationScope($context, $scopeContext, $options),
					$handler->scope($user, $scopeContext, $options),
					$rootScopes,
					$relationScopes,
				);
			}

			if (! $includePolicies) {
				continue;
			}
			$scope = $this->policies->forCollection($collection)?->scope($user, new ScopeContext($scopes));
			if ($scope !== null) {
				$scopes = $scopes->with($collection, $this->tag('policy', $scope));
			}
		}

		return [
			'scopes' => $scopes,
			'rootScopes' => $rootScopes,
			'relationScopes' => $relationScopes,
		];
	}

	/**
	 * @param list<Scope> $rootScopes
	 * @param list<Scope> $relationScopes
	 */
	private function applySplitScopes(
		ScopeSet $scopes,
		CollectionInterface $collection,
		?Scope $rootScope,
		?Scope $childScope,
		array &$rootScopes,
		array &$relationScopes,
	): ScopeSet {
		if ($rootScope !== null && $childScope !== null && $rootScope->name === $childScope->name) {
			return $scopes->with($collection, $this->tag('scope', $rootScope));
		}

		if ($rootScope !== null) {
			$rootScopes[] = $this->tag('scope', $rootScope);
		}
		if ($childScope !== null) {
			$relationScopes[] = $this->tag('scope', $childScope);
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
