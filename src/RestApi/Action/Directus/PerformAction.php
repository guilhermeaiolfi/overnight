<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use InvalidArgumentException;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Operation\Action;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\RestApi\Action\RestActionInterface;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\Support\PrimaryKey;
use ON\RestApi\Support\RegistrySupportTrait;
use ON\RestApi\Support\RestIdentityResolver;
use UnitEnum;

/**
 * Generic, behavior-independent REST action for behavior-translated permissions.
 *
 * Opt in via RestApiConfig::addPermissionAction(). Never accepts caller-supplied write payloads.
 */
final class PerformAction implements RestActionInterface
{
	use RegistrySupportTrait;

	public function __construct(
		private Registry $registry,
		private BehaviorResolver $behaviors,
		private ListAction $list,
		private GetAction $get,
		private MutationCoordinator $mutations,
		private RestIdentityResolver $identity,
	) {
	}

	public function __invoke(array $params, mixed $payload = null, ?array $options = null): mixed
	{
		$payload = is_array($payload) ? $payload : [];
		$options = ($options ?? []) + [
			'output' => PhpRepresentation::class,
		];

		$permission = $options['permission'] ?? null;
		if (! $permission instanceof UnitEnum || $permission instanceof Action) {
			throw new InvalidArgumentException('PerformAction requires a behavior-owned permission enum.');
		}

		$collection = $this->getCollectionOrThrow($this->registry, (string) ($params['collection'] ?? ''));
		$user = $this->identity->resolve($options);
		$operation = $this->behaviors->operationFor($collection, $permission) ?? throw AccessDeniedException::forUser($user);
		$output = (string) $options['output'];

		if ($operation === Action::List) {
			if (isset($params['id'])) {
				throw new InvalidArgumentException("Permission '{$permission->name}' does not accept a record ID.");
			}
			$queryParams = is_array($payload['query'] ?? null) ? $payload['query'] : [];

			return $this->list->execute($collection, $queryParams, $user, $output, $permission);
		}

		if ($operation === Action::Get) {
			$identity = PrimaryKey::of($collection)->parseUrlId((string) ($params['id'] ?? ''));
			$queryParams = is_array($payload['query'] ?? null) ? $payload['query'] : [];

			return $this->get->execute($collection, $identity, $queryParams, $user, $output, $permission);
		}

		if ($operation === Action::Update || $operation === Action::Delete) {
			$identity = PrimaryKey::of($collection)->parseUrlId((string) ($params['id'] ?? ''));
			$result = $this->mutations->perform($collection, $permission, $identity, $user, $output);

			return $result === null ? null : ['data' => $result];
		}

		throw new InvalidArgumentException("Unsupported permission operation '{$operation->value}' for '{$permission->name}'.");
	}
}
