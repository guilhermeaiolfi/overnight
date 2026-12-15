<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use ON\RestApi\Action\RestActionInterface;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\Support\ETagTrait;
use ON\RestApi\Support\PrimaryKey;
use ON\RestApi\Support\RegistrySupportTrait;
use ON\RestApi\Support\RestIdentityResolver;

final class DeleteAction implements RestActionInterface
{
	use ETagTrait;
	use RegistrySupportTrait;

	public function __construct(
		private Registry $registry,
		private MutationCoordinator $mutations,
		private RestIdentityResolver $identity,
	) {
	}

	public function __invoke(array $params, mixed $payload = null, ?array $options = null): mixed
	{
		$payload = is_array($payload) ? $payload : [];
		$options = $options ?? [];
		$collection = $this->getCollectionOrThrow($this->registry, (string) ($params['collection'] ?? ''));
		$identity = PrimaryKey::of($collection)->parseUrlId((string) ($params['id'] ?? ''));
		$headers = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
		$ifMatch = $this->getIfMatch($headers);
		$user = $this->identity->resolve($options);

		$this->mutations->delete(
			$collection,
			$identity,
			$user,
			function (CollectionInterface $col, Key $key, array $row) use ($ifMatch): void {
				$this->checkIfMatchRow($col, $row, $ifMatch);
			},
		);

		return null;
	}
}
