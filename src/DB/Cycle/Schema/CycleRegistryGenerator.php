<?php

declare(strict_types=1);

namespace ON\DB\Cycle\Schema;

use Cycle\ORM\Mapper\StdMapper;
use Cycle\ORM\Schema\GeneratedField as CycleGeneratedField;
use Cycle\Schema\Definition\Entity;
use Cycle\Schema\Definition\Field as CycleField;
use Cycle\Schema\Definition\Relation as CycleRelation;
use Cycle\Schema\GeneratorInterface;
use Cycle\Schema\Registry as CycleRegistry;
use Cycle\Schema\Table\Column;
use DateTimeInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Plugin\CycleCollectionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use ON\DB\Cycle\Schema\Exception\CycleSchemaException;
use ON\DB\Cycle\Schema\Exception\UnsupportedDefinitionFeatureException;
use stdClass;

/**
 * Compiles an ON\Data definition registry into a Cycle schema registry.
 */
final class CycleRegistryGenerator implements GeneratorInterface
{
	/** @var list<string> */
	private const KNOWN_CYCLE_FIELD_TYPES = [
		'primary',
		'bigprimary',
		'serial',
		'bigserial',
		'smallserial',
		'bool',
		'boolean',
		'int',
		'integer',
		'tinyinteger',
		'smallinteger',
		'biginteger',
		'string',
		'text',
		'tinytext',
		'mediumtext',
		'longtext',
		'double',
		'float',
		'decimal',
		'datetime',
		'date',
		'time',
		'timestamp',
		'binary',
		'tinybinary',
		'longbinary',
		'json',
	];

	/** @var list<string> */
	private const GENERATED_CYCLE_FIELD_TYPES = [
		'primary',
		'bigprimary',
		'serial',
		'bigserial',
		'smallserial',
	];

	private ConversionGateway $gateway;

	public function __construct(
		private readonly Registry $registry,
		?ConversionGateway $gateway = null,
	) {
		$this->gateway = $gateway ?? ConversionGateway::createDefault();
	}

	public function run(CycleRegistry $cycle_registry): CycleRegistry
	{
		foreach ($this->registry->getCollections() as $collection) {
			$entity = $this->convertCollectionToEntity($collection);
			$cycle_registry->register($entity);
			$cycle_registry->linkTable($entity, $collection->getDatabase(), $collection->getTable());
		}

		return $cycle_registry;
	}

	private function convertCollectionToEntity(CollectionInterface $collection): Entity
	{
		$entity = new Entity();
		$this->convertEntityBaseAttributes($collection, $entity);
		$this->convertFieldMap($collection, $entity);
		$this->convertRelationMap($collection, $entity);

		return $entity;
	}

	private function convertEntityBaseAttributes(CollectionInterface $collection, Entity $entity): void
	{
		$cycle = $collection->getPlugin(CycleCollectionPlugin::class);
		$entity->setRole($collection->getName());
		$entity->setClass($cycle?->getEntity() ?? stdClass::class);
		// ON\Data leaves mapper unset (null). Prefer StdMapper for classless/stdClass
		// entities so dynamic properties remain writable, matching legacy Overnight behavior.
		// Cycle's own Factory default (Mapper) wraps entities in EntityProxyTrait instead.
		$entity->setMapper($cycle?->getMapper() ?? StdMapper::class);
		$entity->setScope($cycle?->getScope());
		$entity->setRepository($cycle?->getRepository());
		$entity->setSource($collection->getSource());
		$entity->setDatabase($collection->getDatabase());
		$entity->setTableName($collection->getTable());
	}

	private function convertFieldMap(CollectionInterface $collection, Entity $entity): void
	{
		$cycleFields = $entity->getFields();

		foreach ($collection->getFields() as $name => $field) {
			$cycleField = $this->convertField($field);
			$cycleField->setEntityClass($entity->getClass());
			$cycleFields->set($name, $cycleField);
		}
	}

	private function convertField(FieldInterface $field): CycleField
	{
		$cycleField = new CycleField();
		$cycleField->setType($this->resolveCycleFieldType($field));
		$cycleField->setColumn($field->getColumn());
		$cycleField->setPrimary($field->isPrimaryKey());

		if ($this->isOnInsertGeneratedField($cycleField, $field)) {
			$cycleField->setGenerated(CycleGeneratedField::ON_INSERT);
		}

		$cycleField->setTypecast($field->getTypecast());

		if ($field->isNullable()) {
			$cycleField->getOptions()->set(Column::OPT_NULLABLE, true);
			$cycleField->getOptions()->set(Column::OPT_DEFAULT, null);
		}

		if ($field instanceof Field) {
			if ($field->hasDefault()) {
				$cycleField->getOptions()->set(Column::OPT_DEFAULT, $field->getDefault());
			}

			if ($field->castDefault()) {
				$cycleField->getOptions()->set(Column::OPT_CAST_DEFAULT, true);
			}
		}

		return $cycleField;
	}

	private function convertRelationMap(CollectionInterface $collection, Entity $entity): void
	{
		$cycleRelations = $entity->getRelations();

		foreach ($collection->getRelations() as $name => $relation) {
			// ON\Data marks query-only relations with a null persistence planner
			// (e.g. FirstOfMany). Cycle has no equivalent — do not approximate them.
			if ($relation->getPersistencePlanner() === null) {
				continue;
			}

			$cycleRelations->set($name, $this->convertRelation($relation));
		}
	}

	private function convertRelation(RelationInterface $relation): CycleRelation
	{
		$cycleRelation = new CycleRelation();
		$cycleRelation
			->setTarget($relation->getCollectionName())
			->setType($this->resolveRelationType($relation));

		$this->convertOptionMap($relation, $cycleRelation);

		return $cycleRelation;
	}

	private function convertOptionMap(RelationInterface $relation, CycleRelation $cycleRelation): void
	{
		$innerKeys = $relation->getInnerKeys();
		$outerKeys = $relation->getOuterKeys();
		$this->assertMatchingKeyCardinality($relation, $innerKeys, $outerKeys);

		$parent = $this->requireCollection($relation->getParent(), $relation->getName(), 'parent');
		$target = $relation->getCollection();

		$options = $cycleRelation->getOptions()
			->set('load', $relation->getLoadStrategy())
			->set('cascade', $relation->isCascade())
			->set('nullable', $relation->isNullable())
			->set('innerKey', $this->relationColumns($parent, $innerKeys, $relation->getName(), 'inner'))
			->set('outerKey', $this->relationColumns($target, $outerKeys, $relation->getName(), 'outer'));

		if ($relation instanceof M2MRelation) {
			$through = $relation->getThrough();
			$throughInnerKeys = $through->getInnerKeys();
			$throughOuterKeys = $through->getOuterKeys();
			$this->assertMatchingKeyCardinality($relation, $throughInnerKeys, $throughOuterKeys, 'through');

			$throughCollection = $through->getCollection();
			$options
				->set('through', $throughCollection->getName())
				->set(
					'throughInnerKey',
					$this->relationColumns($throughCollection, $throughInnerKeys, $relation->getName(), 'through inner')
				)
				->set(
					'throughOuterKey',
					$this->relationColumns($throughCollection, $throughOuterKeys, $relation->getName(), 'through outer')
				);
		}
	}

	/**
	 * @param list<string> $keys
	 */
	private function relationColumns(
		DefinitionInterface $definition,
		array $keys,
		string $relationName,
		string $side,
	): string|array {
		$fields = $definition->getFields();
		$columns = [];

		foreach ($keys as $key) {
			if (! $fields->has($key)) {
				throw new CycleSchemaException(sprintf(
					'Relation "%s" %s key "%s" is not a field on collection "%s".',
					$relationName,
					$side,
					$key,
					$definition->getName(),
				));
			}

			$columns[] = $fields->get($key)->getColumn();
		}

		return count($columns) === 1 ? $columns[0] : $columns;
	}

	/**
	 * @param list<string> $left
	 * @param list<string> $right
	 */
	private function assertMatchingKeyCardinality(
		RelationInterface $relation,
		array $left,
		array $right,
		string $context = 'relation',
	): void {
		if (count($left) !== count($right)) {
			throw new CycleSchemaException(sprintf(
				'Relation "%s" %s key counts do not match (%d vs %d).',
				$relation->getName(),
				$context,
				count($left),
				count($right),
			));
		}
	}

	private function requireCollection(
		DefinitionInterface $definition,
		string $relationName,
		string $side,
	): CollectionInterface {
		if (! $definition instanceof CollectionInterface) {
			throw new CycleSchemaException(sprintf(
				'Relation "%s" %s must be a collection, got "%s".',
				$relationName,
				$side,
				$definition::class,
			));
		}

		return $definition;
	}

	private function resolveRelationType(RelationInterface $relation): string
	{
		// FirstOfManyRelation extends HasManyRelation. convertRelationMap() must
		// skip null-planner relations first; keep this guard so it is never emitted as hasMany.
		if ($relation instanceof FirstOfManyRelation) {
			throw new UnsupportedDefinitionFeatureException(sprintf(
				'FirstOfManyRelation "%s" must be skipped by CycleRegistryGenerator, not compiled.',
				$relation->getName(),
			));
		}

		if ($relation instanceof M2MRelation) {
			return 'manyToMany';
		}

		if ($relation instanceof BelongsToRelation) {
			return 'belongsTo';
		}

		if ($relation instanceof HasOneRelation) {
			if ($relation->isExclusive()) {
				return 'hasOne';
			}

			return $relation->isNullable() ? 'belongsTo' : 'refersTo';
		}

		if ($relation instanceof HasManyRelation) {
			return 'hasMany';
		}

		throw new UnsupportedDefinitionFeatureException(sprintf(
			'Unsupported ON\Data relation class "%s" for relation "%s".',
			$relation::class,
			$relation->getName(),
		));
	}

	private function isOnInsertGeneratedField(CycleField $cycleField, FieldInterface $field): bool
	{
		if ($field->isAutoIncrement()) {
			return true;
		}

		$type = strtolower($this->baseCycleFieldType($cycleField->getType()));

		return in_array($type, self::GENERATED_CYCLE_FIELD_TYPES, true);
	}

	private function resolveCycleFieldType(FieldInterface $field): string
	{
		if ($field instanceof Field) {
			$dataType = $field->getDataType();
			if (is_string($dataType) && trim($dataType) !== '') {
				$explicit = trim($dataType);
				if (str_contains($explicit, '(')) {
					$this->assertKnownCycleFieldType($this->baseCycleFieldType($explicit), $field);

					return $explicit;
				}
				if ($this->isKnownCycleFieldType($explicit)) {
					return strtolower($explicit) === 'string'
						? sprintf('string(%d)', $this->fieldMaxLength($field))
						: $explicit;
				}
			}
		}

		$type = $field->getType();

		if ($type === '') {
			throw new FieldException(sprintf(
				'Field(%s) has an empty type in collection: %s',
				$field->getName(),
				$field->getParent()->getName(),
			));
		}

		if (class_exists($type) && is_subclass_of($type, DateTimeInterface::class)) {
			return 'datetime';
		}

		if (str_contains($type, '(')) {
			$this->assertKnownCycleFieldType($this->baseCycleFieldType($type), $field);

			return $type;
		}

		if ($this->isKnownCycleFieldType($type)) {
			return strtolower($type) === 'string'
				? sprintf('string(%d)', $this->fieldMaxLength($field))
				: $type;
		}

		$storageType = $this->gateway->resolveStorageType($field);
		if ($storageType !== null) {
			return $this->mapStorageTypeToCycle($storageType, $field);
		}

		$handler = $this->gateway->getMapperManager()->resolveFieldType(
			LeafNodeResolution::fromField($field)
		);
		if ($handler !== null) {
			foreach ($handler::getNames() as $name) {
				if ($this->isKnownCycleFieldType($name)) {
					return strtolower($name) === 'string'
						? sprintf('string(%d)', $this->fieldMaxLength($field))
						: $name;
				}
			}
		}

		throw new FieldException(sprintf(
			'Field(%s) type "%s" is not a known Cycle column type in collection: %s',
			$field->getName(),
			$field->getType(),
			$field->getParent()->getName(),
		));
	}

	private function fieldMaxLength(FieldInterface $field): int
	{
		return $field->getMaxLength();
	}

	private function mapStorageTypeToCycle(StorageType $storageType, FieldInterface $field): string
	{
		return match ($storageType->kind) {
			StorageTypeKind::INT => 'int',
			StorageTypeKind::BIGINT => 'biginteger',
			StorageTypeKind::FLOAT => 'float',
			StorageTypeKind::DECIMAL => $storageType->precision !== null
				? sprintf('decimal(%d,%d)', $storageType->precision, $storageType->scale ?? 0)
				: 'decimal',
			StorageTypeKind::BOOL => 'bool',
			StorageTypeKind::STRING => sprintf('string(%d)', $storageType->length ?? $this->fieldMaxLength($field)),
			StorageTypeKind::TEXT => 'text',
			StorageTypeKind::BINARY => 'binary',
			StorageTypeKind::DATE => 'date',
			StorageTypeKind::DATETIME => 'datetime',
			StorageTypeKind::TIME => 'time',
			StorageTypeKind::JSON => 'json',
			StorageTypeKind::UUID => 'string(36)',
		};
	}

	private function baseCycleFieldType(string $type): string
	{
		return explode('(', $type, 2)[0];
	}

	private function assertKnownCycleFieldType(string $type, FieldInterface $field): void
	{
		if (! $this->isKnownCycleFieldType($type)) {
			throw new FieldException(sprintf(
				'Field(%s) type "%s" is not a known Cycle column type in collection: %s',
				$field->getName(),
				$field->getType(),
				$field->getParent()->getName(),
			));
		}
	}

	private function isKnownCycleFieldType(string $type): bool
	{
		return in_array(strtolower($type), self::KNOWN_CYCLE_FIELD_TYPES, true);
	}
}
