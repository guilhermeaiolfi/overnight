<?php

declare(strict_types=1);

namespace ON\DataIntegration\Definition;

use InvalidArgumentException;
use ON\Auth\CollectionPolicyInterface;
use ON\Data\Definition\Collection\Collection as BaseCollection;
use ON\DataIntegration\Behavior;

class Collection extends BaseCollection
{
	/** @var class-string<CollectionPolicyInterface>|null */
	private ?string $pendingPolicy = null;

	/** @var array<string, array<string, mixed>|null> */
	private array $pendingBehaviors = [];

	public function policy(string $policy): static
	{
		if (! is_a($policy, CollectionPolicyInterface::class, true)) {
			throw new InvalidArgumentException("Invalid policy for '{$this->getName()}'.");
		}

		$this->pendingPolicy = $policy;

		return $this;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function use(string $behavior, array $options = []): static
	{
		if (trim($behavior) === '' || (class_exists($behavior) && ! is_a($behavior, Behavior::class, true))) {
			throw new InvalidArgumentException("Invalid behavior '{$behavior}' for '{$this->getName()}'.");
		}

		$this->pendingBehaviors[$behavior] = $options;

		return $this;
	}

	public function without(string $behavior): static
	{
		if (trim($behavior) === '' || (class_exists($behavior) && ! is_a($behavior, Behavior::class, true))) {
			throw new InvalidArgumentException("Invalid behavior '{$behavior}' for '{$this->getName()}'.");
		}

		$this->pendingBehaviors[$behavior] = null;

		return $this;
	}

	/**
	 * @internal
	 *
	 * @return array{policy: class-string<CollectionPolicyInterface>|null, overrides: array<string, array<string, mixed>|null>}
	 */
	public function pendingHooks(): array
	{
		return [
			'policy' => $this->pendingPolicy,
			'overrides' => $this->pendingBehaviors,
		];
	}
}
