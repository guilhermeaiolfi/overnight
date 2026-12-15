<?php

declare(strict_types=1);

namespace ON\RestApi\Container;

use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\Data\DataRuntime;
use ON\DataIntegration\BehaviorResolver;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\DataIntegration\QueryScopePlanner;
use ON\RestApi\Mutation\DirectusMutationBinder;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\Mutation\Payload\DirectusPayloadParser;
use ON\RestApi\Mutation\SessionFactory;
use ON\RestApi\RestApiConfig;
use ON\Validation\CollectionValidator;
use Psr\Container\ContainerInterface;

final class MutationCoordinatorFactory
{
	public function __invoke(ContainerInterface $container): MutationCoordinator
	{
		$runtime = $container->get(DataRuntime::class);
		$config = $container->get(RestApiConfig::class);
		$validator = new CollectionValidator(
			$config->get('validationMessages', []),
			$config->get('validationLang', 'en'),
		);

		return new MutationCoordinator(
			new SessionFactory($runtime),
			new DirectusMutationBinder($runtime),
			new DirectusPayloadParser(),
			$runtime,
			$container->get(PolicyGate::class),
			$container->get(PolicyResolver::class),
			$container->get(BehaviorResolver::class),
			$container->get(QueryScopePlanner::class),
			new ExecutedWriteValidator($validator),
			$validator,
		);
	}
}
