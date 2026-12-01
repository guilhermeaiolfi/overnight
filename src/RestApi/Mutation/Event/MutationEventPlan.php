<?php

declare(strict_types=1);

namespace ON\RestApi\Mutation\Event;

use ON\RestApi\Mutation\BoundMutation;

/**
 * Ordered before/after event descriptors derived from Directus-bound mutations.
 *
 * Before: parent then children (pre-order) so nested intent is part of the parent request.
 * After: children then parent (post-order) so parent final events run after nested work.
 */
final class MutationEventPlan
{
	/**
	 * @param list<BoundMutation> $before
	 * @param list<BoundMutation> $after
	 * @param array<int, BoundMutation> $parents
	 */
	public function __construct(
		public readonly array $before,
		public readonly array $after,
		private readonly array $parents = [],
	) {
	}

	public static function fromBound(BoundMutation $root): self
	{
		$before = [];
		$parents = [];
		self::preOrder($root, $before, $parents, null);
		$after = [];
		self::postOrder($root, $after);

		return new self($before, $after, $parents);
	}

	public function parentOf(BoundMutation $mutation): ?BoundMutation
	{
		return $this->parents[spl_object_id($mutation)] ?? null;
	}

	/**
	 * @param list<BoundMutation> $ordered
	 * @param array<int, BoundMutation> $parents
	 */
	private static function preOrder(
		BoundMutation $mutation,
		array &$ordered,
		array &$parents,
		?BoundMutation $emittingParent,
	): void {
		$ordered[] = $mutation;
		if ($emittingParent !== null) {
			$parents[spl_object_id($mutation)] = $emittingParent;
		}
		$nextParent = $mutation->operation === 'reference' ? $emittingParent : $mutation;
		foreach ($mutation->related as $related) {
			self::preOrder($related, $ordered, $parents, $nextParent);
		}
	}

	/**
	 * @param list<BoundMutation> $ordered
	 */
	private static function postOrder(BoundMutation $mutation, array &$ordered): void
	{
		foreach ($mutation->related as $related) {
			self::postOrder($related, $ordered);
		}
		$ordered[] = $mutation;
	}
}
