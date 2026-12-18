<?php

declare(strict_types=1);

namespace ON\GraphQL;

use Closure;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\GraphQL\Error\GraphQLUserError;
use ON\GraphQL\Resolver\GraphQLResolverInterface;
use ON\GraphQL\Resolver\NestedCreateRelations;
use ON\GraphQL\Resolver\SelectionExtractor;
use ON\GraphQL\Resolver\SqlResolver;
use ON\GraphQL\Type\UploadType;
use RuntimeException;
use UnitEnum;

class GraphQLRegistryGenerator
{
	protected array $types = [];
	protected array $inputTypes = [];
	protected array $enumTypes = [];
	/** @var array<string, Type> */
	protected array $customTypes = [];
	/** @var array<string, array<string, string>> */
	protected array $enumNames = [];
	protected ?UploadType $uploadType = null;
	protected GraphQLOverrides $overrides;

	/** @var array<string, UnitEnum> prefix => behavior permission enum */
	protected array $permissionOperations = [];

	/**
	 * @param array<string, UnitEnum> $permissionOperations
	 */
	public function __construct(
		protected Registry $ormRegistry,
		protected ?GraphQLResolverInterface $resolver = null,
		protected ?PolicyGate $authorization = null,
		protected ?PolicyResolver $policies = null,
		protected ?BehaviorResolver $behaviors = null,
		array $permissionOperations = [],
		?GraphQLOverrides $overrides = null,
	) {
		$this->overrides = $overrides ?? new GraphQLOverrides();
		foreach ($permissionOperations as $prefix => $permission) {
			$this->addPermissionOperation($prefix, $permission);
		}
	}

	/**
	 * Register a runtime GraphQL type override referenced by string ID from `gql::type` / `gql::inputType`.
	 *
	 * @param Type|callable(): Type $type
	 */
	public function registerType(string $id, Type|callable $type): self
	{
		$this->overrides->registerType($id, $type);

		return $this;
	}

	/**
	 * Register a runtime custom resolver referenced by string ID from `gql::resolver` / `gql::resolver::*`.
	 */
	public function registerResolver(string $id, callable $resolver): self
	{
		$this->overrides->registerResolver($id, $resolver);

		return $this;
	}

	/**
	 * Register a generic, behavior-independent GraphQL query/mutation family backed by
	 * BehaviorResolver::operationFor() and PolicyGate.
	 */
	public function addPermissionOperation(string $prefix, UnitEnum $permission): self
	{
		if ($permission instanceof Action) {
			throw new InvalidArgumentException('Permission operations require a behavior-owned permission enum, not a CRUD Action.');
		}
		if (preg_match('/^[_A-Za-z][_0-9A-Za-z]*$/D', $prefix) !== 1) {
			throw new InvalidArgumentException("Invalid GraphQL permission operation prefix '{$prefix}'.");
		}
		if (isset($this->permissionOperations[$prefix]) && $this->permissionOperations[$prefix] !== $permission) {
			throw new InvalidArgumentException("Permission operation prefix '{$prefix}' is already registered.");
		}

		$this->permissionOperations[$prefix] = $permission;

		return $this;
	}

	public function generate(): Schema
	{
		$this->types = [];
		$this->inputTypes = [];
		$this->enumTypes = [];
		$this->customTypes = [];
		$this->enumNames = $this->allocateEnumNames();

		$this->buildTypes();
		$queryFields = $this->buildQueryFields();
		$mutationFields = $this->buildMutationFields();

		$queryType = new ObjectType([
			'name' => 'Query',
			'description' => 'Root query type',
			'fields' => $queryFields,
		]);

		$mutationType = ! empty($mutationFields)
			? new ObjectType([
				'name' => 'Mutation',
				'description' => 'Root mutation type',
				'fields' => $mutationFields,
			])
			: null;

		$this->types['Query'] = $queryType;
		if ($mutationType !== null) {
			$this->types['Mutation'] = $mutationType;
		}

		// Bind overrides once while this generation's types are current. A later
		// generate() must not change what an earlier schema resolves on first use.
		foreach ($this->types as $type) {
			$type->getFields();
		}

		$types = $this->types + $this->inputTypes + $this->enumTypes;
		foreach ($this->customTypes as $name => $custom) {
			if (isset($types[$name]) && $types[$name] !== $custom) {
				throw new LogicException("GraphQL type name '{$name}' collides with a generated type.");
			}
			$types[$name] = $custom;
		}

		return new Schema([
			'query' => $queryType,
			'mutation' => $mutationType,
			'typeLoader' => static fn (string $name): ?Type => $types[$name] ?? null,
		]);
	}

	protected function buildTypes(): void
	{
		foreach ($this->ormRegistry->getCollections() as $collection) {
			if ($collection->isHidden()) {
				continue;
			}
			$typeName = $this->getTypeName($collection->getName());
			$this->types[$typeName] = new ObjectType([
				'name' => $typeName,
				'description' => $collection->getDescription(),
				'fields' => fn () => $this->buildFieldsForCollection($collection),
			]);
		}
	}

	protected function buildFieldsForCollection(CollectionInterface $collection): array
	{
		$fields = [];

		foreach ($collection->getFields() as $fieldName => $field) {
			if ($field->isHidden()) {
				continue;
			}
			$fields[$fieldName] = $this->convertField($field);
		}

		foreach ($collection->getRelations() as $relationName => $relation) {
			$targetCollection = $this->ormRegistry->getCollection($relation->getCollectionName());
			if ($targetCollection !== null && $targetCollection->isHidden()) {
				continue;
			}
			$fields[$relationName] = $this->convertRelation($relation);
		}

		return $fields;
	}

	protected function getTypeName(string $collectionName): string
	{
		return ucfirst($collectionName);
	}

	protected function convertField(FieldInterface $field): array
	{
		$fieldName = $field->getName();
		$target = $this->describeField($field);

		$overrideTypeId = GraphQLOverrides::parseMetadataId($field->getMetadata('gql::type'), 'gql::type', $target);
		$graphqlType = $overrideTypeId === null
			? $this->mapOrmTypeToGraphQL($field, forInput: false)
			: $this->resolveTypeOverride($overrideTypeId, forInput: false, target: $target, metadataKey: 'gql::type');

		$customResolver = $this->resolveCustomResolver($field->getMetadata('gql::resolver'), 'gql::resolver', $target);
		$column = $field->getColumn();

		return [
			'type' => $graphqlType,
			'description' => $field->getDescription() ?? $column,
			'resolve' => $customResolver !== null
				? function ($source, array $args = [], mixed $context = null, ?ResolveInfo $info = null) use ($customResolver, $fieldName) {
					$this->assertFieldReadable($source, $fieldName);

					return $customResolver($source, $args, $context);
				}
				: static function ($source) use ($fieldName, $column) {
					if (is_array($source)) {
						return $source[$fieldName] ?? $source[$column] ?? null;
					}

					return $source->{$fieldName} ?? $source->{$column} ?? null;
				},
		];
	}

	protected function convertRelation(RelationInterface $relation): array
	{
		$targetType = $this->getTypeName($relation->getCollectionName());
		$targetTypeObj = $this->types[$targetType] ?? null;

		if ($targetTypeObj === null) {
			$targetTypeObj = $this->buildFallbackType($relation->getCollectionName());
			$this->types[$targetType] = $targetTypeObj;
		}

		if ($relation->getCardinality()->isSingle()) {
			$type = $targetTypeObj;
		} elseif ($relation->getCardinality()->isMany()) {
			$type = Type::listOf($targetTypeObj);
		} else {
			$type = Type::string();
		}

		$target = $this->describeRelation($relation);
		$customResolver = $this->resolveCustomResolver($relation->getMetadata('gql::resolver'), 'gql::resolver', $target);

		return [
			'type' => $type,
			'resolve' => function ($source, array $args = [], mixed $context = null, ?ResolveInfo $info = null) use ($relation, $customResolver) {
				if ($customResolver !== null) {
					$this->authorizeRelation($source, $relation, $context, $info);

					return $customResolver($source, $args, $context);
				}

				if ($this->resolver !== null) {
					return $this->resolver->resolveRelation($source, $relation, $context, $info);
				}

				$this->authorizeRelation($source, $relation, $context, $info);

				$property = $relation->getName();
				$value = is_array($source) ? ($source[$property] ?? null) : ($source->{$property} ?? null);

				return $relation->getCardinality()->isSingle() && is_array($value)
					? ($value[0] ?? null)
					: $value;
			},
		];
	}

	protected function buildFallbackType(string $collectionName): ObjectType
	{
		$collection = $this->ormRegistry->getCollection($collectionName);
		$typeName = $this->getTypeName($collectionName);

		if (! $collection || $collection->isHidden()) {
			return new ObjectType(['name' => $typeName, 'fields' => []]);
		}

		return new ObjectType([
			'name' => $typeName,
			'description' => $collection->getDescription(),
			'fields' => fn () => $this->buildFieldsForCollection($collection),
		]);
	}

	protected function mapOrmTypeToGraphQL(FieldInterface $field, bool $forInput = false): Type
	{
		$type = $field->getType();
		$isNonNull = ! $field->isNullable();

		if ($forInput) {
			$target = $this->describeField($field);
			$inputOverrideId = GraphQLOverrides::parseMetadataId($field->getMetadata('gql::inputType'), 'gql::inputType', $target);
			if ($inputOverrideId !== null) {
				$graphqlType = $this->resolveTypeOverride($inputOverrideId, forInput: true, target: $target, metadataKey: 'gql::inputType');

				return $isNonNull && ! $graphqlType instanceof NonNull ? Type::nonNull($graphqlType) : $graphqlType;
			}

			if ($field->getMetadata('upload') === true || in_array($type, ['file', 'image', 'upload'], true)) {
				$graphqlType = $this->getUploadType();
				$this->registerNamedCustomType($graphqlType);

				return $isNonNull ? Type::nonNull($graphqlType) : $graphqlType;
			}
		}

		$enumValues = $field->getMetadata('enum');
		if (is_array($enumValues)) {
			$graphqlType = $this->buildEnumType($field, $enumValues);
		} else {
			$graphqlType = match ($type) {
				'string', 'text', 'varchar', 'char' => Type::string(),
				'int', 'integer', 'smallint', 'bigint' => Type::int(),
				'bool', 'boolean' => Type::boolean(),
				'float', 'double', 'decimal' => Type::float(),
				'datetime', 'date', 'time', 'timestamp' => Type::string(),
				'id', 'uuid' => Type::id(),
				'file', 'image', 'upload' => $this->mapStorageTypeToGraphQL($field->getDataType()),
				default => Type::string(),
			};
		}

		if ($isNonNull) {
			$graphqlType = Type::nonNull($graphqlType);
		}

		return $graphqlType;
	}

	private function mapStorageTypeToGraphQL(StorageType|string|null $dataType): Type
	{
		if ($dataType instanceof StorageType) {
			return match ($dataType->kind) {
				StorageTypeKind::INT, StorageTypeKind::BIGINT => Type::int(),
				StorageTypeKind::FLOAT, StorageTypeKind::DECIMAL => Type::float(),
				StorageTypeKind::BOOL => Type::boolean(),
				StorageTypeKind::UUID => Type::id(),
				default => Type::string(),
			};
		}

		if (is_string($dataType)) {
			return match (strtolower($dataType)) {
				'int', 'integer', 'smallint', 'bigint' => Type::int(),
				'float', 'double', 'decimal' => Type::float(),
				'bool', 'boolean' => Type::boolean(),
				'id', 'uuid' => Type::id(),
				default => Type::string(),
			};
		}

		return Type::string();
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private function allocateEnumNames(): array
	{
		$reserved = array_fill_keys(['Query', 'Mutation', 'Upload', 'String', 'Int', 'Float', 'Boolean', 'ID'], true);
		$candidates = [];
		$counts = [];

		foreach ($this->ormRegistry->getCollections() as $collection) {
			if ($collection->isHidden()) {
				continue;
			}

			$name = $collection->getName();
			$type = $this->getTypeName($name);
			foreach (['', 'Connection', 'Input', 'UpdateInput', 'NestedInput'] as $suffix) {
				$reserved[$type . $suffix] = true;
			}

			foreach ($collection->getRelations() as $relation) {
				$reserved[$this->getTypeName($relation->getCollectionName())] = true;
			}

			foreach ($collection->getFields() as $field) {
				if ($field->isHidden() || ! is_array($field->getMetadata('enum'))) {
					continue;
				}

				$fieldName = $field->getName();
				$short = ucfirst($fieldName) . 'Enum';
				$candidates[] = [$name, $fieldName, $short, $type . $short];
				$counts[$short] = ($counts[$short] ?? 0) + 1;
			}
		}

		usort($candidates, static fn (array $left, array $right): int => [$left[0], $left[1]] <=> [$right[0], $right[1]]);
		$names = [];
		$qualified = [];
		foreach ($candidates as [$collection, $field, $short, $long]) {
			if ($counts[$short] === 1 && ! isset($reserved[$short])) {
				$names[$collection][$field] = $short;
				$reserved[$short] = true;
			} else {
				$qualified[] = [$collection, $field, $long];
			}
		}

		foreach ($qualified as [$collection, $field, $preferred]) {
			$name = $preferred;
			for ($suffix = 2; isset($reserved[$name]); $suffix++) {
				$name = $preferred . $suffix;
			}
			$names[$collection][$field] = $name;
			$reserved[$name] = true;
		}

		return $names;
	}

	protected function buildEnumType(FieldInterface $field, array $values): EnumType
	{
		$fieldName = $field->getName();
		$collectionName = $field->getParent()->getName();
		$enumName = $this->enumNames[$collectionName][$fieldName];

		if (isset($this->enumTypes[$enumName])) {
			return $this->enumTypes[$enumName];
		}

		$enumValues = [];
		foreach ($values as $value) {
			$enumValues[strtoupper(str_replace([' ', '-'], '_', (string) $value))] = ['value' => $value];
		}

		$enumType = new EnumType([
			'name' => $enumName,
			'values' => $enumValues,
		]);

		$this->enumTypes[$enumName] = $enumType;

		return $enumType;
	}

	protected function buildConnectionType(string $typeName, ObjectType $itemType): ObjectType
	{
		$connectionTypeName = $typeName . 'Connection';

		if (isset($this->types[$connectionTypeName])) {
			return $this->types[$connectionTypeName];
		}

		$connectionType = new ObjectType([
			'name' => $connectionTypeName,
			'description' => "Paginated list of {$typeName} items",
			'fields' => [
				'items' => [
					'type' => Type::listOf($itemType),
					'description' => 'The list of items',
				],
				'totalCount' => [
					'type' => Type::nonNull(Type::int()),
					'description' => 'Total number of matching items',
				],
			],
		]);

		$this->types[$connectionTypeName] = $connectionType;

		return $connectionType;
	}

	protected function buildQueryFields(): array
	{
		$fields = [];

		foreach ($this->ormRegistry->getCollections() as $collection) {
			if ($collection->isHidden()) {
				continue;
			}

			$typeName = $this->getTypeName($collection->getName());
			$type = $this->types[$typeName] ?? Type::string();
			$connectionType = $this->buildConnectionType($typeName, $type);

			$collectionTarget = "collection '{$collection->getName()}'";

			$findAllResolver = $this->resolveCustomResolver(
				$collection->getMetadata('gql::resolver::findAll'),
				'gql::resolver::findAll',
				$collectionTarget,
			);
			$fields[$collection->getName()] = [
				'type' => $connectionType,
				'args' => $this->buildQueryArgs($collection),
				'resolve' => $findAllResolver !== null
					? $this->wrapCustomCollectionResolver($collection, Action::List, $findAllResolver)
					: function ($root, $args, $context = null, ?ResolveInfo $info = null) use ($collection) {
						if ($this->resolver === null) {
							throw new RuntimeException('No resolver configured. Pass a GraphQLResolverInterface to GraphQLRegistryGenerator.');
						}

						return $this->resolver->resolveCollection($collection, $args ?? [], $context, $info);
					},
			];

			$findByIdResolver = $this->resolveCustomResolver(
				$collection->getMetadata('gql::resolver::findById'),
				'gql::resolver::findById',
				$collectionTarget,
			);
			$fields[$collection->getName() . '_by_id'] = [
				'type' => $type,
				'args' => ['id' => Type::nonNull(Type::id())],
				'resolve' => $findByIdResolver !== null
					? $this->wrapCustomCollectionResolver($collection, Action::Get, $findByIdResolver)
					: function ($root, $args, $context = null, ?ResolveInfo $info = null) use ($collection) {
						if ($this->resolver === null) {
							throw new RuntimeException('No resolver configured. Pass a GraphQLResolverInterface to GraphQLRegistryGenerator.');
						}

						return $this->resolver->resolveById($collection, (string) ($args['id'] ?? ''), $context, $info);
					},
			];
		}

		if ($this->behaviors !== null && $this->permissionOperations !== []) {
			foreach ($this->ormRegistry->getCollections() as $collection) {
				if ($collection->isHidden()) {
					continue;
				}

				$typeName = $this->getTypeName($collection->getName());
				$type = $this->types[$typeName] ?? Type::string();
				$connectionType = $this->buildConnectionType($typeName, $type);

				foreach ($this->permissionOperations as $prefix => $permission) {
					$action = $this->behaviors->operationFor($collection, $permission);
					if ($action === Action::List) {
						$fieldName = $prefix . '_' . $collection->getName();
						$this->assertNoFieldCollision('Query', $fieldName, $fields);
						$fields[$fieldName] = [
							'type' => $connectionType,
							'args' => $this->buildQueryArgs($collection),
							'resolve' => function ($root, $args, $context = null, ?ResolveInfo $info = null) use ($collection, $permission) {
								if ($this->resolver === null) {
									throw new RuntimeException('No resolver configured. Pass a GraphQLResolverInterface to GraphQLRegistryGenerator.');
								}

								return $this->resolver->resolvePerform($collection, $permission, $args ?? [], $context, $info);
							},
						];
					} elseif ($action === Action::Get) {
						$fieldName = $prefix . '_' . $collection->getName() . '_by_id';
						$this->assertNoFieldCollision('Query', $fieldName, $fields);
						$fields[$fieldName] = [
							'type' => $type,
							'args' => ['id' => Type::nonNull(Type::id())],
							'resolve' => function ($root, $args, $context = null, ?ResolveInfo $info = null) use ($collection, $permission) {
								if ($this->resolver === null) {
									throw new RuntimeException('No resolver configured. Pass a GraphQLResolverInterface to GraphQLRegistryGenerator.');
								}

								return $this->resolver->resolvePerform($collection, $permission, $args ?? [], $context, $info);
							},
						];
					}
				}
			}
		}

		return $fields;
	}

	protected function buildInputType(CollectionInterface $collection, bool $forUpdate = false): InputObjectType
	{
		$suffix = $forUpdate ? 'UpdateInput' : 'Input';
		$typeName = $this->getTypeName($collection->getName()) . $suffix;

		if (isset($this->inputTypes[$typeName])) {
			return $this->inputTypes[$typeName];
		}

		$fields = [];
		foreach ($collection->getFields() as $fieldName => $field) {
			if ($field->isPrimaryKey() || $field->isHidden()) {
				continue;
			}
			$fieldType = $this->mapOrmTypeToGraphQL($field, forInput: true);
			// Input scalar fields are nullable so behavior-populated columns, defaults,
			// generators, BelongsTo FKs, and CollectionValidator rules run consistently.
			if ($fieldType instanceof NonNull) {
				$fieldType = $fieldType->getWrappedType();
			}
			$fields[$fieldName] = [
				'type' => $fieldType,
			];
		}

		$collectionTarget = "collection '{$collection->getName()}'";
		$usesBuiltInNestedCreate = $forUpdate
			? GraphQLOverrides::parseMetadataId($collection->getMetadata('gql::resolver::update'), 'gql::resolver::update', $collectionTarget) === null
			: GraphQLOverrides::parseMetadataId($collection->getMetadata('gql::resolver::create'), 'gql::resolver::create', $collectionTarget) === null;

		foreach ($collection->getRelations() as $relationName => $relation) {
			if ($usesBuiltInNestedCreate && ! NestedCreateRelations::supports($relation)) {
				continue;
			}

			$targetCollection = $this->ormRegistry->getCollection($relation->getCollectionName());
			if ($targetCollection === null || $targetCollection->isHidden()) {
				continue;
			}

			$nestedInputType = $this->buildNestedInputType($targetCollection);
			$fields[$relationName] = [
				'type' => $relation->getCardinality()->isMany()
					? Type::listOf($nestedInputType)
					: $nestedInputType,
			];
		}

		if ($fields === []) {
			$fields['_empty'] = ['type' => Type::string()];
		}

		$inputType = new InputObjectType([
			'name' => $typeName,
			'fields' => $fields,
		]);

		$this->inputTypes[$typeName] = $inputType;

		return $inputType;
	}

	protected function buildMutationFields(): array
	{
		$fields = [];

		foreach ($this->ormRegistry->getCollections() as $collection) {
			if ($collection->isHidden()) {
				continue;
			}

			$typeName = $this->getTypeName($collection->getName());
			$type = $this->types[$typeName] ?? Type::string();
			$createInputType = $this->buildInputType($collection, false);
			$updateInputType = $this->buildInputType($collection, true);

			$collectionTarget = "collection '{$collection->getName()}'";

			$createResolver = $this->resolveCustomResolver(
				$collection->getMetadata('gql::resolver::create'),
				'gql::resolver::create',
				$collectionTarget,
			);
			$fields['create_' . $collection->getName()] = [
				'type' => $type,
				'args' => ['input' => Type::nonNull($createInputType)],
				'resolve' => $createResolver !== null
					? $this->wrapCustomCollectionResolver($collection, Action::Create, $createResolver)
					: function ($root, $args, $context = null, ?ResolveInfo $info = null) use ($collection) {
						if ($this->resolver === null) {
							throw new RuntimeException('No resolver configured.');
						}

						return $this->resolver->resolveCreate($collection, $args['input'] ?? [], $context, $info);
					},
			];

			$updateResolver = $this->resolveCustomResolver(
				$collection->getMetadata('gql::resolver::update'),
				'gql::resolver::update',
				$collectionTarget,
			);
			$fields['update_' . $collection->getName()] = [
				'type' => $type,
				'args' => [
					'id' => Type::nonNull(Type::id()),
					'input' => Type::nonNull($updateInputType),
				],
				'resolve' => $updateResolver !== null
					? $this->wrapCustomCollectionResolver($collection, Action::Update, $updateResolver)
					: function ($root, $args, $context = null, ?ResolveInfo $info = null) use ($collection) {
						if ($this->resolver === null) {
							throw new RuntimeException('No resolver configured.');
						}

						return $this->resolver->resolveUpdate($collection, (string) ($args['id'] ?? ''), $args['input'] ?? [], $context, $info);
					},
			];

			$deleteResolver = $this->resolveCustomResolver(
				$collection->getMetadata('gql::resolver::delete'),
				'gql::resolver::delete',
				$collectionTarget,
			);
			$fields['delete_' . $collection->getName()] = [
				'type' => $type,
				'args' => ['id' => Type::nonNull(Type::id())],
				'resolve' => $deleteResolver !== null
					? $this->wrapCustomCollectionResolver($collection, Action::Delete, $deleteResolver)
					: function ($root, $args, $context = null, ?ResolveInfo $info = null) use ($collection) {
						if ($this->resolver === null) {
							throw new RuntimeException('No resolver configured.');
						}

						return $this->resolver->resolveDelete($collection, (string) ($args['id'] ?? ''), $context, $info);
					},
			];
		}

		if ($this->behaviors !== null && $this->permissionOperations !== []) {
			foreach ($this->ormRegistry->getCollections() as $collection) {
				if ($collection->isHidden()) {
					continue;
				}

				$typeName = $this->getTypeName($collection->getName());
				$type = $this->types[$typeName] ?? Type::string();

				foreach ($this->permissionOperations as $prefix => $permission) {
					$action = $this->behaviors->operationFor($collection, $permission);
					if ($action !== Action::Update && $action !== Action::Delete) {
						continue;
					}

					$fieldName = $prefix . '_' . $collection->getName();
					$this->assertNoFieldCollision('Mutation', $fieldName, $fields);
					$fields[$fieldName] = [
						'type' => $type,
						'args' => ['id' => Type::nonNull(Type::id())],
						'resolve' => function ($root, $args, $context = null, ?ResolveInfo $info = null) use ($collection, $permission) {
							if ($this->resolver === null) {
								throw new RuntimeException('No resolver configured.');
							}

							return $this->resolver->resolvePerform($collection, $permission, $args ?? [], $context, $info);
						},
					];
				}
			}
		}

		return $fields;
	}

	protected function buildQueryArgs(CollectionInterface $collection): array
	{
		$args = [];
		foreach ($this->getFilterableFields($collection) as $name => $field) {
			if ($field->isHidden()) {
				continue;
			}
			$baseType = $this->mapOrmTypeToGraphQL($field, forInput: false);
			if ($baseType instanceof NonNull) {
				$baseType = $baseType->getWrappedType();
			}
			$args[$name] = ['type' => $baseType];
		}

		$args['sort'] = ['type' => Type::string()];
		$args['order'] = ['type' => Type::string()];
		$args['limit'] = ['type' => Type::int()];
		$args['offset'] = ['type' => Type::int()];

		return $args;
	}

	protected function getFilterableFields(CollectionInterface $collection): array
	{
		$fields = [];
		foreach ($collection->getFields() as $name => $field) {
			if (! $field->isPrimaryKey() && $field->isFilterable()) {
				$fields[$name] = $field;
			}
		}

		return $fields;
	}

	protected function buildNestedInputType(CollectionInterface $collection): InputObjectType
	{
		$typeName = $this->getTypeName($collection->getName()) . 'NestedInput';

		if (isset($this->inputTypes[$typeName])) {
			return $this->inputTypes[$typeName];
		}

		$fields = [];
		foreach ($collection->getFields() as $fieldName => $field) {
			if ($field->isPrimaryKey() || $field->isHidden()) {
				continue;
			}
			$fieldType = $this->mapOrmTypeToGraphQL($field, forInput: true);
			if ($fieldType instanceof NonNull) {
				$fieldType = $fieldType->getWrappedType();
			}
			$fields[$fieldName] = ['type' => $fieldType];
		}

		if ($fields === []) {
			$fields['_empty'] = ['type' => Type::string()];
		}

		$inputType = new InputObjectType([
			'name' => $typeName,
			'fields' => $fields,
		]);

		$this->inputTypes[$typeName] = $inputType;

		return $inputType;
	}

	protected function wrapCustomCollectionResolver(
		CollectionInterface $collection,
		Action $action,
		callable $resolver,
	): callable {
		return function ($source, array $args = [], mixed $context = null, ?ResolveInfo $info = null) use ($collection, $action, $resolver) {
			$user = $this->extractUser($context);
			$input = is_array($args['input'] ?? null) ? $args['input'] : [];
			$requestedFields = match ($action) {
				Action::List => SelectionExtractor::extractConnectionSelection($info, $collection)['items'] ?? [],
				Action::Get => SelectionExtractor::extractFields($info) ?? [],
				default => [],
			};

			$operation = new OperationContext(
				$collection,
				$action,
				$user,
				data: ($action === Action::Create || $action === Action::Update) ? $input : [],
				fields: $requestedFields,
			);
			$this->authorizeOperation($operation);

			if (($action === Action::Create || $action === Action::Update) && $input !== []) {
				$this->authorizeCustomNestedInput($collection, $input, $operation);
			}

			return $resolver($args, $context);
		};
	}

	/**
	 * @param array<string, mixed> $input
	 */
	private function authorizeCustomNestedInput(
		CollectionInterface $collection,
		array $input,
		OperationContext $parentOperation,
	): void {
		foreach ($input as $name => $value) {
			if (! is_array($value) || ! $collection->hasRelation((string) $name)) {
				continue;
			}
			$relation = $collection->getRelation((string) $name);
			$target = $this->ormRegistry->getCollection($relation->getCollectionName());
			if ($target === null || $target->isHidden()) {
				continue;
			}
			$children = $relation->getCardinality()->isMany() ? $value : [$value];
			foreach ($children as $childInput) {
				if (! is_array($childInput)) {
					continue;
				}
				$this->authorizeOperation(new OperationContext(
					$target,
					Action::Create,
					$parentOperation->user,
					data: $childInput,
					parent: $parentOperation,
					relation: (string) $name,
				));
			}
		}
	}

	private function authorizeRelation(
		mixed $source,
		RelationInterface $relation,
		mixed $context,
		?ResolveInfo $info,
	): void {
		$target = $this->ormRegistry->getCollection($relation->getCollectionName());
		if ($target === null) {
			return;
		}

		$parentContext = (is_object($source) && $this->resolver instanceof SqlResolver)
			? $this->resolver->getNodeOperationContext($source)
			: null;
		$user = $parentContext !== null ? $parentContext->user : $this->extractUser($context);
		$action = $relation->getCardinality()->isMany() ? Action::List : Action::Get;
		$requestedFields = SelectionExtractor::extractFields($info) ?? [];

		$this->authorizeOperation(new OperationContext(
			$target,
			$action,
			$user,
			fields: $requestedFields,
			parent: $parentContext,
			relation: $relation->getName(),
		));
	}

	private function assertFieldReadable(
		mixed $source,
		string $fieldName,
	): void {
		if ($this->policies === null) {
			return;
		}
		$parentContext = (is_object($source) && $this->resolver instanceof SqlResolver)
			? $this->resolver->getNodeOperationContext($source)
			: null;
		if ($parentContext === null) {
			return;
		}

		$readable = $this->policies->readableFields($parentContext);
		if (! in_array($fieldName, $readable, true)) {
			throw GraphQLUserError::fromAccessDenied(AccessDeniedException::forUser($parentContext->user));
		}
	}

	private function authorizeOperation(OperationContext $operation): void
	{
		if ($this->authorization === null) {
			throw GraphQLUserError::fromAccessDenied(AccessDeniedException::forUser($operation->user));
		}

		try {
			$this->authorization->authorize($operation);
		} catch (AccessDeniedException $exception) {
			throw GraphQLUserError::fromAccessDenied($exception);
		}
	}

	private function extractUser(mixed $context): mixed
	{
		if ($context instanceof GraphQLContext) {
			return $context->getUser();
		}
		if (is_array($context) && array_key_exists('user', $context)) {
			return $context['user'];
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function assertNoFieldCollision(string $rootType, string $fieldName, array $fields): void
	{
		if (isset($fields[$fieldName])) {
			throw new LogicException("GraphQL {$rootType} field '{$fieldName}' collides with an existing field.");
		}
	}

	private function resolveCustomResolver(mixed $value, string $metadataKey, string $target): ?Closure
	{
		$id = GraphQLOverrides::parseMetadataId($value, $metadataKey, $target);
		if ($id === null) {
			return null;
		}
		if (! $this->overrides->hasResolver($id)) {
			throw new InvalidArgumentException(
				"Unknown GraphQL resolver override '{$id}' in metadata '{$metadataKey}' on {$target}. Register it in GraphQLOverrides."
			);
		}

		return $this->overrides->getResolver($id);
	}

	private function resolveTypeOverride(
		string $expression,
		bool $forInput,
		string $target,
		string $metadataKey,
		?string $rootExpression = null,
	): Type {
		$rootExpression ??= $expression;

		if ($this->overrides->hasType($expression)) {
			$resolved = $this->overrides->getType($expression);
			if ($forInput ? ! Type::isInputType($resolved) : ! Type::isOutputType($resolved)) {
				throw new InvalidArgumentException("Incompatible GraphQL type '{$expression}' in metadata '{$metadataKey}' on {$target}.");
			}
			$this->registerNamedCustomType($resolved);

			return $resolved;
		}

		if (str_ends_with($expression, '!')) {
			$innerExpression = substr($expression, 0, -1);
			if ($innerExpression === '' || str_ends_with($innerExpression, '!')) {
				throw new InvalidArgumentException(
					"Invalid GraphQL type override '{$rootExpression}' in metadata '{$metadataKey}' on {$target}."
				);
			}

			$inner = $this->resolveTypeOverride($innerExpression, $forInput, $target, $metadataKey, $rootExpression);
			if ($inner instanceof NonNull) {
				throw new InvalidArgumentException(
					"GraphQL type override '{$rootExpression}' in metadata '{$metadataKey}' on {$target} wraps a NonNull type in another '!'."
				);
			}

			return Type::nonNull($inner);
		}

		if (str_starts_with($expression, '[') && str_ends_with($expression, ']')) {
			$innerExpression = substr($expression, 1, -1);
			if ($innerExpression === '') {
				throw new InvalidArgumentException(
					"Invalid GraphQL type override '{$rootExpression}' in metadata '{$metadataKey}' on {$target}."
				);
			}

			return Type::listOf($this->resolveTypeOverride($innerExpression, $forInput, $target, $metadataKey, $rootExpression));
		}

		$builtIn = match ($expression) {
			'String' => Type::string(),
			'Int' => Type::int(),
			'Float' => Type::float(),
			'Boolean' => Type::boolean(),
			'ID' => Type::id(),
			'Upload' => $this->getUploadType(),
			default => null,
		};

		if ($builtIn !== null) {
			if ($builtIn instanceof UploadType) {
				$this->registerNamedCustomType($builtIn);
			}

			return $builtIn;
		}

		$detail = $expression === $rootExpression
			? "'{$expression}'"
			: "'{$expression}' (from '{$rootExpression}')";

		throw new InvalidArgumentException(
			"Unknown GraphQL type override {$detail} in metadata '{$metadataKey}' on {$target}. Register it in GraphQLOverrides or use a built-in GraphQL type name."
		);
	}

	private function registerNamedCustomType(Type $type): void
	{
		$named = Type::getNamedType($type);
		$name = $named->name();
		$existing = Type::builtInScalars()[$name] ?? $this->customTypes[$name] ?? null;
		if ($existing !== null && $existing !== $named) {
			throw new LogicException("GraphQL type name '{$name}' collides with a different type instance already in the schema.");
		}

		$this->customTypes[$name] = $named;
	}

	private function getUploadType(): UploadType
	{
		return $this->uploadType ??= new UploadType();
	}

	private function describeField(FieldInterface $field): string
	{
		$parent = $field->getParent();
		$collectionName = $parent instanceof CollectionInterface ? $parent->getName() : '<unknown>';

		return "field '{$collectionName}.{$field->getName()}'";
	}

	private function describeRelation(RelationInterface $relation): string
	{
		$parent = $relation->getParent();
		$collectionName = $parent instanceof CollectionInterface ? $parent->getName() : '<unknown>';

		return "relation '{$collectionName}.{$relation->getName()}'";
	}
}
