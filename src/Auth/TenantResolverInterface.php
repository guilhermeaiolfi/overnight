<?php

declare(strict_types=1);

namespace ON\Auth;

interface TenantResolverInterface
{
	public function resolve(mixed $user): int|string|null;
}
