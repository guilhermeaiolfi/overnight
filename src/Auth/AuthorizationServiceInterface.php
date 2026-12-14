<?php

declare(strict_types=1);

namespace ON\Auth;

/**
 * Marker for an application's authorization service. Applications own the
 * permission model and API. Inject PolicyGate for Overnight's policy checks.
 */
interface AuthorizationServiceInterface
{
}
