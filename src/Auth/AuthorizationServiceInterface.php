<?php

declare(strict_types=1);

namespace ON\Auth;

use ON\DataIntegration\OperationContext;

interface AuthorizationServiceInterface
{
	public function allows(OperationContext $operation): bool;

	public function authorize(OperationContext $operation): void;

	/** @return list<string> */
	public function readableFields(OperationContext $operation): array;
}
