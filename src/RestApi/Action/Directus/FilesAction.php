<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\RestApi\Action\RestActionInterface;
use ON\RestApi\Mutation\MutationCoordinator;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\RegistrySupportTrait;
use ON\RestApi\Support\RestIdentityResolver;
use Psr\Http\Message\UploadedFileInterface;

final class FilesAction implements RestActionInterface
{
	use RegistrySupportTrait;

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

		$collection = $this->getFilesCollection();
		$body = is_array($payload['body'] ?? null) ? $payload['body'] : [];
		$files = is_array($payload['files'] ?? null) ? $payload['files'] : [];
		$user = $this->identity->resolve($options);

		if (($files['file'] ?? null) instanceof UploadedFileInterface && ! $collection->hasField('file')) {
			$uploadFields = [];
			foreach ($collection->getFields() as $name => $field) {
				if ($field->getMetadata('upload') === true) {
					$uploadFields[] = $name;
				}
			}
			if (count($uploadFields) === 1) {
				$files[$uploadFields[0]] = $files['file'];
				unset($files['file']);
			}
		}

		$result = $this->mutations->create(
			$collection,
			$body,
			$files,
			$user,
			$options['output'],
			$options['input'],
		);

		return $result === null ? null : ['data' => $result];
	}

	private function getFilesCollection(): CollectionInterface
	{
		$collectionName = (string) $this->config->get('filesCollection', 'directus_files');
		$collection = $this->registry->getCollection($collectionName);

		if ($collection === null && $collectionName === 'directus_files') {
			$collectionName = 'files';
		}

		return $this->getCollectionOrThrow($this->registry, $collection ?? $collectionName);
	}
}
