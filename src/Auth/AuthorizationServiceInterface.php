<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\DataIntegration\OperationContext;

interface AuthorizationServiceInterface
{
	public function allows(OperationContext|ResourceOperation $operation): bool;

	public function authorize(OperationContext|ResourceOperation $operation): void;

	/** @return list<string> */
	public function readableFields(OperationContext $operation): array;
}
