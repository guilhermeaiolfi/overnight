<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use DateTimeImmutable;

class Clock
{
	public function now(): DateTimeImmutable
	{
		return new DateTimeImmutable();
	}
}
