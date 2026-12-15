<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use InvalidArgumentException;

class ActorId
{
	public function resolve(mixed $user): int|string|null
	{
		if ($user === null || is_int($user) || is_string($user)) {
			return $user;
		}

		if (is_object($user) && is_callable([$user, 'getId'])) {
			return $user->getId();
		}

		throw new InvalidArgumentException('Bind an ActorId resolver for this identity type.');
	}
}
