<?php

declare(strict_types=1);

namespace ON\Testing\Fixture;

use function array_key_exists;
use function array_merge;
use BackedEnum;
use function count;
use DateTimeImmutable;
use DateTimeZone;
use function enum_exists;
use InvalidArgumentException;
use function is_callable;
use function is_subclass_of;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use ON\Data\ORM\Persistence\FieldGeneratorApplier;
use ON\Data\ORM\Persistence\InsertCommand;
use function sprintf;
use function str_repeat;
use function substr;

final class RegistryFixture
{
	/** @var array<string, int> */
	private array $sequences = [];

	/** @var array<string, callable(int, array<string, mixed>): array<string, mixed>> */
	private array $factories = [];

	public function __construct(
		private readonly Registry $registry,
		private readonly DataRuntime $runtime,
	) {
	}

	/**
	 * Register a custom attribute factory for a collection.
	 *
	 * @param callable(int, array<string, mixed>): array<string, mixed> $factory
	 */
	public function define(string $collection, callable $factory): self
	{
		$this->factories[$collection] = $factory;

		return $this;
	}

	public function resetSequences(): void
	{
		$this->sequences = [];
	}

	/**
	 * Build an in-memory record matching the collection schema without writing to the database.
	 *
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	public function make(string $collection, array $overrides = []): array
	{
		return $this->attributes($this->collection($collection), $overrides);
	}

	/**
	 * Insert a record into the database using schema-driven defaults and return the stored values.
	 *
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	public function create(string $collection, array $overrides = []): array
	{
		$definition = $this->collection($collection);
		$attributes = $this->attributes($definition, $overrides);
		$result = $this->runtime->getCommandExecutor()->execute(new InsertCommand($definition, $attributes));

		return array_merge($attributes, $result->getGeneratedValues());
	}

	/**
	 * Insert multiple records for a collection.
	 *
	 * @param array<string, mixed>|callable(int): array<string, mixed> $overrides
	 * @return list<array<string, mixed>>
	 */
	public function createMany(string $collection, int $count, array|callable $overrides = []): array
	{
		if ($count < 0) {
			throw new InvalidArgumentException('Fixture count must be non-negative.');
		}

		$records = [];
		for ($i = 1; $i <= $count; $i++) {
			$rowOverrides = is_callable($overrides) ? $overrides($i) : $overrides;
			$records[] = $this->create($collection, $rowOverrides);
		}

		return $records;
	}

	/**
	 * Seed multiple collections in array order.
	 *
	 * @param array<string, list<array<string, mixed>>> $recordsByCollection
	 * @return array<string, list<array<string, mixed>>>
	 */
	public function seed(array $recordsByCollection): array
	{
		$seeded = [];
		foreach ($recordsByCollection as $collection => $rows) {
			$seeded[$collection] = [];
			foreach ($rows as $row) {
				$seeded[$collection][] = $this->create($collection, $row);
			}
		}

		return $seeded;
	}

	private function collection(string $name): CollectionInterface
	{
		$collection = $this->registry->getCollection($name);
		if ($collection === null) {
			throw new InvalidArgumentException(sprintf('Collection "%s" is not defined in Registry.', $name));
		}

		return $collection;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function attributes(CollectionInterface $collection, array $overrides): array
	{
		$name = $collection->getName();
		$sequence = ($this->sequences[$name] ?? 0) + 1;
		$this->sequences[$name] = $sequence;

		$factory = $this->factories[$name] ?? null;
		$values = array_merge($factory === null ? [] : $factory($sequence, $overrides), $overrides);

		$foreignKeys = [];
		foreach ($collection->getRelations() as $relation) {
			if ($relation instanceof BelongsToRelation) {
				foreach ($relation->getInnerKeys() as $key) {
					$foreignKeys[$key] = true;
				}
			}
		}

		foreach ($collection->getFields() as $field) {
			$key = $field->getName();
			if (array_key_exists($key, $values)
				|| $field->isAutoIncrement()
				|| $field->isDatabaseGenerated()
				|| $field->isGeneratedWhen(When::INSERT)
			) {
				continue;
			}

			if ($field->hasDefault()) {
				$default = $field->getDefault();
				if ($default instanceof SqlDefault) {
					continue;
				}
				if ($default !== null || $field->isNullable()) {
					$values[$key] = $default;

					continue;
				}
			}

			if (isset($foreignKeys[$key]) || ($field->isNullable() && ! $field->isRequired() && ! $field->isPrimaryKey())) {
				continue;
			}

			$values[$key] = $this->defaultValue($field, $sequence);
		}

		return $values + (new FieldGeneratorApplier())->generate($collection, $values, When::INSERT);
	}

	private function defaultValue(FieldInterface $field, int $sequence): mixed
	{
		$type = $field->getType();
		if (enum_exists($type) && is_subclass_of($type, BackedEnum::class)) {
			$cases = $type::cases();
			if ($cases !== []) {
				return $cases[($sequence - 1) % count($cases)];
			}
		}

		$storage = $field->getDataType();
		if (! $storage instanceof StorageType) {
			$storage = $this->runtime->getGateway()->resolveStorageType($field);
		}
		if ($storage === null) {
			throw new InvalidArgumentException(sprintf('Provide a fixture value for field "%s" with type "%s".', $field->getName(), $type));
		}

		return match ($storage->kind) {
			StorageTypeKind::INT, StorageTypeKind::BIGINT => $sequence,
			StorageTypeKind::FLOAT => (float) $sequence,
			StorageTypeKind::DECIMAL => $this->decimal($storage, $sequence),
			StorageTypeKind::BOOL => true,
			StorageTypeKind::DATE, StorageTypeKind::DATETIME => new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')),
			StorageTypeKind::TIME => '12:00:00',
			StorageTypeKind::JSON => [],
			StorageTypeKind::UUID => sprintf('00000000-0000-4000-8000-%012d', $sequence),
			StorageTypeKind::BINARY, StorageTypeKind::STRING, StorageTypeKind::TEXT => $this->text($field, $storage, $sequence),
		};
	}

	private function decimal(StorageType $storage, int $sequence): string
	{
		$scale = $storage->scale ?? 0;
		$whole = (string) $sequence;
		if ($storage->precision !== null) {
			$digits = $storage->precision - $scale;
			$whole = $digits === 0 ? '0' : substr($whole, -$digits);
		}

		return $scale === 0 ? $whole : $whole . '.' . str_repeat('0', $scale);
	}

	private function text(FieldInterface $field, StorageType $storage, int $sequence): string
	{
		$value = $field->getName() . '_' . $sequence;
		$length = $storage->length ?? $field->getMaxLength();

		return $length > 0 ? substr($value, -$length) : $value;
	}
}
