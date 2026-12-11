<?php

declare(strict_types=1);

namespace ON\Testing\Preset;

use ON\GraphQL\GraphQLExtension;
use ON\Testing\TestApplicationBuilder;

final class GraphQLPreset implements TestPresetInterface
{
	public static function configure(TestApplicationBuilder $builder, array $options): void
	{
		$builder->withData()->withExtension(GraphQLExtension::class, $options);
	}
}
