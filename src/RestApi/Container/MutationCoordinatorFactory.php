<?php

declare(strict_types=1);

namespace ON\RestApi\Container;

use ON\Data\DataRuntime;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\DataIntegration\ExecutedWriteValidator;
use ON\RestApi\Mutation\DirectusMutationBinder;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\Mutation\Payload\DirectusPayloadParser;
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
			new DirectusMutationBinder($runtime),
			new DirectusPayloadParser(),
			$runtime,
			$container->get(PolicyGate::class),
			$container->get(PolicyResolver::class),
			new ExecutedWriteValidator($validator),
		);
	}
}
