<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\RestApi\Action\RestActionInterface;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\ETagTrait;
use ON\RestApi\Support\PrimaryKey;
use ON\RestApi\Support\RegistrySupportTrait;
use ON\RestApi\Support\RestIdentityResolver;

final class UpdateAction implements RestActionInterface
{
	use ETagTrait;
	use RegistrySupportTrait;
	use WriteInputTrait;

	public function __construct(
		private Registry $registry,
		private MutationCoordinator $mutations,
		private RestApiConfig $config,
		private RestIdentityResolver $identity,
	) {
	}

	public function __invoke(array $params, mixed $payload = null, ?array $options = null): mixed
	{
		$payload = is_array($payload) ? $payload : [];
		$options = ($options ?? []) + [
			'input' => PhpRepresentation::class,
			'output' => PhpRepresentation::class,
		];
		$collection = $this->getCollectionOrThrow($this->registry, (string) ($params['collection'] ?? ''));
		$body = is_array($payload['body'] ?? null) ? $payload['body'] : [];
		$files = is_array($payload['files'] ?? null) ? $payload['files'] : [];
		$identity = PrimaryKey::of($collection)->parseUrlId((string) ($params['id'] ?? ''));
		$headers = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
		$ifMatch = $this->getIfMatch($headers);
		$user = $this->identity->resolve($options);

		$checkPrecondition = function (CollectionInterface $col, Key $key, array $row) use ($ifMatch): void {
			$this->checkIfMatchRow($col, $row, $ifMatch);
		};

		$result = $this->mutations->update(
			$collection,
			$identity,
			$body,
			$files,
			$user,
			$options['output'],
			$options['input'],
			$checkPrecondition,
		);

		return $result === null ? null : ['data' => $result];
	}
}
