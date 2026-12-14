<?php

declare(strict_types=1);

namespace ON\Auth;

/**
 * Optional base class for application-defined authorization services.
 *
 * Pages can use the application's own authorization API. Extend
 * PolicyAuthorizationService to opt into the built-in policy checks.
 */
class AuthorizationService implements AuthorizationServiceInterface
{
}
