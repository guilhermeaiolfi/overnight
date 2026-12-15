<?php

declare(strict_types=1);

namespace ON\RestApi\Support;

use ON\Auth\AuthenticationServiceInterface;

/**
 * Resolves the current REST caller identity. Null denotes a guest.
 */
final readonly class RestIdentityResolver
{
	public function __construct(
		private ?AuthenticationServiceInterface $auth = null,
	) {
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function resolve(array $options = []): mixed
	{
		if (array_key_exists('user', $options)) {
			return $options['user'];
		}

		return $this->auth?->getIdentity();
	}
}
