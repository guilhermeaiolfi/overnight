<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use UnitEnum;

/** An additional permission for an operation on a collection with this behavior. */
interface BehaviorAction extends UnitEnum
{
	/** @return class-string<Behavior> */
	public function behavior(): string;
}
