<?php

declare(strict_types=1);

namespace ON\RestApi\Mutation;

use ON\Data\Key;
use ON\Data\ORM\Record\RecordState;

/**
 * Current represented relation membership for reconciliation and scope checks.
 *
 * Keys are normalized via {@see Key} (canonical field order). Duplicate
 * represented identities are collapsed when the baseline is built.
 */
final readonly class RelationBaseline
{
	/**
	 * @param array<string, Key> $keysByHash Key::getHash() => Key
	 * @param array<string, object> $itemsByNormalizedKey Key::getHash() => representation
	 * @param array<string, RecordState> $recordsByHash Key::getHash() => RecordState
	 */
	public function __construct(
		public array $keysByHash,
		public array $itemsByNormalizedKey,
		public array $recordsByHash = [],
	) {
	}

	public static function empty(): self
	{
		return new self([], [], []);
	}

	public function contains(Key $key): bool
	{
		return isset($this->keysByHash[$key->getHash()]);
	}

	public function find(Key $key): ?object
	{
		return $this->itemsByNormalizedKey[$key->getHash()] ?? null;
	}

	public function findRecord(Key $key): ?RecordState
	{
		return $this->recordsByHash[$key->getHash()] ?? null;
	}

	/**
	 * @return list<object>
	 */
	public function items(): array
	{
		return array_values($this->itemsByNormalizedKey);
	}

	/**
	 * @return list<RecordState>
	 */
	public function records(): array
	{
		return array_values($this->recordsByHash);
	}

	public function isEmpty(): bool
	{
		return $this->itemsByNormalizedKey === [];
	}
}
