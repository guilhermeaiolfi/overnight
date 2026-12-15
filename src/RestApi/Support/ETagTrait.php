<?php

declare(strict_types=1);

namespace ON\RestApi\Support;

use ON\Data\Definition\Collection\CollectionInterface;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\RestApi\Error\RestApiError;

trait ETagTrait
{
	protected function getIfMatch(array $headers): ?string
	{
		return $headers['If-Match'] ?? $headers['if-match'] ?? null;
	}

	/**
	 * @param array<string, mixed>|null $current
	 */
	protected function checkIfMatchRow(CollectionInterface $collection, ?array $current, ?string $ifMatch): void
	{
		if ($ifMatch === null || $ifMatch === '') {
			return;
		}

		if ($current === null) {
			throw RestApiError::notFound();
		}

		$etag = $this->computeETag(json_encode(
			map($current)
				->args($collection)
				->from(PhpRepresentation::class)
				->as(WireRepresentation::class)
				->to([]),
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
		));

		if ($ifMatch !== $etag) {
			throw RestApiError::preconditionFailed();
		}
	}

	protected function computeETag(string $jsonBody): string
	{
		return 'W/"' . md5($jsonBody) . '"';
	}
}
