<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\Auth\User\UserInterface;

interface TenantResolverInterface
{
	public function resolve(?UserInterface $user): int|string|null;
}
