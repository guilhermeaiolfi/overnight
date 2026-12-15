<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use ON\Data\Definition\Registry;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\RestApi\Action\RestActionInterface;
use ON\RestApi\Mutation\FileUploadEventEmitter;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\Payload\MutationInputMerger;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\RegistrySupportTrait;
use ON\RestApi\Support\RestIdentityResolver;

final class CreateAction implements RestActionInterface
{
	use RegistrySupportTrait;
	use WriteInputTrait;

	public function __construct(
		private Registry $registry,
		private MutationCoordinator $mutations,
		private RestApiConfig $config,
		// Required (no `= null`): PHP-DI skips optional deps and would leave uploads unconverted.
		private FileUploadEventEmitter $fileUploadEventEmitter,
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
		$user = $this->identity->resolve($options);

		$prepare = fn (array $input): array => $this->prepareInput($collection, $input);

		if ($body !== [] && array_is_list($body)) {
			$this->assertObjectBatch($body, 'Batch create expects an array of objects.');
			$batch = (new MutationInputMerger())->mergeFilesForBatch($collection, $body, $files);
			$results = $this->mutations->batchCreate(
				$collection,
				$batch,
				$user,
				$options['output'],
				$prepare,
				$options['input'],
			);

			if ($results !== [] && array_filter($results, static fn (?array $row): bool => $row !== null) === []) {
				return null;
			}

			return ['data' => $results];
		}

		$result = $this->mutations->create(
			$collection,
			$body,
			$files,
			$user,
			$options['output'],
			$prepare,
			$options['input'],
		);

		return $result === null ? null : ['data' => $result];
	}
}
