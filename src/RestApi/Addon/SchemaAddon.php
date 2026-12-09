<?php

declare(strict_types=1);

namespace ON\RestApi\Addon;

use Closure;
use Laminas\Diactoros\Response\JsonResponse;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\RestApi\Error\RestApiError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Exposes collection schema as REST endpoints.
 *
 * Endpoints:
 *   GET {basePath}/_schema              → list all non-hidden collections
 *   GET {basePath}/_schema/{collection} → get fields and relations for a collection
 */
class SchemaAddon implements RestApiAddonInterface, MiddlewareInterface
{
	protected string $basePath = '/items';
	private bool $exposeTableNames = false;
	private ?Closure $authorize = null;

	public function __construct(
		protected Registry $registry
	) {
	}

	public function register(array $options = []): void
	{
		$this->basePath = rtrim($options['basePath'] ?? $options['apiEndpointPath'] ?? '/items', '/');
		$this->exposeTableNames = (bool) ($options['exposeTableNames'] ?? false);
		$this->authorize = isset($options['authorize']) ? Closure::fromCallable($options['authorize']) : null;
	}

	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		$path = $request->getUri()->getPath();
		$schemaPath = '/_schema';
		if ($path !== $schemaPath && ! str_starts_with($path, $schemaPath . '/')) {
			$schemaPath = $this->basePath . $schemaPath;
			if ($path !== $schemaPath && ! str_starts_with($path, $schemaPath . '/')) {
				return $handler->handle($request);
			}
		}

		if ($request->getMethod() !== 'GET') {
			return new JsonResponse(
				['errors' => [['message' => 'Method not allowed', 'extensions' => ['code' => 'METHOD_NOT_ALLOWED']]]],
				405,
				['Allow' => 'GET'],
			);
		}

		$remainder = trim(substr($path, strlen($schemaPath)), '/');

		if ($this->authorize !== null && ($this->authorize)($request) !== true) {
			$error = RestApiError::forbidden();

			return new JsonResponse($error->toArray(), 403, ['Cache-Control' => 'no-store']);
		}
		if ($remainder === '') {
			return $this->listCollections();
		}

		return $this->getCollection($remainder);
	}

	protected function listCollections(): JsonResponse
	{
		$collections = [];

		foreach ($this->registry->getCollections() as $collection) {
			if ($collection->isHidden()) {
				continue;
			}

			$collections[] = $this->serializeCollection($collection);
		}

		return new JsonResponse(['data' => $collections], 200, ['Cache-Control' => 'no-store']);
	}

	protected function getCollection(string $name): JsonResponse
	{
		try {
			$collection = $this->registry->getCollection($name);
			if ($collection === null || $collection->isHidden()) {
				throw RestApiError::collectionNotFound($name);
			}
		} catch (RestApiError) {
			return new JsonResponse(
				['errors' => [['message' => "Collection '{$name}' not found.", 'extensions' => ['code' => 'COLLECTION_NOT_FOUND']]]],
				404
			);
		}

		$data = $this->serializeCollection($collection);
		$data['relations'] = $this->serializeRelations($collection);

		return new JsonResponse(['data' => $data], 200, ['Cache-Control' => 'no-store']);
	}

	private function serializeCollection(CollectionInterface $collection): array
	{
		$data = [
			'name' => $collection->getName(),
			'description' => $collection->getDescription(),
			'fields' => $this->serializeFields($collection),
		];
		if ($this->exposeTableNames) {
			$data['table'] = $collection->getTable();
		}

		return $data;
	}

	protected function serializeFields(CollectionInterface $collection): array
	{
		$fields = [];
		foreach ($collection->getFields() as $name => $field) {
			if ($field->isHidden()) {
				continue;
			}

			$entry = [
				'name' => $name,
				'type' => null,
				'primaryKey' => $field->isPrimaryKey(),
				'nullable' => $field->isNullable(),
				'hidden' => $field->isHidden(),
			];

			try {
				$entry['type'] = $field->getType();
			} catch (Throwable) {
			}

			try {
				$entry['description'] = $field->getDescription();
			} catch (Throwable) {
			}

			$validation = $field->getValidation();
			if ($validation !== null) {
				$entry['validation'] = $validation;
			}

			$validationMessages = $field->getValidationMessages();
			if ($validationMessages !== []) {
				$entry['validationMessages'] = $validationMessages;
			}

			$interface = method_exists($field, 'metadata') ? $field->metadata('admin::interface') : null;
			if ($interface !== null) {
				$entry['interface'] = $interface;
			}

			$options = method_exists($field, 'metadata') ? $field->metadata('admin::options') : null;
			if (is_array($options) && $options !== []) {
				$entry['options'] = $options;
			}

			$fields[] = $entry;
		}

		return $fields;
	}

	protected function serializeRelations(CollectionInterface $collection): array
	{
		$relations = [];
		foreach ($collection->getRelations() as $name => $relation) {
			if ($relation->getCollection()->isHidden()) {
				continue;
			}

			$relations[] = [
				'name' => $name,
				'collection' => $relation->getCollectionName(),
				'cardinality' => strtolower($relation->getCardinality()->name),
				'junction' => $relation->isJunction(),
				'innerKey' => count($relation->getInnerKeys()) === 1 ? $relation->getInnerKey() : $relation->getInnerKeys(),
				'outerKey' => count($relation->getOuterKeys()) === 1 ? $relation->getOuterKey() : $relation->getOuterKeys(),
			];
		}

		return $relations;
	}
}
