<?php

declare(strict_types=1);

namespace ON\GraphQL;

use GraphQL\Type\Schema;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Mapper\StorageType;
use ON\GraphQL\Resolver\NestedCreateRelations;

class CachedGraphQLRegistryGenerator extends GraphQLRegistryGenerator
{
	private ?Schema $cachedSchema = null;
	private ?string $registryHash = null;

	public function generate(): Schema
	{
		$currentHash = $this->computeRegistryHash();

		if ($this->cachedSchema !== null && $this->registryHash === $currentHash) {
			return $this->cachedSchema;
		}

		$this->cachedSchema = parent::generate();
		$this->registryHash = $currentHash;

		return $this->cachedSchema;
	}

	/**
	 * Invalidate the cached schema, forcing regeneration on next generate() call.
	 */
	public function invalidate(): void
	{
		$this->cachedSchema = null;
		$this->registryHash = null;
	}

	/**
	 * Check if a cached schema is available.
	 */
	public function isCached(): bool
	{
		return $this->cachedSchema !== null;
	}

	/**
	 * Compute a hash of the current registry state, behaviors, permission operations,
	 * and override identifiers to detect changes.
	 */
	protected function computeRegistryHash(): string
	{
		$parts = [];

		$permissionFingerprints = [];
		foreach ($this->permissionOperations as $prefix => $permission) {
			$permissionFingerprints[$prefix] = $permission::class . '::' . $permission->name;
		}
		$parts[] = ['permissions', $permissionFingerprints];
		$parts[] = ['overridesVersion', $this->overrides->getVersion()];
		$parts[] = ['registryBehaviors', $this->ormRegistry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS, [])];

		foreach ($this->ormRegistry->getCollections() as $collection) {
			$collectionName = $collection->getName();
			$parts[] = $collectionName;
			$parts[] = $collection->isHidden() ? '1' : '0';
			if ($collection->isHidden()) {
				continue;
			}

			$collectionTarget = "collection '{$collectionName}'";
			$findAllResolver = GraphQLOverrides::parseMetadataId($collection->getMetadata('gql::resolver::findAll'), 'gql::resolver::findAll', $collectionTarget);
			$findByIdResolver = GraphQLOverrides::parseMetadataId($collection->getMetadata('gql::resolver::findById'), 'gql::resolver::findById', $collectionTarget);
			$createResolver = GraphQLOverrides::parseMetadataId($collection->getMetadata('gql::resolver::create'), 'gql::resolver::create', $collectionTarget);
			$updateResolver = GraphQLOverrides::parseMetadataId($collection->getMetadata('gql::resolver::update'), 'gql::resolver::update', $collectionTarget);
			$deleteResolver = GraphQLOverrides::parseMetadataId($collection->getMetadata('gql::resolver::delete'), 'gql::resolver::delete', $collectionTarget);
			$usesBuiltInCreate = $createResolver === null;
			$usesBuiltInUpdate = $updateResolver === null;

			$parts[] = [
				'collectionResolvers',
				$findAllResolver,
				$findByIdResolver,
				$createResolver,
				$updateResolver,
				$deleteResolver,
			];
			$parts[] = ['behaviors', $collection->getMetadata(DefinitionMetadata::BEHAVIORS, [])];

			if ($this->behaviors !== null && $this->permissionOperations !== []) {
				$resolvedOps = [];
				foreach ($this->permissionOperations as $prefix => $permission) {
					$resolvedOps[$prefix] = $this->behaviors->operationFor($collection, $permission)?->value;
				}
				$parts[] = ['resolvedOps', $resolvedOps];
			}

			foreach ($collection->getFields() as $name => $field) {
				if ($field->isHidden()) {
					$parts[] = [$name, 'h'];

					continue;
				}

				$fieldTarget = "field '{$collectionName}.{$name}'";
				$enumMetadata = $field->getMetadata('enum');
				$enumPart = is_array($enumMetadata) ? json_encode($enumMetadata) : '';
				$overrideType = GraphQLOverrides::parseMetadataId($field->getMetadata('gql::type'), 'gql::type', $fieldTarget);
				$inputOverrideType = GraphQLOverrides::parseMetadataId($field->getMetadata('gql::inputType'), 'gql::inputType', $fieldTarget);
				$fieldResolver = GraphQLOverrides::parseMetadataId($field->getMetadata('gql::resolver'), 'gql::resolver', $fieldTarget);
				$dataType = $field->getDataType();
				$dataTypePart = $dataType instanceof StorageType ? $dataType->toArray() : $dataType;

				$parts[] = [
					$name,
					$field->getColumn(),
					$field->getType(),
					$dataTypePart,
					$field->isPrimaryKey() ? 'pk' : 'npk',
					$field->isRequired() ? 'r' : 'o',
					$field->isNullable() ? 'n' : 'nn',
					'v',
					$field->isFilterable() ? 'f' : 'nf',
					$field->getMetadata('upload') === true ? 'u' : 'nu',
					$enumPart,
					$overrideType,
					$inputOverrideType,
					$fieldResolver,
				];
			}

			foreach ($collection->getRelations() as $name => $relation) {
				$targetCollection = $this->ormRegistry->getCollection($relation->getCollectionName());
				if ($targetCollection !== null && $targetCollection->isHidden()) {
					$parts[] = ['rel', $name, 'hidden-target'];

					continue;
				}

				$relationTarget = "relation '{$collectionName}.{$name}'";
				$relationResolver = GraphQLOverrides::parseMetadataId($relation->getMetadata('gql::resolver'), 'gql::resolver', $relationTarget);
				$supportsNested = NestedCreateRelations::supports($relation);
				$parts[] = [
					'rel',
					$name,
					$relation->getCollectionName(),
					$relation::class,
					! $usesBuiltInCreate || $supportsNested ? 'create' : 'read-only',
					! $usesBuiltInUpdate || $supportsNested ? 'update' : 'read-only',
					$relation->getCardinality()->name,
					$relation->isJunction() ? 'j' : 'nj',
					$relationResolver,
				];
			}
		}

		return hash('sha256', serialize($parts));
	}
}
