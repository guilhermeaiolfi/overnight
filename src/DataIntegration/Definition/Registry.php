<?php

declare(strict_types=1);

namespace ON\DataIntegration\Definition;

use InvalidArgumentException;
use ON\Auth\CollectionPolicyInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry as BaseRegistry;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\RegistryBehavior;
use Psr\Container\ContainerInterface;

class Registry extends BaseRegistry
{
	/** @var array<class-string<RegistryBehavior>, array<string, mixed>> */
	private array $pendingRegistryBehaviors = [];

	/** @var list<array{behavior: class-string<Behavior>, options: array<string, mixed>, only: list<string>, except: list<string>}> */
	private array $pendingGlobalBehaviors = [];

	/**
	 * @template T of CollectionInterface
	 * @param class-string<T>|null $class
	 * @return ($class is null ? Collection : T)
	 */
	public function collection(string $name, ?string $class = null): CollectionInterface
	{
		return parent::collection($name, $class);
	}

	/**
	 * @param array<string, mixed> $options
	 * @param list<string> $only
	 * @param list<string> $except
	 */
	public function use(string $behavior, array $options = [], array $only = [], array $except = []): static
	{
		if (is_a($behavior, RegistryBehavior::class, true)) {
			if ($only !== [] || $except !== []) {
				throw new InvalidArgumentException("RegistryBehavior '{$behavior}' does not support 'only' or 'except' filters.");
			}

			$this->pendingRegistryBehaviors[$behavior] = $options;

			return $this;
		}

		if (is_a($behavior, Behavior::class, true)) {
			$this->pendingGlobalBehaviors[] = [
				'behavior' => $behavior,
				'options' => $options,
				'only' => $only,
				'except' => $except,
			];

			return $this;
		}

		throw new InvalidArgumentException(sprintf("Invalid behavior '%s'.", $behavior));
	}

	public function without(string $behavior): static
	{
		if (! is_a($behavior, RegistryBehavior::class, true)) {
			throw new InvalidArgumentException(sprintf("Registry::without() only removes RegistryBehavior subclasses; got '%s'.", $behavior));
		}

		unset($this->pendingRegistryBehaviors[$behavior]);

		return $this;
	}

	/** @internal */
	public function compile(ContainerInterface $container): void
	{
		$compiledRegistry = [];
		do {
			$registryProgressed = false;
			foreach ($this->pendingRegistryBehaviors as $class => $options) {
				if (isset($compiledRegistry[$class])) {
					continue;
				}
				if (! array_key_exists($class, $this->pendingRegistryBehaviors)) {
					continue;
				}

				$compiledRegistry[$class] = $options;
				$registryProgressed = true;

				$handler = $container->get($class);
				if (! $handler instanceof RegistryBehavior) {
					throw new InvalidArgumentException("Invalid registry behavior '{$class}'.");
				}
				$handler->define($this, $options);
			}
		} while ($registryProgressed);

		foreach (array_keys($compiledRegistry) as $class) {
			if (! array_key_exists($class, $this->pendingRegistryBehaviors)) {
				unset($compiledRegistry[$class]);
			}
		}

		$existingRegistryBehaviors = $this->metadata('overnight.registryBehaviors');
		$mergedRegistryBehaviors = array_replace(
			is_array($existingRegistryBehaviors) ? $existingRegistryBehaviors : [],
			$compiledRegistry,
		);
		if ($mergedRegistryBehaviors !== []) {
			$this->metadata('overnight.registryBehaviors', $mergedRegistryBehaviors);
		}

		$compiledCollections = [];
		do {
			$collectionProgressed = false;
			foreach ($this->getCollections() as $name => $collection) {
				if (isset($compiledCollections[$name])) {
					continue;
				}
				$compiledCollections[$name] = true;
				$collectionProgressed = true;

				$hooks = $collection instanceof Collection
					? $collection->pendingHooks()
					: ['policy' => null, 'overrides' => []];

				if ($hooks['policy'] !== null) {
					if (! is_a($hooks['policy'], CollectionPolicyInterface::class, true)) {
						throw new InvalidArgumentException("Invalid policy for '{$name}'.");
					}
					$collection->metadata('overnight.policy', $hooks['policy']);
				}

				$existingBehaviors = $collection->metadata('overnight.behaviors');
				$merged = array_replace(
					$this->globalsFor($collection),
					is_array($existingBehaviors) ? $existingBehaviors : [],
					$hooks['overrides'],
				);
				$behaviors = array_filter($merged, static fn (?array $options): bool => $options !== null);

				if ($behaviors === []) {
					if (is_array($existingBehaviors) && $existingBehaviors !== []) {
						$collection->metadata('overnight.behaviors', []);
					}

					continue;
				}

				$collection->metadata('overnight.behaviors', $behaviors);
				foreach ($behaviors as $class => $options) {
					$handler = $container->get($class);
					if (! $handler instanceof Behavior) {
						throw new InvalidArgumentException("Invalid behavior '{$class}' for '{$name}'.");
					}
					$handler->define($collection, $options);
				}
			}
		} while ($collectionProgressed);

		foreach ($mergedRegistryBehaviors as $class => $options) {
			$handler = $container->get($class);
			if (! $handler instanceof RegistryBehavior) {
				throw new InvalidArgumentException("Invalid registry behavior '{$class}'.");
			}
			$handler->afterDefine($this, $options);
		}
	}

	protected function defaultCollectionClass(): string
	{
		return Collection::class;
	}

	/**
	 * @return array<class-string<Behavior>, array<string, mixed>>
	 */
	private function globalsFor(CollectionInterface $collection): array
	{
		if ($collection->isHidden() || $collection->metadata('autoGeneratedPivot')) {
			return [];
		}

		$name = $collection->getName();
		$globals = [];
		foreach ($this->pendingGlobalBehaviors as $rule) {
			if (($rule['only'] === [] || in_array($name, $rule['only'], true))
				&& ! in_array($name, $rule['except'], true)) {
				$globals[$rule['behavior']] = $rule['options'];
			}
		}

		return $globals;
	}
}
