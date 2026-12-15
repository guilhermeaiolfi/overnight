<?php

declare(strict_types=1);

namespace ON\Auth\Exception;

use RuntimeException;

final class AccessDeniedException extends RuntimeException implements ExceptionInterface
{
	public function __construct(mixed $user)
	{
		parent::__construct('Access denied.', $user === null ? 401 : 403);
	}
}
