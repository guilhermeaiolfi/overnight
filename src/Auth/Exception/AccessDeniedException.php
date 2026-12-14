<?php

declare(strict_types=1);

namespace ON\Auth\Exception;

use ON\Auth\User\UserInterface;
use RuntimeException;

final class AccessDeniedException extends RuntimeException implements ExceptionInterface
{
	public function __construct(?UserInterface $user)
	{
		parent::__construct('Access denied.', $user === null ? 401 : 403);
	}
}
