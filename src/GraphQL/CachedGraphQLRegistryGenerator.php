<?php

declare(strict_types=1);

namespace ON\GraphQL;

use GraphQL\Type\Schema;
use ON\Data\Mapper\StorageType;
use ON\GraphQL\Resolver\NestedCreateRelations;
use WeakMap;

class CachedGraphQLRegistryGenerator extends GraphQLRegistryGenerator
{
	private ?Schema $cachedSchema = null;
	private ?string $registryHash = null;
	/** @var WeakMap<object, int>|null */
	private ?WeakMap $overrideIds = null;
	private int $nextOverrideId = 0;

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
	 * Compute a hash of the current registry state, behaviors, and permission operations to detect changes.
	 */
	protected function computeRegistryHash(): string
	{
		$parts = [];

		$permissionFingerprints = [];
		foreach ($this->permissionOperations as $prefix => $permission) {
			$permissionFingerprints[$prefix] = $permission::class . '::' . $permission->name;
		}
		$parts[] = ['permissions', $permissionFingerprints];
		$parts[] = ['registryBehaviors', $this->ormRegistry->metadata('overnight.registryBehaviors') ?? []];

		foreach ($this->ormRegistry->getCollections() as $collection) {
			$parts[] = $collection->getName();
			$parts[] = $collection->isHidden() ? '1' : '0';
			$usesBuiltInCreate = $collection->metadata('gql::resolver::create') === null;
			$usesBuiltInUpdate = $collection->metadata('gql::resolver::update') === null;
			$parts[] = $usesBuiltInCreate ? 'default-create' : 'custom-create';
			$parts[] = $usesBuiltInUpdate ? 'default-update' : 'custom-update';
			$parts[] = ['behaviors', $collection->metadata('overnight.behaviors') ?? []];

			if ($this->behaviors !== null && $this->permissionOperations !== []) {
				$resolvedOps = [];
				foreach ($this->permissionOperations as $prefix => $permission) {
					$resolvedOps[$prefix] = $this->behaviors->operationFor($collection, $permission)?->value;
				}
				$parts[] = ['resolvedOps', $resolvedOps];
			}

			foreach ($collection->getFields() as $name => $field) {
				$enumMetadata = $field->metadata('enum');
				$enumPart = is_array($enumMetadata) ? json_encode($enumMetadata) : '';
				$overrideType = $this->typeOverrideFingerprint($field->metadata('gql::type'));
				$inputOverrideType = $this->typeOverrideFingerprint($field->metadata('gql::inputType'));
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
					$field->isHidden() ? 'h' : 'v',
					$field->isFilterable() ? 'f' : 'nf',
					$field->metadata('upload') === true ? 'u' : 'nu',
					$enumPart,
					$overrideType,
					$inputOverrideType,
				];
			}

			foreach ($collection->getRelations() as $name => $relation) {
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
				];
			}
		}

		return hash('sha256', serialize($parts));
	}

	private function typeOverrideFingerprint(mixed $override): mixed
	{
		if (is_object($override)) {
			$this->overrideIds ??= new WeakMap();

			return ['object', $this->overrideIds[$override] ??= ++$this->nextOverrideId];
		}

		if (is_array($override)) {
			return array_map($this->typeOverrideFingerprint(...), $override);
		}

		return $override;
	}
}
