<?php

declare(strict_types=1);

namespace ON\Testing\Preset;

use ON\Testing\TestApplicationBuilder;

interface TestPresetInterface
{
	/** @param array<string, mixed> $options */
	public static function configure(TestApplicationBuilder $builder, array $options): void;
}
