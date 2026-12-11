<?php

declare(strict_types=1);

namespace ON\Testing\Harness;

use ON\Testing\TestApplicationBuilder;

interface HarnessInterface
{
	/** @param array<string, mixed> $options */
	public static function configure(TestApplicationBuilder $builder, array $options): void;
}
