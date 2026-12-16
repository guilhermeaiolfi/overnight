<?php

declare(strict_types=1);

namespace ON\GraphQL;

use GraphQL\Type\Definition\Type;
use InvalidArgumentException;
use ON\Auth\AuthenticationServiceInterface;
use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Registry;
use ON\DataIntegration\BehaviorResolver;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DataIntegration\QueryScopePlanner;
use ON\Event\EventsExtension;
use ON\Extension\AbstractExtension;
use ON\GraphQL\Middleware\GraphQLMiddleware;
use ON\GraphQL\Resolver\GraphQLResolverInterface;
use ON\GraphQL\Resolver\SqlResolver;
use ON\Init\Attribute\On;
use ON\Middleware\Init\Event\PipelineReadyEvent;
use ON\RateLimit\Middleware\RateLimitMiddleware;
use ON\RateLimit\RateLimiterInterface;
use ON\Validation\CollectionValidator;
use Psr\Container\ContainerInterface;
use UnexpectedValueException;
use UnitEnum;

class GraphQLExtension extends AbstractExtension
{
	public const ID = 'graphql';

	private ?GraphQLOverrides $overrides = null;

	private function overrides(): GraphQLOverrides
	{
		return $this->overrides ??= new GraphQLOverrides();
	}

	/**
	 * @param Type|callable(): Type $type
	 */
	public function registerType(string $id, Type|callable $type): self
	{
		$this->overrides()->registerType($id, $type);

		return $this;
	}

	public function registerResolver(string $id, callable $resolver): self
	{
		$this->overrides()->registerResolver($id, $resolver);

		return $this;
	}

	#[On(optional: true)]
	public function onPipelineReady(PipelineReadyEvent $event): void
	{
		if (! ($this->options['enabled'] ?? true)) {
			return;
		}

		$container = $event->container;

		$path = $this->options['path'] ?? '/graphql';
		$debug = $this->app->isDebug();
		$allowIntrospection = $this->options['introspection'] ?? $debug;
		$maxDepth = $this->options['maxDepth'] ?? 10;
		$maxComplexity = $this->options['maxComplexity'] ?? 100;
		$maxBatchSize = (int) ($this->options['maxBatchSize'] ?? 10);
		$maxMultipartPathDepth = (int) ($this->options['maxMultipartPathDepth'] ?? 10);
		/** @var array<string, UnitEnum> $permissionOperations */
		$permissionOperations = is_array($this->options['permissionOperations'] ?? null)
			? $this->options['permissionOperations']
			: [];

		$resolver = $this->buildResolver($container);
		$overrides = $this->buildOverrides($container);
		$eventsExt = $this->app->ext(EventsExtension::class);
		$registry = $container->get(Registry::class);
		$authorization = $container->get(PolicyGate::class);
		$policies = $container->get(PolicyResolver::class);
		$behaviors = $container->get(BehaviorResolver::class);

		$generator = $debug
			? new GraphQLRegistryGenerator($registry, $resolver, $authorization, $policies, $behaviors, $permissionOperations, $overrides)
			: new CachedGraphQLRegistryGenerator($registry, $resolver, $authorization, $policies, $behaviors, $permissionOperations, $overrides);
		$schema = $generator->generate();

		// Wire up per-request cleanup via event
		if ($resolver !== null) {
			$eventsExt->registerListener('graphql.query.complete', function () use ($resolver) {
				$resolver->clearCache();
			});
		}

		$auth = $container->has(AuthenticationServiceInterface::class)
			? $container->get(AuthenticationServiceInterface::class)
			: null;

		$middleware = new GraphQLMiddleware(
			$schema,
			$debug,
			$allowIntrospection,
			$maxDepth,
			$maxComplexity,
			$eventsExt->eventDispatcher,
			$maxBatchSize,
			$maxMultipartPathDepth,
			$auth,
		);

		// Add rate limiting if the extension is installed
		if ($this->app->hasExtension('ratelimit')) {
			$rateLimiter = $container->get(RateLimiterInterface::class);
			$maxRequests = $this->options['rateLimit'] ?? 60;
			$windowSeconds = $this->options['rateLimitWindow'] ?? 60;

			$event->pipeline->pipe($path, new RateLimitMiddleware(
				$rateLimiter,
				$maxRequests,
				$windowSeconds
			), 11); // higher priority = runs before GraphQL middleware (priority 10)
		}

		$event->pipeline->pipe($path, $middleware, 10);
	}

	protected function buildResolver(ContainerInterface $container): ?GraphQLResolverInterface
	{
		$resolverType = $this->options['resolver'] ?? 'auto';

		// Custom resolver class from config
		if ($resolverType !== 'auto' && $resolverType !== 'sql') {
			return $container->get($resolverType);
		}

		if (! $container->has(DataRuntime::class)) {
			return null;
		}

		$runtime = $container->get(DataRuntime::class);
		$authorization = $container->get(PolicyGate::class);
		$policies = $container->get(PolicyResolver::class);
		$behaviors = $container->get(BehaviorResolver::class);
		$scopes = $container->get(QueryScopePlanner::class);
		$validator = new CollectionValidator(
			$this->options['validationMessages'] ?? [],
			$this->options['validationLang'] ?? 'en',
		);

		$defaultLimit = (int) ($this->options['defaultLimit'] ?? 100);
		$maxLimit = (int) ($this->options['maxLimit'] ?? 1000);

		return new SqlResolver(
			$runtime,
			$authorization,
			$policies,
			$behaviors,
			$scopes,
			new ExecutedWriteValidator($validator),
			$defaultLimit,
			$maxLimit,
		);
	}

	protected function buildOverrides(ContainerInterface $container): GraphQLOverrides
	{
		$overrides = $this->resolveBaseOverrides($container);

		if ($this->overrides !== null) {
			$overrides->merge($this->overrides);
		}

		foreach (['types', 'resolvers'] as $option) {
			$entries = $this->options[$option] ?? [];
			if (! is_array($entries)) {
				throw new InvalidArgumentException("GraphQLExtension option '{$option}' must be an array.");
			}
			foreach ($entries as $id => $entry) {
				if (! is_string($id)) {
					throw new InvalidArgumentException("GraphQLExtension option '{$option}' keys must be string identifiers.");
				}
				if ($option === 'types') {
					$this->registerConfiguredType($overrides, $container, $id, $entry);
				} else {
					$this->registerConfiguredResolver($overrides, $container, $id, $entry);
				}
			}
		}

		return $overrides;
	}

	private function resolveBaseOverrides(ContainerInterface $container): GraphQLOverrides
	{
		$base = $this->options['overrides'] ?? null;
		if ($base === null) {
			if (! $container->has(GraphQLOverrides::class)) {
				return new GraphQLOverrides();
			}
			$base = GraphQLOverrides::class;
		}
		if (is_string($base)) {
			$base = $container->get($base);
		}
		if (! $base instanceof GraphQLOverrides) {
			throw new InvalidArgumentException("GraphQLExtension option 'overrides' must supply a GraphQLOverrides instance.");
		}

		return clone $base;
	}

	private function registerConfiguredType(
		GraphQLOverrides $overrides,
		ContainerInterface $container,
		string $id,
		mixed $entry,
	): void {
		if ($entry instanceof Type || (! is_string($entry) && is_callable($entry))) {
			$overrides->registerType($id, $entry);

			return;
		}

		if (is_string($entry) && trim($entry) !== '') {
			if (! $container->has($entry)) {
				throw new InvalidArgumentException("GraphQL type override '{$id}' references unknown container service '{$entry}'.");
			}

			$overrides->registerType($id, static function () use ($container, $id, $entry): Type {
				$service = $container->get($entry);
				if ($service instanceof Type) {
					return $service;
				}
				if (is_object($service) && is_callable($service)) {
					$result = $service();
					if ($result instanceof Type) {
						return $result;
					}
				}

				throw new UnexpectedValueException(
					"GraphQL type service '{$entry}' for override '{$id}' must resolve to an instance of " . Type::class . '.'
				);
			});

			return;
		}

		throw new InvalidArgumentException(
			"GraphQL type override '{$id}' must be a GraphQL Type, callable factory, or container service ID."
		);
	}

	private function registerConfiguredResolver(
		GraphQLOverrides $overrides,
		ContainerInterface $container,
		string $id,
		mixed $entry,
	): void {
		if (! is_string($entry) && is_callable($entry)) {
			$overrides->registerResolver($id, $entry);

			return;
		}

		if (is_string($entry) && trim($entry) !== '') {
			if (! $container->has($entry)) {
				throw new InvalidArgumentException("GraphQL resolver override '{$id}' references unknown container service '{$entry}'.");
			}

			$overrides->registerResolver($id, static function (mixed ...$args) use ($container, $id, $entry): mixed {
				$service = $container->get($entry);
				if (! is_object($service) || ! is_callable($service)) {
					throw new UnexpectedValueException(
						"GraphQL resolver service '{$entry}' for override '{$id}' must be an invokable object."
					);
				}

				return $service(...$args);
			});

			return;
		}

		throw new InvalidArgumentException(
			"GraphQL resolver override '{$id}' must be a callable or container service ID."
		);
	}
}
