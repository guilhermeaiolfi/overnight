<?php

declare(strict_types=1);

namespace ON\RestApi\Mutation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;

/**
 * Resolved through-table row inserted or deleted during an M2M relation flush.
 */
final readonly class JunctionChange
{
	public const METADATA_KEY = self::class . '.changes';

	/**
	 * @param 'create'|'delete' $operation
	 * @param array<string, mixed> $values
	 */
	public function __construct(
		public CollectionInterface $collection,
		public Key $key,
		public string $operation,
		public array $values,
	) {
	}
}
