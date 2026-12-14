<?php

declare(strict_types=1);

namespace ON\Auth;

/** Application rules for named resources outside the collection registry. */
interface ResourcePolicyInterface
{
	public function allows(ResourceOperation $operation): bool;
}
