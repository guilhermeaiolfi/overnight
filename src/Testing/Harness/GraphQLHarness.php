<?php

declare(strict_types=1);

namespace ON\Testing\Harness;

use ON\GraphQL\GraphQLExtension;
use ON\Testing\TestApplicationBuilder;

final class GraphQLHarness implements HarnessInterface
{
	public static function configure(TestApplicationBuilder $builder, array $options): void
	{
		$builder->withData()->withExtension(GraphQLExtension::class, $options);
	}
}
