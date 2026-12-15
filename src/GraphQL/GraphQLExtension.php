<?php

declare(strict_types=1);

namespace ON\GraphQL;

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
use UnitEnum;

class GraphQLExtension extends AbstractExtension
{
	public const ID = 'graphql';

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
		$eventsExt = $this->app->ext(EventsExtension::class);
		$registry = $container->get(Registry::class);
		$authorization = $container->get(PolicyGate::class);
		$policies = $container->get(PolicyResolver::class);
		$behaviors = $container->get(BehaviorResolver::class);

		$generator = $debug
			? new GraphQLRegistryGenerator($registry, $resolver, $authorization, $policies, $behaviors, $permissionOperations)
			: new CachedGraphQLRegistryGenerator($registry, $resolver, $authorization, $policies, $behaviors, $permissionOperations);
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

		$registry = $container->get(Registry::class);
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
			$registry,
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
}
