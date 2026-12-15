<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\DataIntegration\OperationContext;

final class AllowAllPolicy extends AbstractPolicy
{
	public function before(OperationContext $operation): ?bool
	{
		return true;
	}
}
