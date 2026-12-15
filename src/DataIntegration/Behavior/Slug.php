<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use InvalidArgumentException;
use Normalizer;
use ON\Auth\Exception\AccessDeniedException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use function ON\Data\Query\x;
use ON\DataIntegration\Behavior;
use ON\DataIntegration\Container\DataRuntimeProvider;
use ON\DataIntegration\OperationContext;

final class Slug extends Behavior
{
	private const LENGTH = 191;

	public function __construct(private readonly DataRuntimeProvider $runtime)
	{
	}

	public function define(CollectionInterface $collection, array $options): void
	{
		$field = $options['field'] ?? 'slug';
		$from = (array) ($options['from'] ?? 'title');
		if ($from === [] || in_array($field, $from, true)) {
			throw new InvalidArgumentException('Slug requires at least one source distinct from its destination.');
		}
		foreach ($from as $source) {
			if (! $collection->hasField($source)) {
				throw new InvalidArgumentException("Unknown slug source '$source'.");
			}
		}
		$collection->field($field, 'string')->maxLength(self::LENGTH);
		$group = $options['uniqueBy'] ?? null;
		if ($group !== null && ($field === $group || ! $collection->hasField($group))) {
			throw new InvalidArgumentException("Unknown slug grouping field '$group'.");
		}
		$collection->unique($group === null ? [$field] : [$group, $field]);
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
		$effect = $draft->get($id);
		$field = $options['field'] ?? 'slug';
		$from = (array) ($options['from'] ?? 'title');
		$group = $options['uniqueBy'] ?? null;
		$sources = $group === null ? $from : [...$from, $group];
		if (array_key_exists($field, $effect->values)) {
			throw new AccessDeniedException($operation->user);
		}
		if ($effect->operation !== RowEffectOperation::Insert && ! array_intersect($sources, array_keys($effect->values))) {
			return;
		}

		$values = $effect->values;
		$key = $effect->record?->getKey();
		if ($key !== null && array_diff($sources, array_keys($values))) {
			$query = $this->runtime->get()->query($effect->collection);
			$values += $query->select(...array_map($query->field(...), $sources))->fetchOne($key) ?? [];
		}
		if ($group !== null && ! isset($values[$group])) {
			throw new InvalidArgumentException("Slug grouping field '$group' must be populated before slug generation.");
		}

		$base = $this->normalize(implode(' ', array_map(static fn ($name) => $values[$name] ?? '', $from)));
		$partition = $group === null ? [] : [$group => $values[$group]];
		$taken = $this->existing($effect, $field, $base, $partition);
		foreach ($draft as $other) {
			if ($other->collection === $effect->collection && isset($other->values[$field])
				&& ($group === null || ($other->values[$group] ?? null) === $values[$group])) {
				$taken[$other->values[$field]] = true;
			}
		}
		$slug = $base;
		for ($suffix = 2; isset($taken[$slug]); $suffix++) {
			$slug = $base . '-' . $suffix;
		}
		$draft->replace($id, $effect->withValue($field, $slug));
	}

	private function normalize(string $text): string
	{
		$text = preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($text, Normalizer::FORM_D));
		$base = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtolower($text)), '-');
		// Leave space for a numeric collision suffix.
		$base = rtrim(mb_substr($base, 0, self::LENGTH - 12), '-');

		return $base === '' ? 'item' : $base;
	}

	/** Match the unique index, including rows hidden by read policies. */
	private function existing(RowEffect $effect, string $field, string $base, array $partition): array
	{
		$query = $this->runtime->get()->query($effect->collection);
		$slug = $query->field($field);
		$query->select($slug)->where(x()->or(x()->eq($slug, $base), x()->like($slug, $base . '-%')));
		foreach ($partition as $name => $value) {
			$query->where(x()->eq($query->field($name), $value));
		}
		$key = $effect->record?->getKey();
		if ($key !== null) {
			$different = [];
			foreach ($key->getValues() as $name => $value) {
				$different[] = x()->neq($query->field($name), $value);
			}
			$query->where(x()->or(...$different));
		}

		return array_fill_keys(array_column($query->fetchAll(), $field), true);
	}
}
