<?php

declare(strict_types=1);

namespace ON\GraphQL;

use Closure;
use GraphQL\Type\Definition\Type;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Runtime registry mapping stable string identifiers in cacheable definition metadata
 * (`gql::type`, `gql::inputType`, `gql::resolver`, `gql::resolver::*`) to GraphQL types
 * and custom resolver callables.
 */
final class GraphQLOverrides
{
	/** @var array<string, Type|Closure(): mixed> */
	private array $types = [];

	/** @var array<string, Closure> */
	private array $resolvers = [];

	private int $version = 0;

	/**
	 * @param array<string, Type|callable(): Type> $types
	 * @param array<string, callable> $resolvers
	 */
	public function __construct(
		array $types = [],
		array $resolvers = [],
	) {
		foreach ($types as $id => $type) {
			$this->registerType($id, $type);
		}

		foreach ($resolvers as $id => $resolver) {
			$this->registerResolver($id, $resolver);
		}
	}

	/**
	 * @param Type|callable(): Type $type
	 */
	public function registerType(string $id, Type|callable $type): self
	{
		$this->assertValidId($id, 'type');

		$this->types[$id] = $type instanceof Type ? $type : Closure::fromCallable($type);
		$this->version++;

		return $this;
	}

	public function registerResolver(string $id, callable $resolver): self
	{
		$this->assertValidId($id, 'resolver');

		$this->resolvers[$id] = Closure::fromCallable($resolver);
		$this->version++;

		return $this;
	}

	public function hasType(string $id): bool
	{
		return isset($this->types[$id]);
	}

	public function getType(string $id): Type
	{
		if (! isset($this->types[$id])) {
			throw new InvalidArgumentException("GraphQL type override '{$id}' is not registered.");
		}

		$entry = $this->types[$id];
		if ($entry instanceof Type) {
			return $entry;
		}

		$resolved = $entry();
		if (! $resolved instanceof Type) {
			throw new UnexpectedValueException(
				"GraphQL type factory for override '{$id}' must return an instance of " . Type::class . ', got ' . get_debug_type($resolved) . '.'
			);
		}

		return $this->types[$id] = $resolved;
	}

	public function hasResolver(string $id): bool
	{
		return isset($this->resolvers[$id]);
	}

	public function getResolver(string $id): Closure
	{
		if (! isset($this->resolvers[$id])) {
			throw new InvalidArgumentException("GraphQL resolver override '{$id}' is not registered.");
		}

		return $this->resolvers[$id];
	}

	public function merge(self $other): self
	{
		if ($other->types === [] && $other->resolvers === []) {
			return $this;
		}

		$this->types = array_replace($this->types, $other->types);
		$this->resolvers = array_replace($this->resolvers, $other->resolvers);
		$this->version++;

		return $this;
	}

	public function getVersion(): int
	{
		return $this->version;
	}

	public static function parseMetadataId(mixed $value, string $metadataKey, string $target): ?string
	{
		if ($value === null) {
			return null;
		}

		if (! is_string($value) || trim($value) === '' || $value !== trim($value)) {
			throw new InvalidArgumentException(sprintf(
				"GraphQL metadata '%s' on %s must be a non-empty string override identifier, got %s.",
				$metadataKey,
				$target,
				get_debug_type($value),
			));
		}

		return $value;
	}

	private function assertValidId(string $id, string $kind): void
	{
		if (trim($id) === '' || $id !== trim($id)) {
			throw new InvalidArgumentException("GraphQL {$kind} override identifier must be a non-empty trimmed string.");
		}
	}
}
