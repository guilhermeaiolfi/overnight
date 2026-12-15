<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use ON\Auth\CollectionPolicyInterface;

final class CollectionHooks
{
	/** @var array<class-string<Behavior>, array|null> */
	private array $overrides = [];

	/** @var class-string<CollectionPolicyInterface>|null */
	private ?string $policy = null;

	/** @param class-string<Behavior> $behavior */
	public function use(string $behavior, array $options = []): self
	{
		$this->overrides[$behavior] = $options;

		return $this;
	}

	/** @param class-string<Behavior> $behavior */
	public function without(string $behavior): self
	{
		$this->overrides[$behavior] = null;

		return $this;
	}

	/** @param class-string<CollectionPolicyInterface> $policy */
	public function policy(string $policy): self
	{
		$this->policy = $policy;

		return $this;
	}

	/** @internal */
	public function specifications(array $globals): array
	{
		return [
			'policy' => $this->policy,
			'behaviors' => array_filter(array_replace($globals, $this->overrides), static fn ($options) => $options !== null),
		];
	}
}
