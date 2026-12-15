<?php

declare(strict_types=1);

namespace ON\GraphQL;

use ON\Data\Definition\Registry;
use ON\GraphQL\DataLoader\GenericDataLoader;
use Psr\Http\Message\ServerRequestInterface;

class GraphQLContext
{
	private ?GenericDataLoader $dataLoader = null;

	public function __construct(
		protected ServerRequestInterface $request,
		protected array $attributes = [],
		protected mixed $user = null,
	) {
	}

	public function getRequest(): ServerRequestInterface
	{
		return $this->request;
	}

	public function getUser(): mixed
	{
		if ($this->user !== null) {
			return $this->user;
		}

		return $this->attributes['user'] ?? null;
	}

	public function get(string $key, mixed $default = null): mixed
	{
		return $this->attributes[$key] ?? $this->request->getAttribute($key, $default);
	}

	public function set(string $key, mixed $value): void
	{
		$this->attributes[$key] = $value;
	}

	public function has(string $key): bool
	{
		return isset($this->attributes[$key]) || $this->request->getAttribute($key) !== null;
	}

	public function getDataLoader(Registry $registry): GenericDataLoader
	{
		return $this->dataLoader ??= new GenericDataLoader($registry);
	}

	public function clearDataLoaderResults(): void
	{
		$this->dataLoader?->clearResults();
	}

	public function clearDataLoader(): void
	{
		$this->dataLoader?->clear();
	}
}
